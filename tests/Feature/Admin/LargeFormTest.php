<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Middleware\UnpackLargeTables;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Student;
use App\Models\Subject;
use Database\Factories\ClassroomFactory;
use Database\Factories\DepartmentFactory;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 項目の多いフォーム（授業の編集・生徒の一斉追加・年度更新）が、PHP の max_input_vars を超えても、欠けたまま保存されない
 *   ・最後の印（form_end）がなければ、何も保存しない（RequiresFormEnd）
 *   ・大きな表は、1つの JSON（large_tables）で送ると、ふつうに送ったときと同じように保存する（UnpackLargeTables）
 */
class LargeFormTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool();
        $this->actingAsAdmin();
    }

    // うしろの生徒が切れた送信：受講生は減らない。切れた表を「前回の入力」として画面に出すこともしない
    public function test_subject_is_not_saved_when_the_form_was_cut_short(): void
    {
        $subject = $this->wednesdaySubject();
        $students = [$this->studentOf($subject), $this->studentOf($subject), $this->studentOf($subject)];
        $edit = route('admin.subjects.edit', $subject);

        $this->from($edit)->put(route('admin.subjects.update', $subject), [
            'name' => '変えた名前', 'grade' => 1, 'students_listed' => '1', 'students_before' => '[]', 'schedules_before' => '{}', 'student_ids' => [$students[0]->id],
        ])->assertRedirect($edit)
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, '途中で切れていたため、保存していません'))
            ->assertSessionMissing('_old_input');

        $this->assertSame(3, $subject->students()->count());
        $this->assertNotSame('変えた名前', $subject->refresh()->name);
    }

    public function test_bulk_store_and_year_store_are_refused_when_cut_short(): void
    {
        $department = DepartmentFactory::new()->create(['years' => 2]);
        $this->post(route('admin.students.bulk.store'), [
            'year' => 2026, 'department_id' => $department->id, 'grade' => 1,
            'students' => [['name' => '生徒', 'furigana' => 'セイト', 'student_number' => 'B0001']], // うしろの is_active が切れている
        ])->assertSessionHas('error');
        $this->assertSame(0, Student::query()->count());

        $this->post(route('admin.years.store'), [
            'year' => 2027, 'start_date' => '2027-04-01', 'end_date' => '2028-03-31',
            'subjects' => [['added' => '1', 'copy' => '1', 'name' => '国語', 'grade' => 1]],
        ])->assertSessionHas('error');
        $this->assertSame(1, AcademicYear::query()->count());
    }

    // 受講生420人・週2日（教室つき）を、1つの JSON で送る
    public function test_subject_with_many_students_is_saved_from_one_json_field(): void
    {
        $room = ClassroomFactory::new()->create();
        $subject = $this->wednesdaySubject();
        $students = Student::query()->whereKey(collect(range(1, 420))->map(fn (): int => $this->studentOf()->id))->pluck('id')->all();

        $this->put(route('admin.subjects.update', $subject), [
            'name' => $subject->name, 'grade' => 1, 'days' => ['1', '3'], 'students_listed' => '1', 'students_before' => '[]', 'schedules_before' => '{}',
            'large_tables' => $this->tablesJson([
                'schedules' => array_fill_keys([1, 3], ['period_start' => '1', 'period_end' => '2', 'rooms' => [['school_class_id' => '', 'classroom_id' => (string) $room->id, 'teacher_id' => '']]]),
                'student_ids' => array_map(strval(...), $students),
                'student_rooms' => array_fill_keys($students, ['1' => (string) $room->id, '3' => '']), // '' は「指定なし」
            ]),
            'form_end' => '1',
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');

        $this->assertSame(420, $subject->students()->count());
        $this->assertSame(420, DB::table('subject_student_rooms')->where('subject_id', $subject->id)->where('day_of_week', 1)->count());
        $this->assertSame(0, DB::table('subject_student_rooms')->where('subject_id', $subject->id)->where('day_of_week', 3)->count());
        $this->assertSame([1, 3], $subject->schedules()->orderBy('day_of_week')->pluck('day_of_week')->all());
    }

    // 一斉追加の上限の200人（空白を除く・空の文字を null にするのは、ふつうに送ったときと同じ）
    public function test_bulk_store_accepts_the_maximum_number_of_rows(): void
    {
        $department = DepartmentFactory::new()->create(['years' => 2]);
        $subject = $this->wednesdaySubject();
        $rows = array_map(static fn (int $i): array => [
            'name' => " 生徒{$i} ", 'furigana' => 'セイト', 'student_number' => sprintf('B%04d', $i), 'attend_number' => '', 'school_class_id' => '',
        ], range(1, 200));

        $this->post(route('admin.students.bulk.store'), [
            'year' => 2026, 'department_id' => $department->id, 'grade' => 1, 'is_active' => '1',
            'large_tables' => $this->tablesJson(['students' => $rows, 'subject_ids' => [(string) $subject->id]]),
            'form_end' => '1',
        ])->assertSessionHasNoErrors()->assertRedirect(route('admin.students.index', ['year' => 2026]));

        $this->assertSame(200, Student::query()->where('is_active', true)->count());
        $this->assertSame(200, $subject->students()->count());
        $this->assertSame('生徒1', Student::query()->where('student_number', 'B0001')->value('name'));
        $this->assertSame(200, Enrollment::query()->whereNull('attend_number')->count());
    }

    public function test_year_with_many_subjects_is_saved_from_one_json_field(): void
    {
        $row = static fn (string $name): array => ['added' => '1', 'copy' => '1', 'name' => $name, 'grade' => '1'];
        $this->post(route('admin.years.store'), [
            'year' => '2027', 'start_date' => '2027-04-01', 'end_date' => '2028-03-31',
            'large_tables' => $this->tablesJson([
                'classes' => array_map(static fn (int $i): array => $row("C{$i}"), range(1, 31)),
                'subjects' => array_map(static fn (int $i): array => $row("授業{$i}"), range(1, 250)),
            ]),
            'form_end' => '1',
        ])->assertSessionHasNoErrors()->assertRedirect(route('admin.years.index', ['year' => 2027]));

        $year = AcademicYear::query()->where('year', 2027)->sole();
        $this->assertSame([31, 250], [$year->schoolClasses()->count(), $year->subjects()->count()]);
    }

    // 入力エラーで戻るときの「前回の入力」は、もとの表の形（JSON のままではない）
    public function test_old_input_after_a_validation_error_has_the_unpacked_tables(): void
    {
        $this->post(route('admin.students.bulk.store'), [
            'year' => 2026,
            'large_tables' => $this->tablesJson(['students' => [['name' => '生徒', 'student_number' => 'B0001']]]),
            'form_end' => '1',
        ])->assertSessionHasErrors(['department_id', 'students.0.furigana'])
            ->assertSessionHas('_old_input.students.0.student_number', 'B0001')
            ->assertSessionMissing('_old_input.large_tables');
    }

    // 読めない JSON は、途中で切れたのと同じ（受講生が0人の表として保存しない）。JSON から、表でない値は変えられない
    public function test_broken_json_is_refused_and_only_tables_are_unpacked(): void
    {
        $subject = $this->wednesdaySubject();
        $student = $this->studentOf($subject);
        $form = ['name' => $subject->name, 'grade' => 1, 'students_listed' => '1', 'students_before' => "[{$student->id}]", 'schedules_before' => '{}', 'form_end' => '1'];

        foreach (['{"student_ids":{"0":"1"', 'null', ['x']] as $broken) {
            $this->put(route('admin.subjects.update', $subject), ['large_tables' => $broken] + $form)->assertSessionHas('error');
            $this->assertSame(1, $subject->students()->count());
        }

        $this->put(route('admin.subjects.update', $subject), ['large_tables' => '{"name":"JSON の名前","form_end":"0"}'] + $form)->assertSessionHasNoErrors();
        $this->assertSame($subject->name, Subject::query()->whereKey($subject->id)->value('name'));
    }

    // JSON を戻すのは、ログインした管理者の、3つの画面の保存だけ（ほかの URL・ログインしていない人の送信では、読まずに捨てる）
    public function test_json_is_unpacked_only_on_the_three_screens_after_login(): void
    {
        $routes = collect(app('router')->getRoutes()->getRoutes())
            ->filter(static fn (Route $route): bool => in_array(UnpackLargeTables::class, app('router')->gatherRouteMiddleware($route), true));
        $this->assertEqualsCanonicalizing(['admin.students.bulk.store', 'admin.subjects.store', 'admin.subjects.update', 'admin.years.store'], $routes->map(static fn (Route $route): ?string => $route->getName())->values()->all());
        foreach ($routes as $route) {
            $middleware = app('router')->gatherRouteMiddleware($route);
            $this->assertLessThan(array_search(UnpackLargeTables::class, $middleware, true), array_search(Authenticate::class.':admin', $middleware, true));
        }

        $this->app->make('auth')->guard('admin')->logout();
        $this->post(route('admin.years.store'), ['large_tables' => $this->tablesJson(['subjects' => [['name' => 'x']]])])->assertRedirect(route('admin.login'));
        $this->assertNull(request()->input('subjects'));
    }

    // 画面：印はフォームのいちばん最後にあり、まとめる表の名前が合っている
    public function test_screens_send_the_end_mark_last(): void
    {
        DepartmentFactory::new()->create(['years' => 2]);
        $subject = $this->wednesdaySubject();
        $screens = [
            [route('admin.subjects.edit', $subject), 'schedules student_ids student_starts student_rooms'],
            [route('admin.students.bulk.create', ['year' => 2026]), 'students subject_ids'],
            [route('admin.years.create'), 'adjustments teachers classes subjects'],
        ];
        foreach ($screens as [$url, $tables]) {
            $html = (string) $this->get($url)->assertOk()->getContent();
            $end = '<input type="hidden" name="form_end" value="1" data-large-tables="'.$tables.'">';
            $this->assertSame(1, substr_count($html, $end), $url);
            $this->assertMatchesRegularExpression('/^\s*<\/form>/', explode($end, $html)[1], $url);
        }
    }

    /** @param  array<string, mixed>  $tables */
    private function tablesJson(array $tables): string
    {
        return json_encode($tables, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT); // 画面の JS と同じく、番号の表もオブジェクトにする
    }
}
