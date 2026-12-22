<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Actions\Attendance\ApplyManualChanges;
use App\Actions\Attendance\ConfirmReviews;
use App\Actions\Attendance\ManualChange;
use App\Actions\Checkin\RecordAttendance;
use App\Enums\AttendanceMethod;
use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\AttendanceChange;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\Checkin\CheckinOutcome;
use App\Services\Checkin\CheckinTime;
use App\Services\Checkin\LessonSlot;
use App\Services\CheckinWindow;
use Carbon\CarbonImmutable;
use Database\Factories\TeacherFactory;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 出席の書き込みの、データベースごとの動き（ApplyManualChanges・RecordAttendance）
 *   受付と先生の変更が重なったとき：受付が作った記録を先生が変えたら、先生の変更を残す
 *
 * RefreshDatabase はテスト全体を1つのトランザクションで包むので、
 *   ・ApplyManualChanges の READ COMMITTED（トランザクションの外でだけ付ける）が一度も実行されない
 *   ・createOrFirst の「一意制約違反 → 読み直し」が、本番と違うトランザクションの中で動く
 * そのため、このクラスだけ DatabaseMigrations（テストごとに作り直し、トランザクションで包まない）にする
 * MySQL・MariaDB 専用の動きなので、CI では MariaDB でも動かす（.github/workflows/tests.yml）
 */
class AttendanceWritesTest extends TestCase
{
    use BuildsSchool;
    use DatabaseMigrations;

    private Teacher $teacher;

    private Subject $subject;

    private Student $student;

