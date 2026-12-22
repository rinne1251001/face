<?php

declare(strict_types=1);

namespace Tests\Feature\Teacher;

use App\Enums\AttendanceMethod;
use App\Enums\AttendanceStatus;
use App\Enums\TimeSource;
use App\Models\Attendance;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use Database\Factories\SchoolClassFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 出席の表の「要確認」と「入校証」の印（担当授業の出席一覧・担任のクラスの表）
 *   「確認済みにする」は、画面に「要確認」と出ていた記録だけ（画面を開いたあとで届いた打刻は、先生がまだ見ていない）
 *   入校証だけの記録は「要確認」ではなく、「入校証」の印を出す
 */
class AttendanceReviewTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private Subject $subject;

    private SchoolClass $class;

    /** @var list<Student> */
    private array $students;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool('10:30:00');
        $teacher = $this->actingAsTeacher();
        $this->subject = $this->wednesdaySubject($teacher);
        $this->class = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id]);
        $this->class->teachers()->attach($teacher->id);
        $this->subject->schoolClasses()->attach($this->class->id);
        $this->students = [$this->studentOf($this->subject, $this->class->id), $this->studentOf($this->subject, $this->class->id)];
    }

    public function test_only_records_shown_on_the_screen_are_confirmed(): void
    {
        foreach ([
            ['teacher.subjects.attendance', 'teacher.subjects.attendance.review', $this->subject],
            ['teacher.classes.show', 'teacher.classes.attendance.review', $this->class],
        ] as [$page, $action, $model]) {
            Attendance::query()->delete();
            $shown = $this->record($this->students[0], needsReview: true);
            $ids = $this->hiddenIds($this->get(route($page, $model))->assertOk()->assertSeeText('1件を確認済みにする'));
            $this->assertSame([(string) $shown->id], $ids);

            $late = $this->record($this->students[1], needsReview: true); // 画面を開いたあとで届いた
            $this->post(route($action, $model), ['date' => self::TODAY, 'ids' => $ids])
                ->assertSessionHasNoErrors()->assertSessionHas('status', '要確認の打刻を1件、確認済みにしました。');
            $this->assertSame([false, true], [$shown->refresh()->needs_review, $late->refresh()->needs_review]);

            // 開き直すと、残った分が出る
            $this->assertSame([(string) $late->id], $this->hiddenIds($this->get(route($page, $model))->assertOk()));
        }
    }

    // ほかの授業の記録の ID を送っても、変わらない
    public function test_ids_outside_the_table_are_ignored(): void
    {
        $other = $this->record($this->students[0], needsReview: true, subject: $this->wednesdaySubject());

        $this->post(route('teacher.subjects.attendance.review', $this->subject), ['date' => self::TODAY, 'ids' => [$other->id]])
            ->assertSessionHas('status', '確認済みにする打刻はありませんでした。');
        $this->assertTrue($other->refresh()->needs_review);

        // ID を送らない前の画面には、再読み込みを案内する
        $this->from(route('teacher.classes.show', $this->class))
            ->followingRedirects()
            ->post(route('teacher.classes.attendance.review', $this->class), ['date' => self::TODAY])
            ->assertSeeText('画面が古いため、確認済みにできませんでした。');
    }

    public function test_card_only_records_are_marked_as_card_not_as_review(): void
    {
        $this->record($this->students[0], needsReview: false, method: AttendanceMethod::Card);
        $this->record($this->students[1], needsReview: false);

        foreach ([route('teacher.subjects.attendance', $this->subject), route('teacher.classes.show', $this->class)] as $url) {
            $html = (string) $this->get($url)->assertOk()->assertDontSee('class="review-badge"', false)->getContent();
            $this->assertSame(1, substr_count($html, '<span class="card-badge"'));
        }

        // 遅れて届いた入校証の打刻には、両方の印が付く
        Attendance::query()->where('method', AttendanceMethod::Card)->update(['needs_review' => true, 'time_source' => TimeSource::ClientDelayed]);
        $this->get(route('teacher.subjects.attendance', $this->subject))
            ->assertSee('<span class="card-badge"', false)->assertSee('class="review-badge"', false);
    }

    private function record(Student $student, bool $needsReview, AttendanceMethod $method = AttendanceMethod::Face, ?Subject $subject = null): Attendance
    {
        return Attendance::query()->create([
            'student_id' => $student->id,
            'subject_id' => ($subject ?? $this->subject)->id,
            'date' => self::TODAY,
            'period' => 1,
            'status' => AttendanceStatus::Present,
            'method' => $method,
            'needs_review' => $needsReview,
        ]);
    }

    /**
     * @param  TestResponse<\Symfony\Component\HttpFoundation\Response>  $page
     * @return list<string> 「確認済みにする」で送る ID
     */
    private function hiddenIds(TestResponse $page): array
    {
        preg_match_all('/name="ids\[\]" value="(\d+)"/', (string) $page->getContent(), $matches);

        return $matches[1];
    }
}
