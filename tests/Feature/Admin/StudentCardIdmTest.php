<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\CheckinMode;
use App\Models\Attendance;
use App\Models\Camera;
use App\Models\StudentCard;
use App\Services\Face\FaceDataEncrypter;
use Database\Factories\ClassroomFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 入校証の IDm を平文で保存しない（StudentCard。検索用の HMAC と、暗号化した値に分ける）
 *   と、入校証だけで記録した出席を「要確認」にする（RecordAttendance）
 */
class StudentCardIdmTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private const IDM = '0123456789ABCDEF';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool();
    }

    public function test_idm_is_stored_only_as_hash_and_ciphertext(): void
    {
        $card = StudentCard::query()->create(['idm' => '01:23 45-67 89ab cdef', 'is_active' => true]);

        $row = (array) DB::table('student_cards')->where('id', $card->id)->first();
        $this->assertStringNotContainsStringIgnoringCase(self::IDM, json_encode($row, JSON_THROW_ON_ERROR));
        $this->assertNotSame(hash('sha256', self::IDM), $row['idm_hash']); // 鍵のないハッシュではない（16桁は総当たりで戻せるため）
        $this->assertSame(self::IDM, StudentCard::query()->forIdm(self::IDM)->sole()->idm);
        $this->assertArrayNotHasKey('idm_hash', $card->toArray());
    }

    public function test_admin_can_register_and_find_a_card_by_full_idm(): void
    {
        $this->actingAsAdmin();
        $owner = $this->studentOf();
        $this->post(route('admin.cards.store'), ['student_id' => $owner->id, 'idm' => self::IDM, 'is_active' => '1'])->assertSessionHasNoErrors();
        StudentCard::query()->create(['idm' => 'FEDCBA9876543210']);

        $search = fn (string $q): array => $this->get((string) $this->post(route('admin.searches.store', 'cards'), ['q' => $q])->headers->get('Location'))
            ->assertOk()->viewData('cards')->pluck('idm')->all();
        $this->assertSame([self::IDM], $search('0123 4567 89ab cdef'));
        $this->assertSame([], $search('01234567')); // 途中までの番号では探せない

        // 同じ IDm は登録できない（編集で、自分の IDm のままなら保存できる）
        $this->post(route('admin.cards.store'), ['idm' => strtolower(self::IDM)])
            ->assertSessionHasErrors(['idm' => 'この IDm の入校証は、既に登録されています。']);
        $card = StudentCard::query()->forIdm(self::IDM)->sole();
        $this->put(route('admin.cards.update', $card), ['student_id' => $owner->id, 'idm' => self::IDM])->assertSessionHasNoErrors();
    }

    // 鍵を替えた：前の鍵を残してある間は、前の鍵で入れた入校証も使える（重ねて登録もされない）。faces:reencrypt のあとは、前の鍵がなくてもよい
    public function test_cards_survive_key_rotation(): void
    {
        $old = 'base64:'.base64_encode(random_bytes(32));
        $new = 'base64:'.base64_encode(random_bytes(32));
        $this->useKeys($old);
        $card = StudentCard::query()->create(['idm' => self::IDM]);

        $this->useKeys($new, $old);
        $this->assertTrue(StudentCard::findOrRegister(self::IDM)->is($card));
        $this->assertSame(1, StudentCard::query()->count());
        $this->artisan('faces:reencrypt')->assertSuccessful();

        $this->useKeys($new);
        $this->assertSame(self::IDM, StudentCard::query()->forIdm(self::IDM)->sole()->idm);
    }

    public function test_card_only_attendance_needs_review(): void
    {
        $room = ClassroomFactory::new()->create();
        $camera = Camera::query()->create(['classroom_id' => $room->id, 'login_id' => 'camera_test', 'password' => 'password123', 'can_login' => true]);
        $camera->updateCheckinState(CheckinMode::Card);
        $subject = $this->wednesdaySubject();
        $subject->schedules()->sole()->rooms()->create(['classroom_id' => $room->id]);
        $this->actingAs($camera, 'camera');
        $students = [];
        foreach ([self::IDM, 'FEDCBA9876543210'] as $idm) {
            $students[$idm] = $this->studentOf($subject);
            $students[$idm]->cards()->create(['idm' => $idm, 'is_active' => true]);
        }
        $touch = function (string $idm) use ($students): Attendance {
            // 毎回のことなので、受付の画面には「要確認」と出さない
            $this->postJson(route('camera.checkin.card'), ['idm' => $idm, 'request_id' => (string) Str::uuid()])
                ->assertOk()->assertJsonPath('result', 'recorded')->assertJsonPath('needs_review', false);

            return Attendance::query()->where('student_id', $students[$idm]->id)->sole();
        };

        $attendance = $touch(self::IDM);
        $this->assertTrue($attendance->needs_review);
        $this->assertStringContainsString('入校証だけで記録した打刻', $attendance->reviewNote());

        config(['school.checkin.card_only_needs_review' => false]);
        $this->assertFalse($touch('FEDCBA9876543210')->needs_review);
    }

    private function useKeys(string $key, string $previous = ''): void
    {
        config(['face.encryption.key' => $key, 'face.encryption.previous_keys' => $previous, 'face.encryption.accept_app_key' => false]);
        $this->app->forgetInstance(FaceDataEncrypter::class);
    }
}
