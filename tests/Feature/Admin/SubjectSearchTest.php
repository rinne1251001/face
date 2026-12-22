<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use Database\Factories\SchoolClassFactory;
use Database\Factories\TeacherFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

// 管理者の授業一覧の検索・絞り込み（App\Queries\SubjectSearch）
class SubjectSearchTest extends TestCase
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

    public function test_filters_by_keyword_grade_and_class(): void
    {
        $teacher = TeacherFactory::new()->create(['name' => '鈴木 一郎']);
        $math = $this->wednesdaySubject($teacher);
        $math->update(['name' => '数学', 'grade' => 1]);
        $english = $this->wednesdaySubject();
        $english->update(['name' => '英語', 'grade' => 2]);
        $class = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id, 'name' => '2T1']);
        $english->schoolClasses()->attach($class->id);

        // 担当教師の名前でも見つかる・全角の空白で区切った2語の両方に当てはまる授業だけ
        $this->get(route('admin.subjects.index', ['year' => 2026, 'q' => '鈴木　数学']))
            ->assertOk()->assertSee('数学')->assertDontSee('英語')->assertViewHas('filtering', true);

        $this->get(route('admin.subjects.index', ['year' => 2026, 'grade' => 2]))
            ->assertOk()->assertSee('英語')->assertDontSee('数学');

        // クラスを選んでいない授業だけ
        $this->get(route('admin.subjects.index', ['year' => 2026, 'class_id' => 'none']))
            ->assertOk()->assertSee('数学')->assertDontSee('英語');

        // おかしな値は「すべて」にそろえる
        $this->get(route('admin.subjects.index', ['year' => 2026, 'grade' => 99, 'period' => 'x', 'students' => 'zzz']))
            ->assertOk()->assertSee('数学')->assertSee('英語')->assertViewHas('filtering', false);
    }
}
