<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\FaceSample;
use App\Models\MatchLog;
use App\Models\Student;
use Carbon\CarbonImmutable;
use Database\Factories\MatchLogFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsSchool;
use Tests\Support\FakeFaces;
use Tests\TestCase;

/**
 * 管理者の顔写真の画面（Admin\FaceSampleController）の絞り込み・並び替えと、写真の登録
 *   絞り込みごとに、条件のクエリ（クロージャ）が組み立てられて、画面が出るか（型をそろえた書き方で動くか）
 *
 * 2026年度。登録した生徒（写真あり・照合の記録あり）と、写真のない生徒
 */
class FaceScreensFiltersTest extends TestCase
{
    use BuildsSchool;
    use FakeFaces;
    use RefreshDatabase;

    private Student $registered;

    private Student $unregistered;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool();
        Storage::fake('local');
        $this->actingAsAdmin();

        $this->registered = $this->studentOf();
        $this->registered->update(['name' => '登録 太郎']);
        $this->registerFace($this->registered);
        $this->unregistered = $this->studentOf();
        $this->unregistered->update(['name' => '未登録 花子']);

        $other = $this->studentOf();
        MatchLogFactory::new()->lookalike()->at(CarbonImmutable::parse('2026-10-01 09:00'))
            ->create(['student_id' => $this->registered->id, 'second_student_id' => $other->id]);
        MatchLogFactory::new()->at(CarbonImmutable::parse('2026-10-02 09:00'))
            ->create(['student_id' => $this->registered->id, 'similarity' => 0.2, 'margin' => null, 'accepted' => false]);
    }

    // 今のモデルの写真が1枚もないときの「登録品質」の並び替え（比べる値がないので、学籍番号の順）
    public function test_sorting_by_quality_without_any_usable_photo(): void
    {
        FaceSample::query()->update(['model_version' => 'old-model']);

        foreach (['asc', 'desc'] as $direction) {
            $numbers = $this->get(route('admin.faces.index', ['sort' => 'quality', 'direction' => $direction]))->assertOk()
                ->viewData('students')->pluck('student_number')->all();
            $this->assertCount(3, $numbers);
            $this->assertSame(collect($numbers)->sort()->values()->all(), $numbers);
        }
    }

    public function test_photo_list_filters(): void
    {
        $names = fn (array $query): array => $this->get(route('admin.faces.index', $query))->assertOk()
            ->viewData('students')->pluck('name')->all();

        $this->assertSame(['登録 太郎'], $names(['search' => $this->searchKey('faces', '太郎')]));
        $this->assertContains('未登録 花子', $names(['quality' => 'none']));
        $this->assertNotContains('登録 太郎', $names(['quality' => 'none']));
        $this->assertSame(['登録 太郎'], $names(['quality' => 'few'])); // 写真が1枚だけ
        $this->assertContains('未登録 花子', $names(['success' => 'none'])); // 照合の記録がない
        $this->assertSame(['登録 太郎'], $names(['success' => '-70']));      // 2回とも本人と認められなかった
        foreach (['90-', '70-90'] as $range) {
            $this->assertSame([], $names(['success' => $range]));
        }
        foreach (['quality', 'success', 'number'] as $sort) {
            $this->get(route('admin.faces.index', ['sort' => $sort, 'direction' => 'desc']))->assertOk();
        }
        // 照合の回数（集計した値を int にそろえる）
        $counts = $this->get(route('admin.faces.index'))->viewData('matchCounts');
        $this->assertSame(['total' => 2, 'accepted' => 0], $counts[$this->registered->id]);
    }

    public function test_lookalike_list_filters(): void
    {
        $ids = fn (array $query): array => $this->get(route('admin.faces.lookalikes', $query))->assertOk()
            ->viewData('logs')->pluck('id')->all();
        $high = MatchLog::query()->whereNotNull('second_student_id')->value('id');

        $this->assertSame([$high], $ids([]));
        $this->assertCount(1, $ids(['similarity' => 'low']));
        $this->assertCount(2, $ids(['similarity' => 'all']));
        $this->assertSame([$high], $ids(['search' => $this->searchKey('lookalikes', '太郎')]));
        $this->assertSame([], $ids(['search' => $this->searchKey('lookalikes', '該当なし')]));
        $this->assertSame([$high], $ids(['student_id' => $this->registered->id]));
        $this->assertSame([$high], $ids(['count' => '1']));
        $this->assertSame([], $ids(['count' => '2-4']));

        $counts = $this->get(route('admin.faces.lookalikes'))->viewData('counts');
        $this->assertSame(['logs' => 1, 'students' => 1], $counts['high']);
        $this->assertSame(['logs' => 1, 'students' => 1], $counts['low']);
    }

    // 写真の登録：5枚まとめて入れ替える（モデルの版は、送られてきた今の版）
    public function test_photos_are_replaced_with_the_current_model_version(): void
    {
        $samples = [];
        for ($i = 0; $i < 5; $i++) {
            $samples[] = ['embedding' => $this->capture($this->registered), 'image' => self::jpegDataUrl()];
        }

        $this->postJson(route('admin.faces.store', $this->registered), [
            'model_version' => config('face.model_version'),
            'samples' => $samples,
        ])->assertOk();

        $photos = FaceSample::query()->where('student_id', $this->registered->id)->get();
        $this->assertCount(5, $photos);
        $this->assertSame([config('face.model_version')], $photos->pluck('model_version')->unique()->values()->all());
        $this->assertNotContains(null, $photos->pluck('image_path')->all());
    }

    // 検索フォームを送って、一覧の URL に付くキーを受け取る
    private function searchKey(string $list, string $term): string
    {
        $location = (string) $this->post(route('admin.searches.store', $list), ['q' => $term])->assertStatus(303)->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('search', $query);

        return (string) $query['search'];
    }

    // 小さな JPEG の data URL（写真の中身は確かめない。JPEG として読めればよい）
    private static function jpegDataUrl(): string
    {
        $image = imagecreatetruecolor(32, 32);
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();

        return 'data:image/jpeg;base64,'.base64_encode($jpeg);
    }
}
