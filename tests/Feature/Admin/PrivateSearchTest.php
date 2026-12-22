<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 個人情報で検索する一覧（生徒・入校証・顔写真・そっくり・照合ログ）は、検索の文字を URL に出さない（Admin\SearchController）
 */
class PrivateSearchTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool();
        $this->actingAsAdmin();
        $this->student = $this->studentOf();
        $this->student->update(['name' => '検索 太郎']);
        $this->studentOf()->update(['name' => '別人 花子']);
    }

    public function test_search_word_is_not_in_the_url_but_filters_are(): void
    {
        $location = (string) $this->post(route('admin.searches.store', 'students'), ['q' => ' 太郎 ', 'year' => '2026', 'grade' => '', 'sort' => 'name'])
            ->assertStatus(303)->headers->get('Location');

        $this->assertMatchesRegularExpression('#/admin/students\?year=2026&sort=name&search=[A-Za-z0-9]{16}$#', $location);
        $page = $this->get($location)->assertOk()->assertSee('検索 太郎')->assertDontSee('別人 花子');
        $this->assertSame('太郎', $page->viewData('q'));
        // 並び替えのリンクは、キーを引き継ぐ（検索の文字は入らない）
        $page->assertSee('search='.substr($location, -16), false)->assertDontSee('q='.rawurlencode('太郎'), false);
    }

    // 同じ検索なら同じキー。ほかの一覧・ほかのログインでは使えない
    public function test_key_works_only_for_the_same_list_and_session(): void
    {
        $key = fn (string $list): string => substr((string) $this->post(route('admin.searches.store', $list), ['q' => '太郎'])->headers->get('Location'), -16);
        $students = $key('students');
        $this->assertSame($students, $key('students'));

        $this->get(route('admin.cards.index', ['search' => $students]))->assertOk()->assertViewHas('q', '');
        $this->flushSession();
        $this->actingAsAdminAgain();
        $this->get(route('admin.students.index', ['search' => $students]))->assertOk()
            ->assertViewHas('q', '')
            ->assertSee('検索の条件が残っていないため');
    }

    #[DataProvider('lists')]
    public function test_forms_are_sent_by_post(string $route, string $list): void
    {
        $this->get(route($route))->assertOk()
            ->assertSee('method="POST" action="'.route('admin.searches.store', $list).'"', false);
        // 検索していなければ、キーは付かない
        $this->post(route('admin.searches.store', $list), ['q' => ''])->assertRedirect(route($route));
    }

    /** @return array<string, array{string, string}> */
    public static function lists(): array
    {
        return [
            '生徒' => ['admin.students.index', 'students'],
            '入校証' => ['admin.cards.index', 'cards'],
            '顔写真' => ['admin.faces.index', 'faces'],
            'そっくり' => ['admin.faces.lookalikes', 'lookalikes'],
            '照合ログ' => ['admin.matches.index', 'matches'],
        ];
    }

    // 前の版の URL（?q=）は、検索の文字を取り除いた URL で開き直す
    public function test_old_urls_are_reopened_without_the_search_word(): void
    {
        $this->get(route('admin.students.index', ['q' => '太郎', 'year' => '2026']))
            ->assertRedirect(route('admin.students.index', ['year' => '2026']))
            ->assertSessionHas('status');
    }

    private function actingAsAdminAgain(): void
    {
        $this->actingAs(\App\Models\Admin::query()->sole(), 'admin');
    }
}