    private CarbonImmutable $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSchool();
        $this->teacher = TeacherFactory::new()->create();
        $this->subject = $this->wednesdaySubject($this->teacher);
        $this->student = $this->studentOf($this->subject);
        $this->today = CarbonImmutable::parse(self::TODAY);
    }

    public function test_manual_changes_use_read_committed_only_on_mysql(): void
    {
        $statements = [];
        DB::listen(function ($query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $result = app(ApplyManualChanges::class)->handle([$this->change(AttendanceStatus::Present)], $this->teacher, $this->today);

        $this->assertSame(1, $result->applied);
        $issued = collect($statements)->contains(fn (string $sql): bool => str_contains($sql, 'READ COMMITTED'));
        $this->assertSame(in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true), $issued);
    }

    public function test_manual_changes_create_update_and_delete_with_audit_log(): void
    {
        $apply = app(ApplyManualChanges::class);

        $apply->handle([$this->change(AttendanceStatus::Late)], $this->teacher, $this->today);
        $this->assertSame(AttendanceStatus::Late, Attendance::query()->sole()->status);

        $apply->handle([$this->change(AttendanceStatus::Excused)], $this->teacher, $this->today);
        $this->assertSame(AttendanceStatus::Excused, Attendance::query()->sole()->status);

        $this->assertSame(0, $apply->handle([$this->change(AttendanceStatus::Excused)], $this->teacher, $this->today)->applied); // 変わらなければ数えない

        $apply->handle([$this->change(null)], $this->teacher, $this->today);
        $this->assertSame(0, Attendance::query()->count());

        $this->assertSame(
            [[null, 'late'], ['late', 'excused'], ['excused', null]],
            AttendanceChange::query()->orderBy('id')->get()->map(fn (AttendanceChange $c) => [$c->before_status, $c->after_status])->all(),
        );
    }

    // 画面を開いたあとで受付が「出席」を記録していた：未記録のつもりの「欠席」では上書きしない（ほかのセルは反映する）
    public function test_cells_changed_after_the_table_was_shown_are_not_overwritten(): void
    {
        $other = $this->studentOf($this->subject);
        $this->recordCheckin((string) Str::uuid());

        $result = app(ApplyManualChanges::class)->handle([
            $this->change(AttendanceStatus::Absent, expected: null),
            new ManualChange($other->id, $this->subject->id, 1, AttendanceStatus::Absent, expected: null),
        ], $this->teacher, $this->today);

        $this->assertSame(1, $result->applied);
        $this->assertCount(1, $result->conflicts);
        $this->assertSame($this->student->id, $result->conflicts[0]['change']->studentId);
        $this->assertSame(AttendanceStatus::Present, $result->conflicts[0]['current']);
        $this->assertSame(AttendanceStatus::Present, Attendance::query()->where('student_id', $this->student->id)->sole()->status);
        $this->assertSame(AttendanceStatus::Absent, Attendance::query()->where('student_id', $other->id)->sole()->status);
        $this->assertSame(0, AttendanceChange::query()->where('student_id', $this->student->id)->count());

        // 画面で「出席」を見てから変えたのなら、反映する
        $result = app(ApplyManualChanges::class)->handle([$this->change(AttendanceStatus::Absent, AttendanceStatus::Present)], $this->teacher, $this->today);
        $this->assertSame([1, []], [$result->applied, $result->conflicts]);
    }

    // 手動の「欠席」のあとで、朝かざした打刻が遅れて届いた：出欠は変えずに「要確認」を付け、食い違いを記録する
    public function test_delayed_punch_against_a_manual_record_is_flagged_for_review(): void
    {
        $this->travelTo($this->today->setTime(9, 30));
        app(ApplyManualChanges::class)->handle([$this->change(AttendanceStatus::Absent)], $this->teacher, $this->today);
        $requestId = (string) Str::uuid();

        $outcome = $this->recordCheckin($requestId, $this->today->setTime(8, 45));

        $this->assertCount(1, $outcome->existing);
        $attendance = Attendance::query()->sole();
        $this->assertSame([AttendanceStatus::Absent, AttendanceMethod::Manual, true], [$attendance->status, $attendance->method, $attendance->needs_review]);
        $this->assertStringContainsString('08:45:00', $attendance->reviewNote());
        $conflict = AttendanceChange::query()->where('action', AttendanceChange::ACTION_CONFLICT)->sole();
        $this->assertSame(['absent', 'present', $requestId, null], [$conflict->before_status, $conflict->after_status, $conflict->request_id, $conflict->teacher_id]);

        // 先生が確認済みにしたあとで、同じ受付が送り直されても、印は戻らない
        app(ConfirmReviews::class)->handle(Attendance::query(), [$attendance->id], $this->teacher);
        $this->recordCheckin($requestId, $this->today->setTime(8, 45));
        $this->assertFalse(Attendance::query()->sole()->needs_review);
        $this->assertSame(1, AttendanceChange::query()->where('action', AttendanceChange::ACTION_CONFLICT)->count());
    }

    // 手動の出欠と同じ内容の打刻・遅れていない打刻では、「要確認」を付けない
    public function test_agreeing_or_immediate_punch_does_not_flag_the_manual_record(): void
    {
        $this->travelTo($this->today->setTime(9, 30));
        app(ApplyManualChanges::class)->handle([$this->change(AttendanceStatus::Present)], $this->teacher, $this->today);

        $this->recordCheckin((string) Str::uuid(), $this->today->setTime(8, 45)); // 出席どうし
        $this->recordCheckin((string) Str::uuid());                                // その場の打刻（遅刻）

        $this->assertFalse(Attendance::query()->sole()->needs_review);
        $this->assertSame(0, AttendanceChange::query()->where('action', AttendanceChange::ACTION_CONFLICT)->count());
    }

    public function test_checkin_on_existing_record_reads_it_back_without_error(): void
    {
        // 先に手動で記録されている（一意索引 student_id・subject_id・date・period が同じ行）
        app(ApplyManualChanges::class)->handle([$this->change(AttendanceStatus::Absent)], $this->teacher, $this->today);

        // あとから届いた受付は、createOrFirst の「一意制約違反 → 読み直し」で、先の記録を返す（上書きしない）
        $outcome = app(RecordAttendance::class)->handle(
            $this->student,
            [new LessonSlot($this->subject, 1, CheckinWindow::for($this->today, 1))],
            AttendanceMethod::Face,
            app(CheckinTime::class)->resolve(null, CarbonImmutable::now()),
            (string) Str::uuid(),
            ['teacher_id' => $this->teacher->id],
        );

        $this->assertSame([], $outcome->recorded);
        $this->assertCount(1, $outcome->existing);
        $this->assertSame(AttendanceStatus::Absent, Attendance::query()->sole()->status);
    }

    // 受付が記録を作った直後（作ったあとの「先生の変更」の確かめ直しの前）に、先生が表から欠席にして保存した
    //   受付の取り消しで、先生の欠席を消さない（返事は「先生が変更済み」。先生の欠席が残る）
    public function test_teacher_change_right_after_checkin_created_the_record_is_kept(): void
    {
        $fired = false;
        Attendance::created(function () use (&$fired): void {
            if ($fired) {
                return;
            }
            $fired = true;
            app(ApplyManualChanges::class)->handle([$this->change(AttendanceStatus::Absent)], $this->teacher, $this->today);
        });

        $outcome = $this->recordCheckin((string) Str::uuid());

        $this->assertTrue($fired);
        $this->assertSame([], $outcome->recorded);
        $this->assertCount(1, $outcome->revised);
        $attendance = Attendance::query()->sole();
        $this->assertSame(AttendanceStatus::Absent, $attendance->status);
        $this->assertSame(AttendanceMethod::Manual, $attendance->method);
        $this->assertSame($this->teacher->id, $attendance->teacher_id);
        $this->assertSame(
            [['present', 'absent']],
            AttendanceChange::query()->get()->map(fn (AttendanceChange $c) => [$c->before_status, $c->after_status])->all(),
        );
    }

    // 受付が記録を作った直後に、先生が記録を消した：作った記録は取り消したまま（先生の「未記録」のまま）
    public function test_teacher_delete_right_after_checkin_created_the_record_stays_deleted(): void
    {
        $fired = false;
        Attendance::created(function () use (&$fired): void {
            if ($fired) {
                return;
            }
            $fired = true;
            app(ApplyManualChanges::class)->handle([$this->change(null)], $this->teacher, $this->today);
        });

        $outcome = $this->recordCheckin((string) Str::uuid());

        $this->assertCount(1, $outcome->revised);
        $this->assertSame(0, Attendance::query()->count());
    }

    // 先生の変更の記録は、その受付の生徒の分だけを見る（同じ request_id が、ほかの生徒の変更の記録に残っていても記録する）
    public function test_changes_of_another_student_with_same_request_id_do_not_block_checkin(): void
    {
        $requestId = (string) Str::uuid();
        $other = $this->studentOf($this->subject);
        AttendanceChange::query()->create([
            'student_id' => $other->id,
            'subject_id' => $this->subject->id,
            'date' => $this->today->toDateString(),
            'period' => 1,
            'action' => AttendanceChange::ACTION_CHANGE,
            'before_status' => 'present',
            'after_status' => null,
            'request_id' => $requestId,
            'teacher_id' => $this->teacher->id,
        ]);

        $outcome = $this->recordCheckin($requestId);

        $this->assertCount(1, $outcome->recorded);
        $this->assertSame([], $outcome->revised);
        $this->assertSame(1, Attendance::query()->where('student_id', $this->student->id)->count());
    }

    // $capturedAt … かざした・写した時刻（null なら、届いた時刻で判定する受付）
    private function recordCheckin(string $requestId, ?CarbonImmutable $capturedAt = null): CheckinOutcome
    {
        return app(RecordAttendance::class)->handle(
            $this->student,
            [new LessonSlot($this->subject, 1, CheckinWindow::for($this->today, 1))],
            AttendanceMethod::Face,
            app(CheckinTime::class)->resolve($capturedAt?->utc()->format(CheckinTime::CLIENT_FORMAT), CarbonImmutable::now()),
            $requestId,
            ['teacher_id' => $this->teacher->id],
        );
    }

    // 画面には、いまの記録が出ていたものとする（$expected を渡すと、その出欠が出ていたものとする）
    private function change(?AttendanceStatus $status, AttendanceStatus|false|null $expected = false): ManualChange
    {
        $shown = $expected === false ? Attendance::query()->where('student_id', $this->student->id)->first()?->status : $expected;

        return new ManualChange(studentId: $this->student->id, subjectId: $this->subject->id, period: 1, status: $status, expected: $shown);
    }
}
