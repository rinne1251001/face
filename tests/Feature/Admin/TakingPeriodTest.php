<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Actions\Roster\ChangeTaking;
use App\Enums\AttendanceStatus;
use App\Enums\CheckinMode;
use App\Models\Camera;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\AttendanceStats;
use App\Services\LessonRoster;
use App\Services\TakingPeriod;
use App\Services\TimetableVersion;
use Carbon\CarbonImmutable;
use Database\Factories\AttendanceFactory;
use Database\Factories\ClassroomFactory;
use Database\Factories\DepartmentFactory;
use Database\Factories\SchoolClassFactory;
use Database\Factories\TeacherFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 受講の期間（TakingPeriod・ChangeTaking）：年度の途中で受講を始めた・やめた生徒
 *   ・始める前のコマは欠席に数えない・出席一覧に出さない・受付しない
 *   ・やめても、それまでの出欠は、集計にも過去の出席一覧にも残る
 *
 * 2026年度。水曜1限の授業。10/7〜12/9 の7回は、もう出欠を取ってある（$regular は全部出席）。今日は 12/16（水）17:00
 */
class TakingPeriodTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private const HELD = ['2026-10-07', '2026-10-14', '2026-10-21', '2026-11-04', '2026-11-11', '2026-12-02', '2026-12-09'];

    private Teacher $teacher;

    private Subject $subject;

    private Student $regular;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool('17:00:00');
        $this->actingAsAdmin();
        $this->teacher = TeacherFactory::new()->create();
        $this->subject = $this->wednesdaySubject($this->teacher);
        $this->regular = $this->studentOf($this->subject);
        foreach (self::HELD as $day) {
            $this->attend($this->regular, $day);
        }
    }

    // 生徒の画面から、途中で受講を始める：始める前の7回は、欠席に数えない
    public function test_joining_from_the_student_screen_does_not_count_earlier_lessons_as_absent(): void
    {
        $student = $this->studentOf();
        $this->saveStudent($student, [$this->subject->id]);
        $this->assertSame([[self::TODAY, TakingPeriod::NO_END]], $this->periods($student));

        $this->attend($student, self::TODAY);
        $this->attend($this->regular, self::TODAY);
        $this->assertSame(['present' => 1, 'absent' => 0, 'rate' => 100], $this->rate($student));
        $this->assertSame(['present' => 8, 'absent' => 0, 'rate' => 100], $this->rate($this->regular));

        // 受付・出席一覧：始めた日からだけ
        $this->assertFalse($this->takes($student, '2026-12-09'));
        $this->assertTrue($this->takes($student, self::TODAY));
        $this->assertSame([$this->regular->id], $this->tableStudents('2026-12-09'));
        $this->assertEqualsCanonicalizing([$this->regular->id, $student->id], $this->tableStudents(self::TODAY));

        // 始める前の日の出欠は、送っても反映しない
        $this->actingAs($this->teacher, 'teacher')->put(route('teacher.subjects.attendance.update', $this->subject), [
            'date' => '2026-12-09', 'statuses' => [$student->id => [1 => 'absent']], 'before' => json_encode(["{$student->id}-1" => AttendanceStatus::UNRECORDED]),
        ])->assertSessionHasErrors(['statuses' => 'この日の表にない生徒・時限が含まれていたため、反映しませんでした。表が変わっています。確認してから、もう一度反映してください。']);
    }

    // 受講をやめる：きのうまで受けたことになり、それまでの出欠（来なかったコマの欠席も）は残る。そのあとのコマは数えない
    public function test_leaving_keeps_the_attendance_until_then(): void
    {
        $student = $this->studentOf($this->subject);
        $this->attend($student, '2026-12-09');
        $before = $this->rate($student);
        $this->assertSame(['present' => 1, 'absent' => 6, 'rate' => 14], $before);

        $this->saveStudent($student, []);
        $this->assertSame([[TakingPeriod::FROM_START, '2026-12-15']], $this->periods($student));
        $this->assertSame([], $student->subjects()->pluck('subjects.id')->all());

        $this->attend($this->regular, self::TODAY);
        $this->assertSame($before, $this->rate($student));
        $this->assertEqualsCanonicalizing([$this->regular->id, $student->id], $this->tableStudents('2026-12-09'));
        $this->assertSame([$this->regular->id], $this->tableStudents(self::TODAY));
        $this->assertFalse($this->takes($student, self::TODAY));

        // 担任の画面・分析：クラスの表は受けていた日だけ、生徒の分析にはやめた授業も「〇日まで受講」と出る
        $class = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id]);
        $class->teachers()->attach($this->teacher->id);
        $student->enrollments()->sole()->update(['school_class_id' => $class->id]);
        $this->actingAs($this->teacher, 'teacher');
        $this->get(route('teacher.classes.show', [$class, 'date' => '2026-12-09']))->assertOk()->assertSee("statuses[{$student->id}][{$this->subject->id}][1]", false);
        $this->get(route('teacher.classes.show', [$class, 'date' => self::TODAY]))->assertOk()->assertDontSee("statuses[{$student->id}][{$this->subject->id}][1]", false);
        $this->get(route('teacher.analyses.student', $student))->assertOk()->assertSee('（12/15まで受講）');
    }

    // まちがって外して、すぐに戻す … 1つの期間に戻る ／ 間をあけて、また始める … 間のコマは数えない
    public function test_rejoining_merges_or_keeps_the_gap(): void
    {
        $student = $this->studentOf($this->subject);
        $this->saveStudent($student, []);
        $this->saveStudent($student, [$this->subject->id]);
        $this->assertSame([[TakingPeriod::FROM_START, TakingPeriod::NO_END]], $this->periods($student));

        $this->at('2026-10-15 09:00');
        $this->saveStudent($student, []);
        $this->at('2026-12-08 09:00');
        $this->saveStudent($student, [$this->subject->id]);
        $this->assertSame([[TakingPeriod::FROM_START, '2026-10-14'], ['2026-12-08', TakingPeriod::NO_END]], $this->periods($student));
        $this->at(self::TODAY.' 17:00');
        $this->assertSame(['present' => 0, 'absent' => 3, 'rate' => 0], $this->rate($student)); // 10/7・10/14・12/9
        $this->actingAs($this->teacher, 'teacher')->get(route('teacher.analyses.student', $student))->assertOk()->assertDontSee('まで受講）');
    }

    // まだ出欠を取っていない授業・ほかの年度の準備なら、年度の最初から。その日のうちに外した生徒は、受けていなかったことになる
    public function test_changes_before_the_first_lesson_apply_from_the_start_of_the_year(): void
    {
        $student = $this->studentOf();
        $new = $this->wednesdaySubject();
        $this->attend($this->regular, self::TODAY, $new); // 今日はじめて出欠を取った授業
        $this->saveStudent($student, [$new->id, $this->subject->id]);
        $this->assertSame([[TakingPeriod::FROM_START, TakingPeriod::NO_END]], $this->periods($student, $new));
        $this->assertSame([[self::TODAY, TakingPeriod::NO_END]], $this->periods($student));

        $this->saveStudent($student, []);
        $this->assertSame([], [...$this->periods($student, $new), ...$this->periods($student)]);
    }

    // 授業の画面：開始日を生徒ごとに変えられる（空なら年度の最初から）。「登録の間違い」なら、期間ごとなかったことにする
    public function test_start_dates_are_edited_on_the_subject_screen(): void
    {
        $student = $this->studentOf();
        $html = $this->get(route('admin.subjects.edit', $this->subject))->assertOk();
        $this->assertSame([self::TODAY, "[{$this->regular->id}]"], [$html->viewData('defaultStart'), $html->viewData('studentsBefore')]);

        $this->saveSubject([$this->regular, $student], [$this->regular], [$this->regular->id => '', $student->id => '2026-12-02'])->assertSessionHasNoErrors();
        $this->assertSame([['2026-12-02', TakingPeriod::NO_END]], $this->periods($student));
        $this->assertSame(['present' => 0, 'absent' => 2, 'rate' => 0], $this->rate($student));
        $this->assertSame([$this->regular->id => '', $student->id => '2026-12-02'], $this->get(route('admin.subjects.edit', $this->subject))->viewData('studentStarts'));

        // 遅くする・早くする・年度の最初からに戻す（外さなくても直せる）
        foreach (['2026-12-09' => ['2026-12-09', 1], '2026-11-11' => ['2026-11-11', 3], '' => [TakingPeriod::FROM_START, 7], '2026-04-01' => [TakingPeriod::FROM_START, 7]] as $sent => [$start, $absent]) {
            $this->saveSubject([$this->regular, $student], [$this->regular, $student], [$student->id => $sent])->assertSessionHasNoErrors();
            $this->assertSame([[$start, TakingPeriod::NO_END]], $this->periods($student));
            $this->assertSame($absent, $this->rate($student)['absent']);
        }
        $this->saveSubject([$this->regular, $student], [$this->regular, $student], [$student->id => '2027-04-01'])->assertSessionHasErrors("student_starts.{$student->id}");

        $this->saveSubject([$this->regular], [$this->regular, $student], never: true)->assertSessionHasNoErrors()->assertSessionHas('status', '保存しました。受講生を1人外しました。');
        $this->assertSame([], $this->periods($student));
        $this->assertSame(0, $this->rate($student)['absent']);
    }

    // クラスの画面・一斉追加から受講を始めたときも、出欠を取り始めている授業は今日から
    public function test_class_screen_and_bulk_store_start_from_today(): void
    {
        $class = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id]);
        $student = $this->studentOf(null, $class->id);
        $form = ['name' => $class->name, 'grade' => 1];
        $this->put(route('admin.classes.update', $class), $form + ['subject_ids' => [$this->subject->id], 'subjects_before' => '{}'])->assertSessionHasNoErrors()
            ->assertSessionHas('status', "保存しました。受講する授業に「{$this->subject->name}」（1人）を追加しました。");
        $this->assertSame([[self::TODAY, TakingPeriod::NO_END]], $this->periods($student));
        $this->travel(7)->days();
        $this->put(route('admin.classes.update', $class), $form + ['subjects_before' => json_encode(['ids' => [$this->subject->id]])])->assertSessionHasNoErrors()
            ->assertSessionHas('status', "保存しました。受講する授業から「{$this->subject->name}」（1人）を外しました。");
        $this->assertSame([[self::TODAY, '2026-12-22']], $this->periods($student));

        $new = $this->wednesdaySubject();
        $this->post(route('admin.students.bulk.store'), [
            'year' => 2026, 'department_id' => DepartmentFactory::new()->create(['years' => 2])->id, 'grade' => 1, 'is_active' => '1', 'form_end' => '1',
            'students' => [['name' => '編入生', 'furigana' => 'ヘンニュウセイ', 'student_number' => 'T0001']],
            'subject_ids' => [$this->subject->id, $new->id],
        ])->assertSessionHasNoErrors();
        $transfer = Student::query()->where('student_number', 'T0001')->sole();
        $this->assertSame([['2026-12-23', TakingPeriod::NO_END]], $this->periods($transfer));
        $this->assertSame([[TakingPeriod::FROM_START, TakingPeriod::NO_END]], $this->periods($transfer, $new));
    }

    // 画面を開いている間に、ほかの管理者が受講生を足した・外した：保存しないで、いまの受講生に合わせた画面に戻す
    public function test_subject_is_not_saved_when_the_roster_changed_after_opening(): void
    {
        [$added, $removed, $picked] = [$this->studentOf(), $this->studentOf($this->subject), $this->studentOf()];
        $opened = [$this->regular, $removed];
        app(ChangeTaking::class)->start([$this->subject->id], [$added->id]);
        app(ChangeTaking::class)->stop([$this->subject->id], [$removed->id]);

        $edit = route('admin.subjects.edit', $this->subject);
        $this->from($edit)->saveSubject([$this->regular, $removed, $picked], $opened, name: '変えた名前')
            ->assertRedirect($edit);
        $this->assertNotSame('変えた名前', $this->subject->refresh()->name);
        $this->assertEqualsCanonicalizing([$this->regular->id, $added->id], $this->subject->students()->pluck('students.id')->all());

        // 戻った画面：入力した名前と、この画面で足した生徒は残り、ほかの画面の変更も入っている。そのまま保存できる
        $html = $this->get($edit)->assertOk()->assertSee('変えた名前')->assertSeeText("増えた生徒：{$added->name}")->assertSeeText("外れた生徒：{$removed->name}");
        $this->assertEqualsCanonicalizing([$this->regular->id, $added->id, $picked->id], $html->viewData('selectedStudentIds'));
        $this->assertSame(self::TODAY, $html->viewData('studentStarts')[$added->id]);
        $this->assertEqualsCanonicalizing([$this->regular->id, $added->id], json_decode((string) $html->viewData('studentsBefore'), true));
        $this->saveSubject([$this->regular, $added, $picked], [$this->regular, $added], name: '変えた名前')->assertSessionHasNoErrors();
        $this->assertSame(3, $this->subject->students()->count());

        // 同じ保存がもう一度届いた（ボタンを2回押した）：もう保存されているので、断らない
        $this->saveSubject([$this->regular, $added, $picked], [$this->regular, $added], name: '変えた名前')->assertSessionHasNoErrors();
    }

    // 教室のカメラ（入校証のみ）：明日から受ける生徒は、今日はまだ受け付けない。生徒ごとに選んだ教室があっても同じ
    public function test_camera_accepts_only_students_taking_the_subject_that_day(): void
    {
        $this->at(self::TODAY.' 08:35');
        $room = ClassroomFactory::new()->create();
        $this->subject->schedules()->sole()->rooms()->create(['classroom_id' => $room->id]);
        $camera = Camera::query()->create(['classroom_id' => $room->id, 'login_id' => 'camera_test', 'password' => 'password123', 'can_login' => true]);
        $camera->updateCheckinState(CheckinMode::Card);
        [$tomorrow, $today] = [$this->studentOf(), $this->studentOf()];
        $this->saveSubject([$this->regular, $tomorrow, $today], [$this->regular], [$tomorrow->id => '2026-12-17', $today->id => self::TODAY])->assertSessionHasNoErrors();
        DB::table('subject_student_rooms')->insert(['subject_id' => $this->subject->id, 'student_id' => $tomorrow->id, 'day_of_week' => 3, 'classroom_id' => $room->id]);
        // 時間割の行は、授業の保存で作り直されている
        $this->subject->schedules()->sole()->rooms()->create(['classroom_id' => $room->id]);
        app(TimetableVersion::class)->bump();

        foreach ([[$tomorrow, '0123456789ABCDEF', 'not_enrolled'], [$today, 'FEDCBA9876543210', 'recorded']] as [$student, $idm, $result]) {
            $student->cards()->create(['idm' => $idm, 'is_active' => true]);
            $this->actingAs($camera->refresh(), 'camera')->postJson(route('camera.checkin.card'), ['idm' => $idm, 'request_id' => (string) Str::uuid()])
                ->assertOk()->assertJsonPath('result', $result);
        }
    }

    // 前に開いた画面（開いたときの受講生を送ってこない）は、保存しない
    public function test_old_screen_without_the_opened_roster_is_refused(): void
    {
        $this->put(route('admin.subjects.update', $this->subject), ['name' => 'x', 'grade' => 1, 'students_listed' => '1', 'student_ids' => [], 'form_end' => '1'])
            ->assertSessionHasErrors('students_before');
        $this->assertSame(1, $this->subject->students()->count());
    }

    private function attend(Student $student, string $day, ?Subject $subject = null): void
    {
        AttendanceFactory::new()->create(['student_id' => $student->id, 'subject_id' => ($subject ?? $this->subject)->id, 'date' => $day, 'period' => 1, 'status' => 'present']);
    }

    /** @param  list<int>  $subjectIds */
    private function saveStudent(Student $student, array $subjectIds): void
    {
        $this->put(route('admin.students.update', [$student, 'year' => 2026]), [
            'name' => $student->name, 'furigana' => 'セイト', 'student_number' => $student->student_number, 'is_active' => '1',
            'department_id' => $student->enrollments()->sole()->department_id, 'grade' => 1, 'subject_ids' => $subjectIds, 'subjects_before' => json_encode(['ids' => $student->subjects()->pluck('subjects.id')->all()]),
        ])->assertSessionHasNoErrors()->assertRedirect();
    }

    /**
     * @param  list<Student>  $checked  チェックした生徒
     * @param  list<Student>  $opened  画面を開いたときの受講生
     * @param  array<int, string>  $starts
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function saveSubject(array $checked, array $opened, array $starts = [], bool $never = false, ?string $name = null): TestResponse
    {
        $ids = static fn (array $students): array => array_map(static fn (Student $student): int => $student->id, $students);

        return $this->put(route('admin.subjects.update', $this->subject), [
            'name' => $name ?? $this->subject->name, 'grade' => 1, 'days' => ['3'], 'schedules' => [3 => ['period_start' => 1, 'period_end' => 1]], 'teacher_ids' => [$this->teacher->id],
            'students_listed' => '1', 'student_ids' => $ids($checked), 'student_starts' => $starts, 'students_before' => json_encode($ids($opened)), 'schedules_before' => '{}', 'students_never' => $never ? '1' : null,
            'form_end' => '1',
        ]);
    }

    /** @return list<array{0: string, 1: string}> */
    private function periods(Student $student, ?Subject $subject = null): array
    {
        return array_values(DB::table(TakingPeriod::TABLE)->where('student_id', $student->id)->where('subject_id', ($subject ?? $this->subject)->id)
            ->orderBy('starts_on')->get()->map(static fn (object $row): array => TakingPeriod::of($row))->all());
    }

    /** @return array{present: int, absent: int, rate: int|null} */
    private function rate(Student $student): array
    {
        $this->app->forgetScopedInstances();
        $records = app(AttendanceStats::class)->forSubject(Subject::query()->findOrFail($this->subject->id))->where('student_id', $student->id);
        $sum = AttendanceStats::summarize($records);

        return ['present' => $sum['present'], 'absent' => $sum['absent'], 'rate' => $sum['rate']];
    }

    private function takes(Student $student, string $day): bool
    {
        return app(LessonRoster::class)->takes($student, $this->subject, CarbonImmutable::parse($day), 1);
    }

    /** @return list<int> 担当授業の出席一覧に出る生徒 */
    private function tableStudents(string $day): array
    {
        return $this->actingAs($this->teacher, 'teacher')->get(route('teacher.subjects.attendance', [$this->subject, 'date' => $day]))->assertOk()
            ->viewData('students')->map(static fn (Student $student): int => $student->id)->values()->all();
    }

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse($time, config()->string('app.timezone')));
    }
}
