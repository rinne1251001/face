<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\CheckinMode;
use App\Jobs\PruneExpiredRecords;
use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\Camera;
use App\Models\Student;
use App\Models\Teacher;
use App\Services\CameraUnlock;
use App\Services\Face\FaceIndexVersion;
use Carbon\CarbonImmutable;
use Database\Factories\ClassroomFactory;
use Database\Factories\DepartmentFactory;
use Database\Factories\SubjectFactory;
use Database\Factories\TeacherFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 年度更新で、卒業・退学する生徒と、続けない教師を、いつ停止するか（Admin\AcademicYearController・DeactivateStudents・EndTeacherLogins）
 *   コピー元の年度の最終日までは停止しない（残りの授業を、これまでどおりできる）
 *     生徒 … 次の日に、1日1回の処理（roster:year-end）で停止する ／ 教師 … 次の日の 0 時から（1日1回の処理を待たずに）ログインできない
 *   もう終わった年度からの年度更新 … 登録するとすぐに停止する
 *
 * 2026年度（2026-04-01 〜 2027-03-31）。学科は2年制で、2年生は卒業、1年生は進級。個別調整で、3人目は退学
 */
class YearRolloverTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private const IDM = '0123456789ABCDEF';

    private Student $graduate;

    private Student $firstYear;

    private Student $withdrawn;

    private Teacher $leavingTeacher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool();
        $department = DepartmentFactory::new()->create(['years' => 2]);
        [$this->graduate, $this->firstYear, $this->withdrawn] = [$this->studentOf(), $this->studentOf(), $this->studentOf()];
        $this->graduate->enrollments()->sole()->update(['department_id' => $department->id, 'grade' => 2]);
        $this->firstYear->enrollments()->sole()->update(['department_id' => $department->id, 'grade' => 1]);
        $this->withdrawn->enrollments()->sole()->update(['department_id' => $department->id, 'grade' => 1]);
        $this->graduate->cards()->create(['idm' => self::IDM, 'is_active' => true]);
        $this->withdrawn->cards()->create(['idm' => 'FEDCBA9876543210', 'is_active' => true]);
        $this->leavingTeacher = TeacherFactory::new()->create(['login_id' => 'leaving', 'password' => 'password123']);
        $this->actingAsAdmin();
    }

    // 3月10日に年度更新：卒業・退学する生徒は3月31日の授業まで受付できて、4月1日に停止する
    public function test_leaving_students_stay_active_until_the_last_day_of_the_year(): void
    {
        $this->at('2027-03-10 13:00');
        $this->get(route('admin.years.create'))->assertOk()->assertSeeText('卒業する生徒と、個別調整で「退学」にした生徒は、2026年度の最終日（2027/03/31）までは、これまでどおり出席の受付ができます');
        $this->rollOver()->assertSessionHas('status', fn (string $status): bool => str_contains($status, '卒業・退学する生徒は、2027/03/31までは、これまでどおり出席の受付ができます'));

        $this->assertSame(['graduated', 'promoted', 'withdrawn'], array_map(
            static fn (Student $student): ?string => $student->enrollments()->orderBy('id')->first()?->result?->value,
            [$this->graduate, $this->firstYear, $this->withdrawn],
        ));
        $this->assertActive('2027-03-31');
        $this->get(route('admin.students.index', ['year' => 2026]))->assertOk()->assertSeeText('（3/31まで）');
        $this->get(route('admin.students.edit', [$this->graduate, 'year' => 2026]))->assertOk()->assertSeeText('年度更新で卒業・退学になったため、2027/03/31までが照合の対象です');

        // 最終日（水曜）の授業でも、入校証で受付できる。その日の1日1回の処理でも、停止しない
        $this->at('2027-03-31 08:45');
        $this->assertSame('recorded', $this->touchCard());
        $this->at('2027-03-31 23:59:59');
        $this->yearEnd();
        $this->assertActive('2027-03-31');

        // 次の日に停止する。外した日時は、処理が動いた時刻ではなく、4月1日の 0 時
        $version = app(FaceIndexVersion::class)->current(fresh: true);
        $this->at('2027-04-01 03:10');
        $this->yearEnd();
        $this->assertStopped('2027-04-01 00:00:00');
        $this->assertGreaterThan($version, app(FaceIndexVersion::class)->current(fresh: true)); // 照合の索引からも外れる
        $this->assertTrue($this->firstYear->refresh()->is_active);
    }

    // 1日1回の処理が何日か遅れても、顔写真を残す日数は年度の終わりから数える。管理者が対象に戻したら、もう自動では停止しない
    public function test_late_run_uses_the_scheduled_date_and_manual_changes_win(): void
    {
        $this->at('2027-03-10 13:00');
        $this->rollOver();
        $this->at('2027-04-05 17:00');
        $this->yearEnd();
        $this->assertStopped('2027-04-01 00:00:00');

        $this->graduate->update(['is_active' => true]);
        $this->at('2027-04-06 17:00');
        $this->yearEnd();
        $this->assertSame([true, null, null], [$this->graduate->refresh()->is_active, $this->graduate->deactivated_at, $this->graduate->deactivates_on]);
    }

    // 年度の最終日の年度更新は、まだ年度の中。手で停止したら、決めておいた日は取り消す
    public function test_rollover_on_the_last_day_and_stopping_by_hand(): void
    {
        $this->at('2027-03-31 18:00');
        $this->rollOver();
        $this->assertActive('2027-03-31');

        $this->graduate->update(['is_active' => false]);
        $this->assertSame([false, '2027-03-31 18:00:00', null], [
            $this->graduate->refresh()->is_active, $this->graduate->deactivated_at?->format('Y-m-d H:i:s'), $this->graduate->deactivates_on,
        ]);
    }

    // 授業のコピー：「クラスごとの時間割にする」のチェックも、コピー元のまま引き継ぐ
    public function test_copied_subjects_keep_rooms_by_class(): void
    {
        $this->at('2027-03-10 13:00');
        SubjectFactory::new()->create(['academic_year_id' => $this->year->id, 'name' => '合同授業', 'grade' => 1, 'rooms_by_class' => false]);
        SubjectFactory::new()->create(['academic_year_id' => $this->year->id, 'name' => 'クラス別', 'grade' => 1, 'rooms_by_class' => true]);

        // 画面が送る値（クラスコピーの行には入らない）
        $html = (string) $this->get(route('admin.years.create'))->assertOk()->getContent();
        preg_match_all('/name="((?:subjects|classes)\[\d+\]\[(?:added|rooms_by_class|name)\])" value="([^"]*)"/', $html, $inputs, PREG_SET_ORDER);
        parse_str(implode('&', array_map(static fn (array $input): string => $input[1].'='.rawurlencode($input[2]), $inputs)), $sent);
        $rows = array_filter((array) $sent['subjects'], static fn (array $row): bool => isset($row['name']));
        $this->assertEquals(['合同授業' => '0', 'クラス別' => '1'], array_intersect_key(array_column($rows, 'rooms_by_class', 'name'), ['合同授業' => true, 'クラス別' => true]));
        $this->assertStringNotContainsString('classes[0][rooms_by_class]', $html);

        $this->rollOver(['subjects' => array_map(static fn (array $row): array => $row + ['copy' => '1', 'grade' => '1'], $rows)]);
        $copied = AcademicYear::query()->where('year', 2027)->sole()->subjects()->pluck('rooms_by_class', 'name');
        $this->assertSame([false, true], [$copied['合同授業'], $copied['クラス別']]);
    }

    // 続けない教師：3月31日いっぱいは、授業の画面も使える。4月1日の 0 時に、1日1回の処理を待たずにログアウトになり、ログインもできない
    public function test_leaving_teachers_can_log_in_until_the_last_day_of_the_year(): void
    {
        $this->at('2027-03-10 13:00');
        $this->get(route('admin.years.create'))->assertOk()->assertSeeText('チェックを外した教師は、2026年度の最終日（2027/03/31）まではログインできて');
        $this->rollOver()->assertSessionHas('status', fn (string $status): bool => str_contains($status, '続けない教師1人は、2027/03/31まではログインできます'));
        $this->assertSame('2027-03-31', $this->leavingTeacher->refresh()->loginUntil()?->toDateString());
        $this->get(route('admin.teachers.index'))->assertOk()->assertSeeText('ログイン可（3/31まで）');
        $this->get(route('admin.teachers.edit', $this->leavingTeacher))->assertOk()->assertSeeText('2027/03/31までログインできます');

        // 担任の候補：今年度のクラスには出て、新しい年度のクラスには出ない
        $names = fn (int $year): array => collect($this->get(route('admin.classes.create', ['year' => $year]))->assertOk()->viewData('teacherOptions'))->pluck('login_id')->all();
        $this->assertContains('leaving', $names(2026));
        $this->assertNotContains('leaving', $names(2027));

        $this->at('2027-03-31 23:59:59');
        $this->yearEnd();
        $this->teacherLogin()->assertRedirect(route('teacher.dashboard'));
        $this->get(route('teacher.dashboard'))->assertOk();
        $this->assertTrue($this->unlockCamera());

        $this->at('2027-04-01 00:00:00');
        $this->get(route('teacher.dashboard'))->assertRedirect(route('teacher.login'));
        $this->teacherLogin()->assertSessionHasErrors(['login_id' => 'ログインIDまたはパスワードが違います。']);
        $this->assertGuest('teacher');
        $this->assertFalse($this->unlockCamera());

        // 1日1回の処理で「ログイン可」も外れる。管理者が戻したら、もう自動では変えない
        $this->yearEnd();
        $this->assertSame([false, null], [$this->leavingTeacher->refresh()->can_login, $this->leavingTeacher->login_ends_on]);
        $this->leavingTeacher->update(['can_login' => true]);
        $this->at('2027-04-02 17:00');
        $this->yearEnd();
        $this->assertTrue($this->leavingTeacher->refresh()->canLogin());
    }

    public function test_rollover_after_the_year_has_ended_stops_everyone_immediately(): void
    {
        $this->at('2027-04-01 09:00');
        $this->get(route('admin.years.create'))->assertOk()->assertSeeText('登録するとすぐに照合の対象から外れ')->assertSeeText('年度を登録するとログインできなくなります');
        $this->rollOver()->assertSessionHas('status', fn (string $status): bool => ! str_contains($status, '受付ができます') && str_contains($status, '教師1人をログインできない設定にしました'));

        $this->assertStopped('2027-04-01 09:00:00');
        $this->assertSame([false, null], [$this->leavingTeacher->refresh()->can_login, $this->leavingTeacher->login_ends_on]);
    }

    // もともと停止していた生徒・ログインできない教師は、そのまま（日時も変えない・外す日も決めない）
    public function test_already_stopped_people_are_left_as_they_are(): void
    {
        $stopped = $this->studentOf();
        $stopped->enrollments()->sole()->update(['department_id' => $this->graduate->enrollments()->sole()->department_id, 'grade' => 2]);
        $stopped->update(['is_active' => false]); // 2026-12-16 08:35

        $this->leavingTeacher->update(['can_login' => false]);

        $this->at('2027-03-10 13:00');
        $this->rollOver()->assertSessionHas('status', fn (string $status): bool => ! str_contains($status, '教師'));

        $this->assertNull($this->leavingTeacher->refresh()->login_ends_on);
        $this->assertSame(['2026-12-16 08:35:00', null], [$stopped->refresh()->deactivated_at?->format('Y-m-d H:i:s'), $stopped->deactivates_on]);
    }

    // 古い記録の削除（records:prune）は、生徒・教師を停止しない。cron がない環境では、1日1回のジョブが両方をする
    public function test_pruning_records_does_not_stop_anyone_but_the_daily_job_does(): void
    {
        $this->at('2027-03-10 13:00');
        $this->rollOver();
        $this->at('2027-04-01 17:00');

        $this->artisan('records:prune')->assertSuccessful();
        $this->assertTrue($this->graduate->refresh()->is_active);
        $this->assertTrue($this->leavingTeacher->refresh()->can_login);

        PruneExpiredRecords::dispatchSync();
        $this->assertStopped('2027-04-01 00:00:00');
        $this->assertFalse($this->leavingTeacher->refresh()->can_login);
    }

    public function test_year_end_command_reports_how_many_were_stopped(): void
    {
        $this->artisan('roster:year-end')->expectsOutputToContain('停止する生徒・教師はいません')->assertSuccessful();
        $this->at('2027-03-10 13:00');
        $this->rollOver();
        $this->at('2027-04-01 03:00');
        $this->artisan('roster:year-end')->expectsOutputToContain('生徒2人を停止し、教師1人をログインできない設定にしました')->assertSuccessful();
        $this->artisan('roster:year-end')->expectsOutputToContain('停止する生徒・教師はいません')->assertSuccessful();
    }

    // 1日1回の処理（cron の roster:year-end と同じもの）
    private function yearEnd(): void
    {
        $this->artisan('roster:year-end')->assertSuccessful();
    }

    /**
     * 2027年度を登録する（3人目の生徒は退学、教師 leaving は続けない）
     *
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    /** @param  array<string, mixed>  $values */
    private function rollOver(array $values = []): TestResponse
    {
        return $this->post(route('admin.years.store'), [
            'year' => 2027, 'start_date' => '2027-04-01', 'end_date' => '2028-03-31',
            'adjustments' => [['student_id' => $this->withdrawn->id, 'action' => 'withdraw']],
            'teachers' => [$this->leavingTeacher->id => ['listed' => '1']], // 「コピー」のチェックは外れている
            'form_end' => '1',
        ] + $values)->assertSessionHasNoErrors()->assertRedirect(route('admin.years.index', ['year' => 2027]));
    }

    /** @return TestResponse<\Symfony\Component\HttpFoundation\Response> */
    private function teacherLogin(): TestResponse
    {
        return $this->post(route('teacher.login'), ['login_id' => 'leaving', 'password' => 'password123']);
    }

    // 教室のカメラの画面のパスワード確認に、この教師のパスワードが使えるか
    private function unlockCamera(): bool
    {
        $camera = Camera::query()->firstOrCreate(['login_id' => 'camera_unlock'], ['classroom_id' => ClassroomFactory::new()->create()->id, 'password' => 'password123', 'can_login' => true]);
        $request = Request::create('/', 'POST', ['login_id' => 'leaving', 'password' => 'password123']);
        try {
            app(CameraUnlock::class)->check($request, $camera);

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse($time, config()->string('app.timezone')));
    }

    private function assertActive(string $until): void
    {
        foreach ([$this->graduate, $this->withdrawn] as $student) {
            $student->refresh();
            $this->assertSame([true, null, $until], [$student->is_active, $student->deactivated_at, $student->activeUntil()?->toDateString()]);
            $this->assertTrue($student->cards()->sole()->is_active);
        }
    }

    private function assertStopped(string $at): void
    {
        foreach ([$this->graduate, $this->withdrawn] as $student) {
            $student->refresh();
            $this->assertSame([false, $at, null, null], [
                $student->is_active, $student->deactivated_at?->format('Y-m-d H:i:s'), $student->deactivates_on, $student->activeUntil(),
            ]);
            $this->assertFalse($student->cards()->sole()->is_active);
        }
    }

    // 教室のカメラ（入校証のみの受付）で、卒業する生徒の入校証をかざす
    private function touchCard(): string
    {
        $room = ClassroomFactory::new()->create();
        $camera = Camera::query()->create(['classroom_id' => $room->id, 'login_id' => 'camera_test', 'password' => 'password123', 'can_login' => true]);
        $camera->updateCheckinState(CheckinMode::Card);
        $subject = $this->wednesdaySubject();
        $subject->schedules()->sole()->rooms()->create(['classroom_id' => $room->id]);
        $subject->students()->attach($this->graduate->id);

        $result = $this->actingAs($camera, 'camera')->postJson(route('camera.checkin.card'), ['idm' => self::IDM, 'request_id' => (string) Str::uuid()])->assertOk()->json('result');
        $this->assertSame(1, Attendance::query()->where('student_id', $this->graduate->id)->count());

        return is_string($result) ? $result : '';
    }
}
