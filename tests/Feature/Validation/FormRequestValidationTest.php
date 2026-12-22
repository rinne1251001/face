<?php

declare(strict_types=1);

namespace Tests\Feature\Validation;

use App\Models\Camera;
use App\Models\Classroom;
use App\Models\StudentLeave;
use Database\Factories\AcademicYearFactory;
use Database\Factories\DepartmentFactory;
use Database\Factories\EnrollmentFactory;
use Database\Factories\SchoolClassFactory;
use Database\Factories\StudentFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 入力のチェックを、コントローラーの $request->validate() から FormRequest（app/Http/Requests）に移したあとも、
 * 同じ項目が同じ順・同じ文で断られるか
 *   ・空で送ると、必須の項目がエラーになる（どの画面も FormRequest を通っている）
 *   ・読み取り専用の年度は、入力のチェックより先に 403（以前のコントローラーと同じ順）
 *   ・休学・退学の入力エラーは、エラーの袋 leave に入れて生徒の編集画面に戻す
 *   ・教師の出欠の表は、未来の日付を断る（「今日」は時計から1回だけ取る）
 */
class FormRequestValidationTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool();
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: list<string>}> */
    public static function emptyAdminForms(): array
    {
        return [
            'カメラ' => ['admin.cameras.store', [], ['classroom_id', 'login_id', 'password']],
            '教室' => ['admin.rooms.store', [], ['name', 'floor']],
            '学科' => ['admin.departments.store', [], ['name', 'years']],
            '入校証' => ['admin.cards.store', [], ['idm']],
            '教師' => ['admin.teachers.store', [], ['name', 'login_id', 'password']],
            'クラス' => ['admin.classes.store', ['year' => 2026], ['name', 'grade']],
            '生徒' => ['admin.students.store', ['year' => 2026], ['name', 'furigana', 'student_number', 'department_id', 'grade']],
            '生徒の一括登録' => ['admin.students.bulk.store', ['year' => 2026], ['department_id', 'grade', 'students']],
            '授業' => ['admin.subjects.store', ['year' => 2026], ['name', 'grade']],
            '年度更新' => ['admin.years.store', [], ['year', 'start_date', 'end_date']],
            '休校・振替' => ['admin.schedules.days.store', [], ['date_mode']],
            '変則授業' => ['admin.schedules.special-classes.store', [], ['subject_id', 'date', 'period_start', 'period_end']],
            '授業変更' => ['admin.schedules.lesson-changes.store', [], ['school_class_id', 'type', 'date']],
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  list<string>  $keys
     */
    #[DataProvider('emptyAdminForms')]
    public function test_empty_admin_forms_are_rejected(string $route, array $query, array $keys): void
    {
        $this->actingAsAdmin();

        $this->from('/admin/form')
            ->post(route($route, $query), ['form_end' => '1']) // 項目の多いフォームの、最後の印（RequiresFormEnd）。ほかのフォームでは使わない
            ->assertRedirect('/admin/form')
            ->assertSessionHasErrors($keys);
    }

    // 読み取り専用の年度（2024年度）は、空で送っても入力のチェックより先に 403
    public function test_read_only_year_is_rejected_before_validation(): void
    {
        $this->actingAsAdmin();
        AcademicYearFactory::new()->forYear(2024)->create();

        foreach (['admin.classes.store', 'admin.students.store', 'admin.students.bulk.store', 'admin.subjects.store'] as $route) {
            $this->post(route($route, ['year' => 2024]), [])->assertForbidden();
        }
    }

    public function test_messages_and_attributes_are_kept(): void
    {
        $this->actingAsAdmin();
        $room = Classroom::query()->create(['name' => '301', 'floor' => 3]);

        $this->post(route('admin.cameras.store'), [
            'classroom_id' => $room->id, 'login_id' => 'camera01', 'password' => 'password123', 'password_confirmation' => 'different1',
        ])->assertSessionHasErrors(['password' => 'パスワードと、確認のためのパスワードが一致しません。']);

        $this->post(route('admin.teachers.store'), ['name' => '先生', 'login_id' => 'てすと', 'password' => 'password123', 'password_confirmation' => 'password123'])
            ->assertSessionHasErrors(['login_id' => 'ログインIDは半角英数字、ハイフン(-)、アンダースコア(_)のみで入力してください（空白や全角文字は使えません）。']);

        // IDm は大文字の16進数にそろえてから確かめる（小文字・区切りがあっても通る。重なりは、そろえた値で見る）
        $this->post(route('admin.cards.store'), ['idm' => '01:23:45:67:89:ab:cd:ef', 'is_active' => '1'])->assertSessionHasNoErrors();
        $this->post(route('admin.cards.store'), ['idm' => '0123456789ABCDEF'])
            ->assertSessionHasErrors(['idm' => 'この IDm の入校証は、既に登録されています。']);

        // 授業の期間は、その年度の中だけ
        $this->post(route('admin.subjects.store', ['year' => 2026]), ['name' => '情報', 'grade' => 1, 'start_date' => '2026-03-31', 'form_end' => '1'])
            ->assertSessionHasErrors(['start_date' => '開始日は、2026年度（2026/04/01～2027/03/31）の中から選んでください。']);
    }

    // 修業年限は、在校生のいちばん上の学年より短くできない（rules() と messages() で同じ値を使う）
    public function test_department_years_cannot_be_shorter_than_current_students(): void
    {
        $this->actingAsAdmin();
        $department = DepartmentFactory::new()->create(['years' => 3]);
        EnrollmentFactory::new()->create([
            'student_id' => StudentFactory::new()->create()->id,
            'academic_year_id' => $this->year->id,
            'department_id' => $department->id,
            'grade' => 2,
        ]);

        $this->put(route('admin.departments.update', $department), ['name' => $department->name, 'years' => 1])
            ->assertSessionHasErrors(['years' => '在校生に2年生がいるため、修業年限は2年より短くできません。']);
        $this->put(route('admin.departments.update', $department), ['name' => $department->name, 'years' => 2])
            ->assertSessionHasNoErrors();
    }

    // 一括登録：空の行は除いてからチェックする。表の中で同じクラス・同じ出席番号なら after() で断る
    public function test_bulk_store_checks_rows_after_removing_blank_ones(): void
    {
        $this->actingAsAdmin();
        $department = DepartmentFactory::new()->create(['years' => 2]);
        $class = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id]);
        $row = fn (string $number, string $attend) => [
            'name' => '生徒', 'furigana' => 'セイト', 'student_number' => $number, 'school_class_id' => $class->id, 'attend_number' => $attend,
        ];

        $this->post(route('admin.students.bulk.store', ['year' => 2026]), [
            'department_id' => $department->id,
            'grade' => 1,
            'students' => [
                ['name' => '', 'student_number' => '', 'school_class_id' => $class->id], // 空の行（クラスだけ選ばれている）
                $row('A001', '1'),
                $row('A002', '1'),
            ],
            'form_end' => '1',
        ])->assertSessionHasErrors(['students.1.attend_number' => '2行目の出席番号「1」が、1行目と同じクラスで重複しています。']);
    }

    // 年度更新：表の行のうち、登録する行だけをチェックする（行の番号は画面と同じ）
    public function test_year_store_checks_only_added_rows(): void
    {
        $this->actingAsAdmin();

        $this->post(route('admin.years.store'), [
            'year' => 2027, 'start_date' => '2027-04-01', 'end_date' => '2028-03-31',
            'classes' => [
                ['added' => '1', 'copy' => '1', 'name' => '1A', 'grade' => 1],
                ['added' => '', 'copy' => '1', 'name' => '', 'grade' => 1], // 「追加」を押していない予備の行
                ['added' => '1', 'copy' => '1', 'name' => '', 'grade' => 1],
            ],
            'form_end' => '1',
        ])->assertSessionHasErrors(['classes.2.name' => '3行目のクラス名を入力してください（コピーしない行は、チェックを外してください）。'])
            ->assertSessionDoesntHaveErrors(['classes.1.name']);
    }

    // 休学・退学の入力エラーは、生徒の編集画面の「休学・退学」の欄に戻す（エラーの袋 leave・入力した値 leave_input）
    public function test_leave_errors_go_back_to_the_leave_form(): void
    {
        $this->actingAsAdmin();
        $student = $this->studentOf();

        $this->post(route('admin.students.leaves.store', $student), ['type' => 'leave', 'start_date' => '2026/12/01', 'year' => 2026])
            ->assertRedirect(route('admin.students.edit', [$student, 'year' => 2026]).'#leaves')
            ->assertSessionHasErrorsIn('leave', ['start_date'])
            ->assertSessionHas('leave_input.start_date', '2026/12/01');

        $leave = StudentLeave::query()->create(['student_id' => $student->id, 'type' => 'leave', 'start_date' => '2026-12-01']);
        $this->patch(route('admin.students.leaves.update', $leave), ['end_date' => '2026-11-30'])
            ->assertRedirect(route('admin.students.edit', [$student]).'#leaves')
            ->assertSessionHasErrorsIn('leave', ['end_date' => '休学の最終日は、初日（2026/12/01）と同じか、それより後の日にしてください。'])
            ->assertSessionMissing('leave_input');

        // 退学には最終日がない（入力のチェックより先に 404）
        $withdrawal = StudentLeave::query()->create(['student_id' => $student->id, 'type' => 'withdrawal', 'start_date' => '2026-12-10']);
        $this->patch(route('admin.students.leaves.update', $withdrawal), ['end_date' => 'x'])->assertNotFound();
    }

    // 未来の日付の出欠は変えられない（担当授業の表と担任のクラスの表で、文が違う）
    public function test_teacher_tables_reject_future_dates(): void
    {
        $teacher = $this->actingAsTeacher();
        $subject = $this->wednesdaySubject($teacher);
        $class = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id]);
        $class->teachers()->attach($teacher->id);

        $this->put(route('teacher.subjects.attendance.update', $subject), ['date' => '2026-12-17'])
            ->assertSessionHasErrors(['date' => '未来の日付の出席は、まだ登録できません。']);
        $this->put(route('teacher.classes.attendance.update', $class), ['date' => '2026-12-17'])
            ->assertSessionHasErrors(['date' => '未来の日付の出欠は、まだ変更できません。']);
        $this->post(route('teacher.subjects.attendance.review', $subject), ['date' => '2026-12-17'])
            ->assertSessionHasErrors(['date']);
        $this->post(route('teacher.subjects.attendance.review', $subject), ['date' => self::TODAY])
            ->assertSessionHasErrors(['ids']); // 画面に出ていた記録の ID を送らない、前の画面
        $this->post(route('teacher.subjects.attendance.review', $subject), ['date' => self::TODAY, 'ids' => ['1']])
            ->assertSessionHasNoErrors();
    }

    public function test_teacher_password_and_login(): void
    {
        $teacher = $this->actingAsTeacher();

        $this->put(route('teacher.settings.password.update'), [
            'current_password' => 'wrong-password', 'password' => 'newpassword1', 'password_confirmation' => 'newpassword1',
        ])->assertSessionHasErrors(['current_password' => '現在のパスワードが正しくありません。']);

        auth('teacher')->logout();
        $this->post('/teacher/login', ['login_id' => 'てすと', 'password' => 'x'])
            ->assertSessionHasErrors(['login_id' => 'ログインIDは半角英数字、ハイフン(-)、アンダースコア(_)のみで入力してください。']);
        $this->post('/admin/login', [])->assertSessionHasErrors(['login_id', 'password']);
        $this->post('/admin/login', ['login_id' => 'àdmin', 'password' => 'x'])
            ->assertSessionHasErrors(['login_id' => 'ログインIDは半角英数字、ハイフン(-)、アンダースコア(_)のみで入力してください。']);
        $this->assertNotNull($teacher->id);
    }

    // 画面の ?date= は、年・月・日の形だけを確かめる（DateQueryRequest）
    public function test_date_query_is_checked(): void
    {
        $this->actingAsAdmin();
        $class = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id]);

        $this->get(route('admin.classes.show', [$class, 'date' => '2026-12-16']))->assertOk();
        $this->from('/admin')->get(route('admin.classes.show', [$class, 'date' => '12/16']))
            ->assertRedirect('/admin')
            ->assertSessionHasErrors(['date']);
        $this->from('/admin')->get(route('admin.schedules.index', ['month' => '2026-13-01']))
            ->assertSessionHasErrors(['month']);
    }

    // JavaScript から呼ぶ画面は、JSON の 422 で返す（文は以前と同じ）
    public function test_json_endpoints_return_422(): void
    {
        $this->actingAsAdmin();
        $this->postJson(route('admin.cards.match.touch'), ['idm' => 'xyz'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['idm' => 'IDm の形式が正しくありません（16桁の16進数である必要があります）。']);
        $this->postJson(route('admin.face.match.run'), ['model_version' => 'old', 'embedding' => [0.1]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['model_version' => 'モデルのバージョンがサーバー設定と一致しません。']);

        $room = Classroom::query()->create(['name' => '302', 'floor' => 3]);
        $camera = Camera::query()->create(['classroom_id' => $room->id, 'login_id' => 'camera_test', 'password' => 'password123', 'can_login' => true]);
        $this->actingAs($camera, 'camera');
        $this->postJson(route('camera.mode'), ['action' => 'fly'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['action']);
    }
}
