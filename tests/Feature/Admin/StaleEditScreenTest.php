<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Actions\Roster\OpenedSubjects;
use App\Models\Classroom;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use Database\Factories\ClassroomFactory;
use Database\Factories\SchoolClassFactory;
use Database\Factories\TeacherFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 生徒・クラス・授業の編集画面を開いている間に、ほかの画面で変わった受講・教室を、保存で元に戻さない（その画面で変えた分だけを反映する）
 *   1T1 の生徒2人が「国語」（水曜1限）を受けている。画面を開いたあとで、ほかの画面から「音楽」（水曜2限）を足した
 */
class StaleEditScreenTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private SchoolClass $class;

    private Teacher $teacher;

    private Subject $japanese;

    private Subject $music;

    private Subject $art;

    /** @var list<Student> */
    private array $students;

    /** @var list<Classroom> */
    private array $rooms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool();
        $this->actingAsAdmin();
        $this->teacher = TeacherFactory::new()->create();
        $this->rooms = [ClassroomFactory::new()->create(), ClassroomFactory::new()->create(), ClassroomFactory::new()->create()];
        $this->class = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id, 'name' => '1T1']);
        [$this->japanese, $this->music, $this->art] = [$this->wednesdaySubject($this->teacher), $this->wednesdaySubject($this->teacher, 2, 2), $this->wednesdaySubject($this->teacher, 3, 3)];
        foreach (['国語' => $this->japanese, '音楽' => $this->music, '美術' => $this->art] as $name => $subject) {
            $subject->update(['name' => $name]);
        }
        $this->students = [$this->studentOf(null, $this->class->id), $this->studentOf(null, $this->class->id)];
        $this->saveClass('{}', [$this->japanese->id])->assertSessionHas('status', '保存しました。受講する授業に「国語」（2人）を追加しました。');
        foreach ([$this->japanese, $this->music, $this->art] as $subject) {
            $subject->schedules()->sole()->rooms()->create(['classroom_id' => $this->rooms[1]->id]); // 教室だけの行（どの生徒も選べる）
        }
    }

    // クラスの画面：ほかの画面で足した授業は残り、この画面で外した授業だけが外れる
    public function test_class_screen_keeps_subjects_added_elsewhere(): void
    {
        $opened = $this->opened($this->get(route('admin.classes.edit', $this->class)));
        $this->saveSubject($this->music, [$this->class->id], $this->students, []);
        $this->assertSame(2, $this->music->students()->count());

        $this->saveClass($opened, [$this->japanese->id])->assertSessionHasNoErrors()
            ->assertSessionHas('status', '保存しました。画面を開いたあとで、ほかの画面から変わっていた授業（「音楽」）は、そのままにしました。');
        $this->assertSame([2, 2], [$this->japanese->students()->count(), $this->music->students()->count()]);

        // 同じ古い画面で「国語」を外して「美術」を足した
        $this->saveClass($opened, [$this->art->id])->assertSessionHasNoErrors()
            ->assertSessionHas('status', '保存しました。受講する授業に「美術」（2人）を追加しました。受講する授業から「国語」（2人）を外しました。画面を開いたあとで、ほかの画面から変わっていた授業（「音楽」）は、そのままにしました。');
        $this->assertSame([0, 2, 2], [$this->japanese->students()->count(), $this->music->students()->count(), $this->art->students()->count()]);
        $this->assertEqualsCanonicalizing([$this->music->id, $this->art->id], $this->class->subjects()->pluck('subjects.id')->all());

        // 開き直した画面で、チェックを全部外せば、全部外れる
        $this->saveClass($this->opened($this->get(route('admin.classes.edit', $this->class))), [])->assertSessionHas('status', '保存しました。受講する授業から「美術」（2人）・「音楽」（2人）を外しました。');
        $this->assertSame(0, $this->class->subjects()->count());
    }

    // ほかの画面で外した授業は、古い画面でチェックが付いたままでも、戻さない
    public function test_class_screen_does_not_bring_back_a_subject_removed_elsewhere(): void
    {
        $opened = $this->opened($this->get(route('admin.classes.edit', $this->class)));
        $this->saveClass($opened, []);
        $this->saveClass($opened, [$this->japanese->id])->assertSessionHas('status', fn (string $status): bool => str_contains($status, '「国語」）は、そのままにしました'));
        $this->assertSame([0, 0], [$this->class->subjects()->count(), $this->japanese->students()->count()]);
    }

    // クラスの画面で変えていない教室は、授業の画面で変えた教室のまま
    public function test_class_screen_keeps_rooms_changed_elsewhere(): void
    {
        $this->saveClass('{}', [$this->japanese->id], [$this->japanese->id => [self::WEDNESDAY => $this->rooms[0]->id]]);
        $opened = $this->opened($this->get(route('admin.classes.edit', $this->class)));
        $this->classRow()->update(['classroom_id' => $this->rooms[2]->id]);

        $this->saveClass($opened, [$this->japanese->id], [$this->japanese->id => [self::WEDNESDAY => $this->rooms[0]->id]]);
        $this->assertSame($this->rooms[2]->id, $this->classRow()->sole()->classroom_id);
        $this->saveClass($opened, [$this->japanese->id], [$this->japanese->id => [self::WEDNESDAY => $this->rooms[1]->id]]);
        $this->assertSame($this->rooms[1]->id, $this->classRow()->sole()->classroom_id);
    }

    // 生徒の画面：授業も教室も、この画面で変えた分だけ
    public function test_student_screen_keeps_subjects_and_rooms_changed_elsewhere(): void
    {
        [$student, $classmate] = $this->students;
        $this->saveStudent($student, $this->opened($this->get(route('admin.students.edit', [$student, 'year' => 2026]))), [$this->japanese->id], [$this->japanese->id => [self::WEDNESDAY => $this->rooms[1]->id]]);
        $this->assertSame([[$this->japanese->id, $this->rooms[1]->id]], $this->studentRooms($student));

        $opened = $this->opened($this->get(route('admin.students.edit', [$student, 'year' => 2026])));
        $this->japanese->schedules()->sole()->rooms()->create(['classroom_id' => $this->rooms[2]->id]);
        DB::table('subject_student_rooms')->where('student_id', $student->id)->update(['classroom_id' => $this->rooms[2]->id]);
        $this->saveSubject($this->music, [$this->class->id], $this->students, [], [$student->id => [self::WEDNESDAY => $this->rooms[1]->id]]);

        $this->saveStudent($student, $opened, [$this->japanese->id], [$this->japanese->id => [self::WEDNESDAY => $this->rooms[1]->id]])
            ->assertSessionHas('status', '保存しました。画面を開いたあとで、ほかの画面から変わっていた授業（「音楽」）は、そのままにしました。');
        $this->assertEqualsCanonicalizing([$this->japanese->id, $this->music->id], $student->subjects()->pluck('subjects.id')->all());
        $this->assertSame([[$this->japanese->id, $this->rooms[2]->id], [$this->music->id, $this->rooms[1]->id]], $this->studentRooms($student));

        // 「国語」を外す：教室も消える。ほかの生徒は変わらない
        $this->saveStudent($student, $opened, [], [])->assertSessionHas('status', fn (string $status): bool => str_starts_with($status, '保存しました。受講する授業から「国語」を外しました。'));
        $this->assertSame([[$this->music->id, $this->rooms[1]->id]], $this->studentRooms($student));
        $this->assertSame(2, $classmate->subjects()->count());
    }

    // 授業の画面：クラスの画面で変えた教室・担当教師の行と、生徒の画面で選んだ教室は、この画面で変えていなければ残る
    public function test_subject_screen_keeps_class_rooms_and_teachers_changed_elsewhere(): void
    {
        [$student] = $this->students;
        $this->classRow()->update(['classroom_id' => $this->rooms[0]->id]);
        $opened = $this->opened($this->get(route('admin.subjects.edit', $this->japanese)), 'schedules_before');
        $rows = static fn (int $room, ?int $teacher): array => ['classroom_id' => $room, 'teacher_id' => $teacher];

        // クラスの画面で教室を変えた・生徒の画面で教室を選んだ
        $this->classRow()->update(['classroom_id' => $this->rooms[2]->id]);
        DB::table('subject_student_rooms')->insert(['subject_id' => $this->japanese->id, 'student_id' => $student->id, 'day_of_week' => self::WEDNESDAY, 'classroom_id' => $this->rooms[1]->id]);

        // 授業の画面では、クラスの行の担当教師だけを選んだ（教室は開いたときのまま）
        $this->saveSubject($this->japanese, [$this->class->id], $this->students, $this->students, before: $opened, classRow: $rows($this->rooms[0]->id, $this->teacher->id))->assertSessionHasNoErrors();
        $row = $this->classRow()->sole();
        $this->assertSame([$this->rooms[2]->id, $this->teacher->id], [$row->classroom_id, $row->teacher_id]);
        $this->assertSame([[$this->japanese->id, $this->rooms[1]->id]], $this->studentRooms($student));

        // この画面で教室を変えたら、この画面のとおりになる
        $this->saveSubject($this->japanese, [$this->class->id], $this->students, $this->students, before: $opened, classRow: $rows($this->rooms[1]->id, null))->assertSessionHasNoErrors();
        $row = $this->classRow()->sole();
        $this->assertSame([$this->rooms[1]->id, $this->teacher->id], [$row->classroom_id, $row->teacher_id]); // 担当教師は、この画面で変えていない
    }

    // 授業の画面：クラスの画面で足したクラスの設定を、外さない
    public function test_subject_screen_keeps_a_class_added_elsewhere(): void
    {
        $opened = $this->opened($this->get(route('admin.subjects.edit', $this->music)), 'schedules_before');
        $empty = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id]); // 生徒がまだいないクラス
        $this->put(route('admin.classes.update', $empty), ['name' => $empty->name, 'grade' => 1, 'subject_ids' => [$this->music->id], 'subjects_before' => '{}', 'subject_rooms_listed' => '1', 'subject_rooms' => [$this->music->id => [self::WEDNESDAY => $this->rooms[1]->id]]])->assertSessionHasNoErrors();

        $this->saveSubject($this->music, [], [], [], before: $opened)->assertSessionHasNoErrors();
        $this->assertSame([$empty->id], $this->music->schoolClasses()->pluck('school_classes.id')->all());
        $this->assertSame($this->rooms[1]->id, $this->music->schedules()->sole()->rooms()->where('school_class_id', $empty->id)->sole()->classroom_id);
    }

    // 更新する前に開いた古い画面（開いたときの値を送ってこない）は、保存しない
    public function test_old_screens_without_the_opened_values_are_refused(): void
    {
        $message = '画面が古いため、保存しませんでした。ページを再読み込みしてから、もう一度変更してください。';
        $this->put(route('admin.classes.update', $this->class), ['name' => '1T9', 'grade' => 1])->assertSessionHasErrors(['subjects_before' => $message]);
        $this->put(route('admin.students.update', [$this->students[0], 'year' => 2026]), ['name' => 'x'])->assertSessionHasErrors(['subjects_before' => $message]);
        $this->put(route('admin.subjects.update', $this->japanese), ['name' => 'x', 'grade' => 1, 'students_listed' => '1', 'students_before' => '[]', 'form_end' => '1'])->assertSessionHasErrors(['schedules_before' => $message]);
        $this->assertSame(['1T1', '国語', 2], [$this->class->refresh()->name, $this->japanese->refresh()->name, $this->japanese->students()->count()]);
    }

    public function test_opened_values_survive_broken_json_and_long_lists_are_shortened(): void
    {
        foreach (['null', '5', '{"ids":"x","rooms":[["a"]]}', '{"ids":[1,"x"],"rooms":{"1":{"3":""}}}'] as $json) {
            $this->assertContains(OpenedSubjects::fromJson($json)->ids, [[], [1]]);
        }
        $many = array_map(fn (int $i): int => $this->wednesdaySubject()->id, range(1, 7));
        $this->saveClass('{}', [$this->japanese->id, ...$many])->assertSessionHas('status', fn (string $status): bool => str_contains($status, ' ほか2件を追加しました。'));
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<\App\Models\SubjectScheduleRoom, \App\Models\SubjectSchedule> */
    private function classRow(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->japanese->schedules()->sole()->rooms()->where('school_class_id', $this->class->id);
    }

    /** @return list<array{0: int, 1: int}> [授業ID, 教室ID]（授業の順） */
    private function studentRooms(Student $student): array
    {
        return array_values(DB::table('subject_student_rooms')->where('student_id', $student->id)->orderBy('subject_id')->get()
            ->map(static fn (object $row): array => [(int) $row->subject_id, (int) $row->classroom_id])->all());
    }

    // 画面に入っていた、開いたときの値
    private function opened(TestResponse $page, string $name = 'subjects_before'): string
    {
        $page->assertOk();
        $this->assertSame(1, preg_match('/name="'.$name.'"[^>]*value="([^"]*)"/', (string) $page->getContent(), $m));

        return html_entity_decode($m[1]);
    }

    /**
     * @param  list<int>  $subjectIds
     * @param  array<int, array<int, int>>  $rooms
     */
    private function saveClass(string $opened, array $subjectIds, array $rooms = []): TestResponse
    {
        return $this->put(route('admin.classes.update', $this->class), [
            'name' => '1T1', 'grade' => 1, 'subject_ids' => $subjectIds, 'subjects_before' => $opened, 'subject_rooms_listed' => '1', 'subject_rooms' => $rooms,
        ]);
    }

    /**
     * @param  list<int>  $subjectIds
     * @param  array<int, array<int, int>>  $rooms
     */
    private function saveStudent(Student $student, string $opened, array $subjectIds, array $rooms): TestResponse
    {
        return $this->put(route('admin.students.update', [$student, 'year' => 2026]), [
            'name' => $student->name, 'furigana' => 'セイト', 'student_number' => $student->student_number, 'is_active' => '1',
            'department_id' => $student->enrollments()->sole()->department_id, 'grade' => 1, 'school_class_id' => $this->class->id,
            'subject_ids' => $subjectIds, 'subjects_before' => $opened, 'subject_rooms_listed' => '1', 'subject_rooms' => $rooms,
        ])->assertSessionHasNoErrors();
    }

    /**
     * @param  list<int>  $classIds
     * @param  list<Student>  $checked
     * @param  list<Student>  $opened  画面を開いたときの受講生
     * @param  array<int, array<int, int>>  $rooms
     * @param  array<string, int|null>  $classRow
     */
    private function saveSubject(Subject $subject, array $classIds, array $checked, array $opened, array $rooms = [], string $before = '{}', array $classRow = []): TestResponse
    {
        $ids = static fn (array $students): array => array_map(static fn (Student $student): int => $student->id, $students);
        $period = $subject->schedules()->sole()->period_start;
        $rows = array_map(static fn (int $id): array => ['school_class_id' => $id] + $classRow, $classIds);

        return $this->put(route('admin.subjects.update', $subject), [
            'name' => $subject->name, 'grade' => 1, 'days' => [self::WEDNESDAY], 'teacher_ids' => [$this->teacher->id], 'class_ids' => $classIds,
            'schedules' => [self::WEDNESDAY => ['period_start' => $period, 'period_end' => $period, 'rooms' => [...$rows, ['classroom_id' => $this->rooms[1]->id]]]],
            'students_listed' => '1', 'student_ids' => $ids($checked), 'student_starts' => [], 'student_rooms' => $rooms,
            'students_before' => json_encode($ids($opened)), 'schedules_before' => $before, 'form_end' => '1',
        ]);
    }
}
