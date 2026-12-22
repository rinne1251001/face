<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\CheckinChallenge;
use App\Models\FaceSample;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use Carbon\CarbonImmutable;
use Closure;
use Database\Factories\AcademicYearFactory;
use Database\Factories\EnrollmentFactory;
use Database\Factories\StudentFactory;
use Database\Factories\SubjectFactory;
use Database\Factories\TeacherFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * 同じパソコン（同じ IP）・同じ教師アカウントで、何人もが「ログイン → 出席受付（顔認証）→ ログアウト」を
 * 10回くり返しても、教師の出席受付ができるかを確かめる
 *
 * 1回（1ラウンド）の流れ（ブラウザ1つ ＝ 1人。全員が同じ時刻に操作する）
 *   1. 全員がログインする（POST /teacher/login）
 *   2. 全員が受付の画面を開き、使い捨ての値を端末にためる（GET 受付の画面 → POST checkin/challenges を pool_size 個たまるまで）
 *   3. 前半の人が顔認証で受け付ける（POST checkin）→ 前半の人がログアウトする
 *   4. 後半の人が顔認証で受け付ける（前半の人のログアウトで、後半の人の値が使えなくならないか）→ 後半の人がログアウトする
 *   ラウンドとラウンドの間は 61 秒（1分ごとにくり返す。回数制限の「1分」の切れ目をまたぐように 1秒足す）
 *
 * 確かめること
 *   ・すべての受付が「記録しました」か「記録済み」になる（ログインの回数制限・受付の回数制限・使い捨ての値の不足で断られない）
 *   ・毎回のログインで、使い捨ての値を pool_size 個もらえる（ログアウトとログインをくり返しても、もらえなくならない）
 *   ・全員がログアウトしたあと、まだ使われていない値が残っていない（ログアウトで、そのログインの分が失効している）
 *   ・出席の記録は1件だけ（何人が受け付けても、同じ生徒・授業・日・時限は1件）
 *
 * 回数制限は、大人数で一度に試すときの値にする（REVIEW_RATE_LIMITS。.env.example の RATE_LIMIT_* の例と同じ）
 *   既定の本番の値（ログイン 5回・受付 120回）では、同じ教師のログインID・同じ接続元の大人数は通らないため
 *   1分あたり：ログイン … 人数回（login）／ 受付 … 人数 ×（値の補充 3回 ＋ 顔認証 1回）回（checkin）
 *
 * 時間がかかる（200人で数分）ので、ふだんのテストとは分けて動かす
 *   php artisan test --group=load
 *   php artisan test --group=load --filter='with data set "100人"'   … 1つの人数だけ
 *
 * ブラウザを何人分も持つ方法
 *   テストでは、リクエストのたびにセッションの中身（attributes）を、その人のものに入れ替える（asBrowser()）
 *   ログイン中の教師は、ガードがメモリに覚えているので、リクエストのたびに忘れさせて、セッションから読み直させる
 *   同じ IP（127.0.0.1）から送るので、ログインの回数制限（ログインID ＋ IP ごと）も、全員の合計で数えられる
 */
#[Group('load')]
class TeacherCheckinLoginCycleTest extends TestCase
{
    use RefreshDatabase;

    private const CYCLES = 10;              // ログイン → 受付 → ログアウト を何回くり返すか

    private const ROUND_SECONDS = 61;       // ラウンドの間隔（秒）

    private const PERIOD = 1;               // 何限の受付か

    private const DIMENSION = 1024;         // 特徴量の次元数（faceres と同じ）

    private const PASSWORD = '12345678';    // TeacherFactory のパスワード

    // 大人数で一度に試すときの回数制限（1分あたり。.env.example の RATE_LIMIT_* の例と同じ）
    private const REVIEW_RATE_LIMITS = [
        'school.rate_limits.login' => 200,
        'school.rate_limits.checkin' => 1500,
        'school.rate_limits.checkin_queued' => 1500,
        'school.rate_limits.checkin_total' => 2250,
    ];

    private Teacher $teacher;

    private Subject $subject;

    private Student $student;

    /** @var list<float> 登録した顔の特徴量（長さ1） */
    private array $face = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite(); // 受付の画面の @vite（ビルドしたファイルがなくても画面を出せるように）

        // 使い捨ての値は、.env で切っていても、このテストでは使う（確かめたいのはここなので）
        config(['school.checkin.challenge.enabled' => true]);
        config(self::REVIEW_RATE_LIMITS);

        // 2026年度の水曜日（祝日ではない日）の 1限の受付時間（1限 9:00 開始・受付は 8:30 から）
        $this->travelTo(CarbonImmutable::parse('2026-12-16 08:35:00', config('app.timezone')));

