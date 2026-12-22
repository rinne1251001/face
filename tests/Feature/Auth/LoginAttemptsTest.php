<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\Admin;
use App\Models\Camera;
use App\Services\Auth\LoginAttempts;
use Database\Factories\ClassroomFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * パスワードの間違いの数え方（App\Services\Auth\LoginAttempts。config/school.php の password_attempts）
 *   ・ログインID＋接続元ごとに max 回（10回）：わざと間違えて止めても、止まるのはその接続元からだけ
 *   ・ログインIDごとに max_per_id 回（50回）：接続元を替えながら試し続けても、合わせてこの回数で止まる
 *   ・パスワードを確かめる前に先に数える（同時に送られても、上限を超えた分は確かめずに断る）
 *   ルートの throttle:login（1分あたりの回数。本番は 5 回）では止まらないように、このテストでは上げておく
 */
class LoginAttemptsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['school.rate_limits.login' => 1000, 'school.rate_limits.login_ip' => 1000]); // 確かめたいのは LoginAttempts の数え方（throttle:login ではない）
        Admin::query()->create(['login_id' => 'admin_test', 'password' => 'password123']);
    }

    // 1か所からわざと10回間違えても、ほかの接続元の本人はログインできる
    public function test_failures_from_one_address_do_not_lock_out_others(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->login('203.0.113.10', 'wrong-password')->assertSessionHasErrors(['login_id' => 'ログインIDまたはパスワードが違います。']);
        }

        // 間違えた接続元からは、正しいパスワードでも受け付けない
        $this->login('203.0.113.10', 'password123')
            ->assertSessionHasErrors(['login_id' => 'パスワードの間違いが続いたため、この接続元からは、このログインIDを30分ほど使えません。']);
        $this->assertGuest('admin');

        // ほかの接続元（学内のパソコン）からは、ログインできる
        $this->login('192.168.1.20', 'password123')->assertRedirect(route('admin.students.index'));
        $this->assertAuthenticated('admin');
    }

    // 照合順序では同じ ID とみなされる書き方（見えない文字・記号の付いた文字・全角）は、パスワードを確かめる前に断る
    //   （書き方を替えるたびに、別の ID として数え直され、回数の制限をすり抜けられないように）
    public function test_lookalike_spellings_of_the_login_id_are_rejected(): void
    {
        foreach (["admin\u{200B}_test", 'àdmin_test', "\u{FF41}dmin_test", "admin_test\u{0301}"] as $loginId) {
            foreach (['/admin/login', '/camera/login', '/teacher/login'] as $url) {
                $this->post($url, ['login_id' => $loginId, 'password' => 'password123'])
                    ->assertSessionHasErrors(['login_id' => 'ログインIDは半角英数字、ハイフン(-)、アンダースコア(_)のみで入力してください。']);
            }
        }
        $this->assertGuest('admin');

        // 教室のカメラの画面のパスワード確認も同じ
        $camera = Camera::query()->create(['classroom_id' => ClassroomFactory::new()->create()->id, 'login_id' => 'camera_test', 'password' => 'password123', 'can_login' => true]);
        $this->actingAs($camera, 'camera')
            ->postJson(route('camera.mode'), ['action' => 'pause', 'login_id' => "teacher\u{200B}_1", 'password' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors(['login_id']);
    }

    // 1か所から、止まったあとも送り続けて合計60回（max_per_id の50回より多い）になっても、ほかの接続元の本人はログインできる
    public function test_attempts_blocked_by_address_do_not_count_toward_the_login_id(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->login('203.0.113.10', 'wrong-password')->assertSessionHasErrors('login_id');
        }

        $this->login('192.168.1.20', 'password123')->assertRedirect(route('admin.students.index'));
        $this->assertAuthenticated('admin');
    }

    // 接続元を替えながら試しても、ログインIDごとに合わせて50回で止まる
    public function test_failures_from_many_addresses_lock_the_login_id(): void
    {
        for ($i = 0; $i < 50; $i++) {
            $this->login('198.51.100.'.intdiv($i, 5), 'wrong-password')->assertSessionHasErrors(['login_id' => 'ログインIDまたはパスワードが違います。']);
        }

        $this->login('192.168.1.20', 'password123')
            ->assertSessionHasErrors(['login_id' => 'パスワードの間違いが続いたため、このログインIDは30分ほど使えません。']);
        $this->assertGuest('admin');

        // 止める時間が過ぎれば、ログインできる
        $this->travel(31)->minutes();
        $this->login('192.168.1.20', 'password123')->assertRedirect(route('admin.students.index'));
    }

    // 合っていたら数え直す（その接続元の分も、ログインIDの分も）
    public function test_success_resets_the_counts(): void
    {
        for ($i = 0; $i < 9; $i++) {
            $this->login('203.0.113.10', 'wrong-password');
        }
        $this->login('203.0.113.10', 'password123')->assertRedirect(route('admin.students.index'));
        $this->post(route('admin.logout'));

        for ($i = 0; $i < 9; $i++) {
            $this->login('203.0.113.10', 'wrong-password')->assertSessionHasErrors(['login_id' => 'ログインIDまたはパスワードが違います。']);
        }
    }

    // パスワードを確かめる前に数える：同時に届いた試行（どれもまだ確かめ終わっていない）も、上限を超えた分は断る
    public function test_attempts_are_counted_before_the_password_is_checked(): void
    {
        $attempts = app(LoginAttempts::class);
        for ($i = 0; $i < 10; $i++) {
            $attempts->attempt('admin', 'admin_test', '203.0.113.10');
        }

        try {
            $attempts->attempt('admin', 'admin_test', '203.0.113.10');
            $this->fail('11回目は断る');
        } catch (ValidationException $e) {
            $this->assertSame(['login_id' => ['パスワードの間違いが続いたため、この接続元からは、このログインIDを30分ほど使えません。']], $e->errors());
        }
    }

    // ログインIDを替えながら送っても、同じ接続元からは throttle:login で止まる（ほかの接続元は止まらない）
    public function test_login_is_limited_per_address_across_login_ids(): void
    {
        config(['school.rate_limits.login_ip' => 3]);
        $attempt = fn (string $ip, string $id): TestResponse => $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/admin/login', ['login_id' => $id, 'password' => 'password123']);

        foreach (['a', 'b', 'c'] as $id) {
            $attempt('203.0.113.10', $id)->assertRedirect();
        }
        $attempt('203.0.113.10', 'd')->assertTooManyRequests();
        $attempt('192.168.1.20', 'd')->assertRedirect();
    }

    private function login(string $ip, string $password): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->from('/admin/login')
            ->post('/admin/login', ['login_id' => 'admin_test', 'password' => $password]);
    }
}
