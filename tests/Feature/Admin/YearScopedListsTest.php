<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Student;
use App\Models\StudentCard;
use Carbon\CarbonImmutable;
use Database\Factories\AcademicYearFactory;
use Database\Factories\DepartmentFactory;
use Database\Factories\EnrollmentFactory;
use Database\Factories\MatchLogFactory;
use Database\Factories\StudentFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 年度を指定しない一覧は、今年度だけを出す（入校証・顔写真・そっくり一覧・学科の生徒数）
 *   入校証・顔写真・そっくり一覧には年度の切り替えがあり、?year= で前の年度（卒業生）の分も見られる
 *
 * 生徒：今年度（2026年度）に在籍している生徒と、前の年度（2025年度）だけに在籍していた卒業生
 */
class YearScopedListsTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private Student $current;

    private Student $graduate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool();
        $this->actingAsAdmin();

        $lastYear = AcademicYearFactory::new()->create(['year' => 2025]);
        $department = DepartmentFactory::new()->create(['name' => '情報学科', 'years' => 2]);
        $this->current = StudentFactory::new()->create(['name' => '今年 太郎']);
        EnrollmentFactory::new()->create(['student_id' => $this->current->id, 'academic_year_id' => $this->year->id, 'department_id' => $department->id]);
        $this->graduate = StudentFactory::new()->create(['name' => '卒業 花子']);
        EnrollmentFactory::new()->create(['student_id' => $this->graduate->id, 'academic_year_id' => $lastYear->id, 'department_id' => $department->id]);
    }

    public function test_cards_list_shows_this_year_and_ownerless_cards(): void
    {
        StudentCard::query()->create(['student_id' => $this->current->id, 'idm' => '0000000000000001', 'is_active' => true]);
        StudentCard::query()->create(['student_id' => $this->graduate->id, 'idm' => '0000000000000002', 'is_active' => false]);
        StudentCard::query()->create(['student_id' => null, 'idm' => '0000000000000003', 'is_active' => true]);

        $this->get(route('admin.cards.index'))->assertOk()
            ->assertSee('2026年度')
            ->assertSee('0000000000000001')->assertDontSee('0000000000000002')->assertSee('0000000000000003');

        $this->get(route('admin.cards.index', ['year' => 2025]))->assertOk()
            ->assertDontSee('0000000000000001')->assertSee('0000000000000002')->assertSee('0000000000000003');
    }

    public function test_faces_list_shows_students_of_selected_year(): void
    {
        $this->get(route('admin.faces.index'))->assertOk()->assertSee('今年 太郎')->assertDontSee('卒業 花子');
        $this->get(route('admin.faces.index', ['year' => 2025]))->assertOk()->assertDontSee('今年 太郎')->assertSee('卒業 花子');
    }

    public function test_lookalikes_list_shows_matches_in_selected_year(): void
    {
        $other = StudentFactory::new()->create();
        MatchLogFactory::new()->lookalike()->at(CarbonImmutable::parse('2026-10-01 09:00'))
            ->create(['student_id' => $this->current->id, 'second_student_id' => $other->id]);
        MatchLogFactory::new()->lookalike()->at(CarbonImmutable::parse('2026-01-15 09:00'))
            ->create(['student_id' => $this->graduate->id, 'second_student_id' => $other->id]);

        $page = $this->get(route('admin.faces.lookalikes'))->assertOk();
        $this->assertSame([$this->current->id], $page->viewData('logs')->pluck('student_id')->all());
        $this->assertSame(1, $page->viewData('counts')['high']['logs']); // 選択肢の件数も、その年度の分だけ

        $page = $this->get(route('admin.faces.lookalikes', ['year' => 2025]))->assertOk();
        $this->assertSame([$this->graduate->id], $page->viewData('logs')->pluck('student_id')->all());
    }

    public function test_department_counts_this_year_and_keeps_delete_guard(): void
    {
        $page = $this->get(route('admin.departments.index'))->assertOk()->assertSee('生徒数（2026年度）');
        $department = $page->viewData('departments')->firstWhere('name', '情報学科');
        $this->assertSame(1, $department->students_count);   // 卒業生は数えない
        $this->assertSame(2, $department->enrollments_count); // 卒業生も含めて在籍がある → 削除ボタンは出さない

        $this->get(route('admin.departments.show', $department))->assertOk()->assertSee('生徒数（2026年度）');

        // 今年度の在籍がなくても、卒業生がいる学科は削除できない
        $onlyGraduates = DepartmentFactory::new()->create(['name' => '旧学科']);
        EnrollmentFactory::new()->create(['academic_year_id' => AcademicYearFactory::new()->create(['year' => 2024])->id, 'department_id' => $onlyGraduates->id]);
        $this->delete(route('admin.departments.destroy', $onlyGraduates))->assertSessionHas('error');
        $this->assertModelExists($onlyGraduates);
    }
}