        $year = AcademicYearFactory::new()->create(['year' => 2026]); // 2026-04-01 〜 2027-03-31
        $this->teacher = TeacherFactory::new()->create(['login_id' => 'review_teacher']);
        $this->subject = SubjectFactory::new()->create(['academic_year_id' => $year->id]);
        $this->subject->schedules()->create(['day_of_week' => 3, 'period_start' => self::PERIOD, 'period_end' => self::PERIOD]); // 水曜 1限
        $this->subject->teachers()->attach($this->teacher->id);

        // 受講生1人（クラス未定）と、その顔写真1枚分の特徴量
        $this->student = StudentFactory::new()->create();
        EnrollmentFactory::new()->create(['student_id' => $this->student->id, 'academic_year_id' => $year->id]);
        $this->subject->students()->attach($this->student->id);

        mt_srand(20261216); // 毎回同じ乱数にする（失敗したときに同じ状況をくり返せるように）
        $this->face = self::unit(self::gaussian(self::DIMENSION));
        FaceSample::query()->create([
            'student_id' => $this->student->id,
            'image_path' => null,
            'embedding' => $this->face,
            'dimension' => self::DIMENSION,
            'model_version' => config('face.model_version'),
        ]);
    }

    /** @return array<string, array{int}> */
    public static function peopleCounts(): array
    {
        return [
            '1人' => [1],
            '5人' => [5],
            '60人' => [60],
            '100人' => [100],
            '200人' => [200],
        ];
    }

    #[DataProvider('peopleCounts')]
    public function test_teacher_checkin_works_after_repeated_login_and_logout(int $people): void
    {
        $pool = config()->integer('school.checkin.challenge.pool_size', 60);
        $half = (int) ceil($people / 2);
        $failures = []; // 断られた受付（ラウンド・何人目・どこで・なぜ）
        $checkins = 0;  // 受け付けた（記録した・記録済み）回数

        for ($round = 1; $round <= self::CYCLES; $round++) {
            /** @var list<array{session: array<string, mixed>, challenges: list<array{nonce: string, action: string}>, loggedIn: bool}> $browsers */
            $browsers = array_fill(0, $people, ['session' => [], 'challenges' => [], 'loggedIn' => false]);

            // 1. 全員がログインする
            foreach ($browsers as $i => &$browser) {
                $response = $this->asBrowser($browser, fn () => $this->post(route('teacher.login'), [
                    'login_id' => $this->teacher->login_id,
                    'password' => self::PASSWORD,
                ]));
                if ($response->isRedirect(route('teacher.dashboard'))) {
                    $browser['loggedIn'] = true;
                } else {
                    $failures[] = $this->describeFailure($round, $i, 'ログイン', $response);
                }
            }
            unset($browser);

            // 2. 全員が受付の画面を開いて、使い捨ての値を pool_size 個までためる（face-checkin.js と同じく、20個ずつもらう）
            foreach ($browsers as $i => &$browser) {
                if (! $browser['loggedIn']) {
                    continue;
                }
                $page = $this->asBrowser($browser, fn () => $this->get(route('teacher.checkin.show', [$this->subject, 'period' => self::PERIOD])));
                if ($page->status() !== 200) {
                    $failures[] = $this->describeFailure($round, $i, '受付の画面', $page);

                    continue;
                }
                while (count($browser['challenges']) < $pool) {
                    $response = $this->asBrowser($browser, fn () => $this->postJson(route('teacher.checkin.challenges', $this->subject), ['batch_id' => (string) Str::uuid()]));
                    $list = $response->status() === 200 ? (array) ($response->json('challenges') ?? []) : [];
                    if ($list === []) {
                        $failures[] = $this->describeFailure($round, $i, '使い捨ての値（'.count($browser['challenges']).'個まで）', $response);
                        break;
                    }
                    foreach ($list as $challenge) {
                        $browser['challenges'][] = ['nonce' => (string) $challenge['nonce'], 'action' => (string) $challenge['action']];
                    }
                }
            }
            unset($browser);

            // 3・4. 前半 → 後半の順に、顔認証で受け付けてログアウトする
            foreach ([array_slice(array_keys($browsers), 0, $half), array_slice(array_keys($browsers), $half)] as $group) {
                foreach ($group as $i) {
                    if (! $browsers[$i]['loggedIn'] || $browsers[$i]['challenges'] === []) {
                        continue;
                    }
                    $challenge = array_shift($browsers[$i]['challenges']);
                    $response = $this->asBrowser($browsers[$i], fn () => $this->postJson(route('teacher.checkin.store', $this->subject), [
                        'model_version' => config('face.model_version'),
                        'embedding' => $this->freshCapture(), // 毎回少しずつ違う顔（同じ特徴量の使い回しと見なされないように）
                        'real' => 0.99,
                        'live' => 0.99,
                        'period' => self::PERIOD,
                        'request_id' => (string) Str::uuid(),
                        'challenge_nonce' => $challenge['nonce'],
                        'challenge_action' => $challenge['action'],
                    ]));
                    $result = $response->json('result') ?? $response->json('data.result');
                    if ($response->status() === 200 && in_array($result, ['recorded', 'already'], true)) {
                        $checkins++;
                    } else {
                        $failures[] = $this->describeFailure($round, $i, '顔認証の受付', $response);
                    }
                }
                foreach ($group as $i) {
                    if ($browsers[$i]['loggedIn']) {
                        $this->asBrowser($browsers[$i], fn () => $this->post(route('teacher.logout')));
                        $browsers[$i]['loggedIn'] = false;
                    }
                }
            }

            $this->travel(self::ROUND_SECONDS)->seconds();
        }

        $this->assertSame([], $failures, sprintf(
            "%d人 × %d回のうち、%d回の受付が断られました（受け付けた回数：%d）。最初の10件：\n%s",
            $people,
            self::CYCLES,
            $people * self::CYCLES - $checkins,
            $checkins,
            implode("\n", array_slice($failures, 0, 10)),
        ));
        $this->assertSame($people * self::CYCLES, $checkins);

        // 全員がログアウトしたので、まだ使われていない値（期限の中）は残っていない
        $this->assertSame(0, CheckinChallenge::query()
            ->where('teacher_id', $this->teacher->id)
            ->whereNull('request_id')
            ->where('expires_at', '>', now())
            ->count(), 'ログアウトしたのに、まだ使われていない値が残っています（ログアウトで失効していない）。');

        // 何人が受け付けても、同じ生徒・授業・日・時限の出席は1件
        $this->assertSame(1, Attendance::query()
            ->where('student_id', $this->student->id)
            ->where('subject_id', $this->subject->id)
            ->count());
    }

    /**
     * その人のブラウザとしてリクエストを送る（セッションの中身を入れ替えて送り、送ったあとの中身を覚えておく）
     *
     * @param  array{session: array<string, mixed>, challenges: list<array{nonce: string, action: string}>, loggedIn: bool}  $browser
     * @param  Closure(): TestResponse<\Symfony\Component\HttpFoundation\Response>  $send
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function asBrowser(array &$browser, Closure $send): TestResponse
    {
        $this->app['auth']->forgetGuards(); // ログイン中の教師を、メモリではなく、この人のセッションから読ませる
        $session = $this->app['session']->driver();
        $session->flush();
        $session->replace($browser['session']);

        $response = $send();

        $browser['session'] = $this->app['session']->driver()->all();

        return $response;
    }

    /** @param TestResponse<\Symfony\Component\HttpFoundation\Response> $response */
    private function describeFailure(int $round, int $index, string $step, TestResponse $response): string
    {
        $why = match (true) {
            $response->status() === 429 && $step === 'ログイン' => 'ログインの回数制限（rate_limits.login）',
            $response->status() === 429 => '受付の回数制限（rate_limits.checkin）',
            $response->status() === 200 && str_starts_with($step, '使い捨ての値') => 'まだ使われていない値の上限（challenge.max_unused）',
            default => '',
        };
        $body = $response->headers->get('Content-Type') !== null && str_contains((string) $response->headers->get('Content-Type'), 'json')
            ? json_encode($response->json(), JSON_UNESCAPED_UNICODE)
            : ($response->isRedirect() ? '→ '.$response->headers->get('Location') : '');

        return sprintf('%d回目・%d人目・%s：HTTP %d %s %s', $round, $index + 1, $step, $response->status(), $why, mb_strimwidth((string) $body, 0, 200, '…'));
    }

    // 登録した顔に、毎回違う小さなずれを足した特徴量（登録した顔との類似度は約 0.89。しきい値 0.75 より上で、
    // 前の送信どうしの類似度は約 0.8 なので、使い回しの判定（0.995）には引っかからない）
    /** @return list<float> */
    private function freshCapture(): array
    {
        $noise = self::unit(self::gaussian(self::DIMENSION));

        return self::unit(array_map(fn (float $v, float $n): float => $v + 0.5 * $n, $this->face, $noise));
    }

    /** @return list<float> 正規分布の乱数（Box–Muller） */
    private static function gaussian(int $n): array
    {
        $values = [];
        for ($i = 0; $i < $n; $i++) {
            $u = max(mt_rand() / mt_getrandmax(), 1e-12);
            $v = mt_rand() / mt_getrandmax();
            $values[] = sqrt(-2 * log($u)) * cos(2 * M_PI * $v);
        }

        return $values;
    }

    /**
     * 長さ1にそろえる
     *
     * @param  list<float>  $vector
     * @return list<float>
     */
    private static function unit(array $vector): array
    {
        $norm = sqrt(array_sum(array_map(fn (float $v): float => $v * $v, $vector))) ?: 1.0;

        return array_map(fn (float $v): float => $v / $norm, $vector);
    }
}
