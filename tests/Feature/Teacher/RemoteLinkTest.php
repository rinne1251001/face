<?php

declare(strict_types=1);

namespace Tests\Feature\Teacher;

use App\Enums\AttendanceMethod;
use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\CalendarDay;
use App\Models\MatchLog;
use App\Models\RemoteLink;
use App\Models\Subject;
use App\Models\Teacher;
use Database\Factories\SubjectFactory;
use Database\Factories\TeacherFactory;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 出席URLの一覧・発行・編集（Teacher\RemoteLinkController・RemoteLinkRequest・RemoteLinkPolicy）
 *   ・自分が担当している授業の分だけ。1コマ（授業・日付・時限）に1本。その日のその時限に授業があるコマだけ
 *   ・受付時間は先生が自由に決める（終わりは始まりより後）。キーワードも先生が決める
 *   ・記録した出席があるときは、授業・日付・時限を変えられない（受付時間とキーワードは変えられる）
 *
 * 国語は水曜1〜2限（2026-12-16 は水曜）
 */
class RemoteLinkTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private Teacher $teacher;

    private Subject $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool();

        $this->teacher = TeacherFactory::new()->create();
        $this->subject = $this->wednesdaySubject($this->teacher, 1, 2);
        $this->subject->update(['name' => '国語']);
        $this->actingAsTeacher($this->teacher);
    }

    public function test_teacher_issues_a_link_and_sees_it_in_the_list(): void
    {
        $this->store()->assertRedirect(route('teacher.remote-links.index'))->assertSessionHasNoErrors();

        $link = RemoteLink::query()->sole();
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', $link->token);
        $this->assertSame(['09:00', '09:10'], [$link->opens_at, $link->closes_at]);
        $this->assertSame('Sakura', $link->keyword);
        $this->assertSame($this->teacher->id, $link->teacher_id);

        $this->get(route('teacher.remote-links.index'))->assertOk()
            ->assertSeeText(['国語', '12/16（水）1限 9:00〜9:10', 'Sakura', '0人'])
            ->assertSee('data-copy="'.$link->url().'"', false);

        $this->get(route('teacher.remote-links.create'))->assertOk()->assertSeeText('出席URL発行');
        $this->get(route('teacher.remote-links.edit', $link))->assertOk()->assertSee('value="'.$link->url().'"', false);
    }

    public function test_link_must_be_for_an_own_lesson_with_a_valid_window(): void
    {
        $this->store(['closes_at' => '08:59'])->assertSessionHasErrors(['closes_at' => '受付の終わりは、始まりより後の時刻にしてください。']);
        $this->store(['period' => 3])->assertSessionHasErrors('period');              // 水曜3限に国語はない
        $this->store(['date' => '2026-12-17'])->assertSessionHasErrors('period');     // 木曜に国語はない
        $this->store(['keyword' => ''])->assertSessionHasErrors('keyword');

        $others = $this->wednesdaySubject(TeacherFactory::new()->create());
        $this->store(['subject_id' => $others->id])->assertSessionHasErrors(['subject_id' => 'この授業の担当ではありません。']);

        $this->assertSame(0, RemoteLink::query()->count());
    }

    // 授業の欄に出すのは、自分が担当する曜日の授業だけ（今日の授業でなくても、先に発行できるように出す）
    //   曜日ごとの担当は、時間割の「教室と担当教師」の行で決まる。だれも決めていない曜日は、授業の担当教師の全員
    public function test_only_subjects_on_own_weekdays_can_be_chosen(): void
    {
        $other = TeacherFactory::new()->create();
        // 国語（水曜。担当教師の行がない）… 出す
        $this->subjectOn('数学', [2 => [$this->teacher->id, null], 4 => [$other->id]]);    // 火曜は自分、木曜はほかの先生
        $this->subjectOn('理科', [1 => [$other->id], 5 => [$other->id, null]]);            // どの曜日もほかの先生
        $this->subjectOn('英語', [1 => [$other->id, $this->teacher->id], 3 => [null]]);    // 月曜は2人で、水曜は決めていない
        $this->subjectOn('特別講義', []);                                                  // 毎週の時間割がない（変則授業だけ）

        $page = $this->get(route('teacher.remote-links.create'))->assertOk();
        $this->assertEqualsCanonicalizing(['国語（水曜 1〜2限）', '数学（火曜 3限）', '英語（月曜 3限・水曜 3限）', '特別講義（不定期）'], $this->subjectOptions($page));

        // もう1人の先生には、その先生が担当する曜日
        $this->actingAsTeacher($other);
        $this->assertEqualsCanonicalizing(
            ['数学（木曜 3限）', '理科（月曜 3限・金曜 3限）', '英語（月曜 3限・水曜 3限）', '特別講義（不定期）'],
            $this->subjectOptions($this->get(route('teacher.remote-links.create'))->assertOk()),
        );
    }

    // 教師のホームの「出席URL発行」：授業・日付・時限・受付時間が入った画面が開く。キーワードを入れるだけで発行できる
    public function test_dashboard_opens_the_form_with_the_lesson_filled_in(): void
    {
        $url = route('teacher.remote-links.create', ['subject' => $this->subject->id, 'date' => self::TODAY, 'period' => 2]);
        $this->get(route('teacher.dashboard'))->assertOk()->assertSee('href="'.e($url).'"', false);

        $page = $this->get($url)->assertOk();
        $this->assertSame(
            ['subject_id' => (string) $this->subject->id, 'date' => self::TODAY, 'period' => '2', 'opens_at' => '10:00', 'closes_at' => '10:50', 'keyword' => ''],
            $this->formValues($page),
        );
        $this->post(route('teacher.remote-links.store'), ['keyword' => 'Sakura'] + $this->formValues($page))->assertSessionHasNoErrors();
        $link = RemoteLink::query()->sole();

        // もう発行してあるコマなら、その編集の画面へ。ほかの時限は、発行の画面
        $this->get($url)->assertRedirect(route('teacher.remote-links.edit', $link))->assertSessionHas('status', 'このコマの出席URLは、もう発行されています。');
        $this->get(route('teacher.remote-links.create', ['subject' => $this->subject->id, 'date' => self::TODAY, 'period' => 1]))->assertOk();
    }

    // ホームには、担当授業なら、ほかの先生が担当する曜日の授業も出る。その「出席URL発行」でも、授業が選ばれている
    //   担当していない授業・学校にない時限・日付の形の間違いは、入れない
    public function test_prefilled_values_are_checked(): void
    {
        $other = TeacherFactory::new()->create();
        $science = $this->subjectOn('理科', [3 => [$other->id]]);
        $page = $this->get(route('teacher.remote-links.create', ['subject' => $science->id, 'date' => self::TODAY, 'period' => 3]))->assertOk();
        $this->assertSame((string) $science->id, $this->formValues($page)['subject_id']);

        $notMine = $this->wednesdaySubject($other);
        $page = $this->get(route('teacher.remote-links.create', ['subject' => $notMine->id, 'period' => 99]))->assertOk();
        $this->assertSame(['subject_id' => '', 'date' => self::TODAY, 'period' => '', 'opens_at' => '', 'closes_at' => '', 'keyword' => ''], $this->formValues($page));
        $this->get(route('teacher.remote-links.create', ['date' => 'xxx']))->assertSessionHasErrors('date');
    }

    // 授業の期間（前期など）が終わっていても、曜日と時限が時間割どおりなら発行できる（祝日・休校・年度の外は発行できない）
    public function test_can_be_issued_outside_the_term_on_a_timetable_weekday(): void
    {
        $this->subject->update(['start_date' => '2026-04-01', 'end_date' => '2026-09-30']);
        CalendarDay::query()->create(['date' => '2027-01-20', 'timetable_date' => null]);          // 休校
        CalendarDay::query()->create(['date' => '2027-01-23', 'timetable_date' => '2027-01-20']); // 土曜に、水曜の時間割（振替）

        $this->storeOutsideTerm(['date' => '2027-01-13', 'period' => 2]);
        $this->storeOutsideTerm(['date' => '2027-01-23']);
        $this->store(['date' => '2027-01-13', 'period' => 3])->assertSessionHasErrors([
            'period' => '1/13（水）の3限に、この授業はありません。この授業の時間割は「水曜 1〜2限」です（祝日・休校・授業変更でなくなった日は発行できません）。',
        ]);
        $this->store(['date' => '2027-01-14'])->assertSessionHasErrors('period'); // 木曜
        $this->store(['date' => '2027-01-20'])->assertSessionHasErrors('period'); // 休校
        $this->storeOutsideTerm(['date' => '2026-12-23']);
        $this->storeOutsideTerm(['date' => '2027-02-24']);
        $this->store(['date' => '2027-04-07'])->assertSessionHasErrors('period'); // 次の年度

        $this->assertSame(4, RemoteLink::query()->count());
    }

    // 期間の外の日は、確かめてから発行する。確かめたのとは別の日・別の授業に変えて送ったら、もう一度聞く
    public function test_asks_before_issuing_outside_the_term(): void
    {
        $this->subject->update(['start_date' => '2026-04-01', 'end_date' => '2026-09-30']);
        $message = "2026/12/23（水）は、「{$this->subject->name}」の授業の期間（4月1日 - 9月30日）の外です。";

        $page = $this->from(route('teacher.remote-links.create'))->followingRedirects()->store(['date' => '2026-12-23', 'keyword' => 'さくら'])->assertOk()
            ->assertSee('<dialog id="outside-term"', false)
            ->assertSeeText([$message, '出席を取らなかった受講生は欠席になります', 'この日で発行する'])
            ->assertSee('name="outside_term_ok" value="'.$this->subject->id.'|2026-12-23"', false);
        $this->assertSame(['2026-12-23', 'さくら'], [$this->formValues($page)['date'], $this->formValues($page)['keyword']]); // 入力はそのまま
        $this->assertSame(0, RemoteLink::query()->count());

        $this->store(['date' => '2026-12-30', 'outside_term_ok' => $this->subject->id.'|2026-12-23'])->assertSessionHasErrors('outside_term');
        $this->store(['date' => '2026-12-23', 'outside_term_ok' => $this->subject->id.'|2026-12-23'])->assertSessionHasNoErrors();
        $link = RemoteLink::query()->sole();

        // 編集：コマを変えなければ聞かない。期間の外の別の日に変えるときは、また聞く
        $update = fn (array $values): TestResponse => $this->put(route('teacher.remote-links.update', $link), $this->values($values));
        $update(['date' => '2026-12-23', 'keyword' => 'もみじ'])->assertSessionHasNoErrors();
        $this->assertSame('もみじ', $link->refresh()->keyword);
        $this->from(route('teacher.remote-links.edit', $link))->followingRedirects();
        $update(['date' => '2026-12-30'])->assertOk()->assertSeeText('この日に変える');
        $update(['date' => '2026-12-30', 'outside_term_ok' => $this->subject->id.'|2026-12-30'])->assertSessionHasNoErrors();
        $this->assertSame('2026-12-30', $link->refresh()->date);

        // 期間の中の日は、聞かない
        $this->subject->update(['end_date' => '2027-03-31']);
        $this->store()->assertSessionHasNoErrors();
        $this->get(route('teacher.remote-links.create'))->assertOk()->assertDontSee('<dialog id="outside-term"', false);
    }

    // 授業を選んだときに日付の欄に入れる日：担当する曜日の、いちばん近い授業の日。期間が終わっている授業は、曜日だけで決める
    public function test_next_date_of_each_subject(): void
    {
        $other = TeacherFactory::new()->create();
        $math = $this->subjectOn('数学', [4 => [$other->id], 5 => [$this->teacher->id]]); // 木曜はほかの先生、金曜は自分
        $ended = $this->subjectOn('前期の授業', [2 => [$this->teacher->id]]);
        $ended->update(['start_date' => '2026-04-01', 'end_date' => '2026-09-30']);
        $later = $this->subjectOn('1月からの授業', [2 => [$this->teacher->id]]);
        $later->update(['start_date' => '2027-01-08', 'end_date' => '2027-03-31']);
        $special = $this->subjectOn('特別講義', []);
        CalendarDay::query()->create(['date' => '2026-12-22', 'timetable_date' => null]); // 火曜の休校

        $next = $this->get(route('teacher.remote-links.create'))->assertOk()
            ->assertSee('data-next="2026-12-18"', false)
            ->viewData('nextDates');
        $this->assertEquals([
            $this->subject->id => self::TODAY, // 今日（水曜）
            $math->id => '2026-12-18',
            $ended->id => '2026-12-29',
            $later->id => '2027-01-12',
        ], $next);
        $this->assertArrayNotHasKey($special->id, $next);
    }

    // 今日の授業でなくても、先の日付で発行できる。ほかの先生が担当する曜日だけの授業でも、発行してある出席URLは編集できる
    public function test_issues_in_advance_and_edits_a_link_on_other_teachers_weekday(): void
    {
        $other = TeacherFactory::new()->create();
        $science = $this->subjectOn('理科', [5 => [$other->id]]);
        $this->store(['date' => '2027-01-13'])->assertSessionHasNoErrors(); // 4週間後の水曜

        $this->actingAsTeacher($other);
        $this->store(['subject_id' => $science->id, 'date' => '2026-12-18', 'period' => 3])->assertSessionHasNoErrors();
        $link = RemoteLink::query()->where('subject_id', $science->id)->sole();

        $this->actingAsTeacher($this->teacher);
        $this->assertSame(['国語（水曜 1〜2限）'], $this->subjectOptions($this->get(route('teacher.remote-links.create'))));
        $this->assertSame(['理科（金曜 3限）', '国語（水曜 1〜2限）'], $this->subjectOptions($this->get(route('teacher.remote-links.edit', $link))->assertOk()));
    }

    public function test_one_link_per_lesson(): void
    {
        $this->store()->assertSessionHasNoErrors();
        $this->store(['keyword' => 'Momiji'])->assertSessionHasErrors(['period' => 'このコマの出席URLは、もう発行されています。一覧から編集してください。']);
        $this->store(['period' => 2])->assertSessionHasNoErrors(); // 2限は別のコマ

        $this->assertSame(2, RemoteLink::query()->count());
    }

    // ほかの先生の授業の出席URLは、一覧に出ず、編集もできない
    public function test_other_teacher_cannot_see_or_edit_the_link(): void
    {
        $this->store()->assertSessionHasNoErrors();
        $link = RemoteLink::query()->sole();

        $this->actingAsTeacher(TeacherFactory::new()->create());
        $this->get(route('teacher.remote-links.index'))->assertOk()->assertDontSeeText('Sakura');
        $this->get(route('teacher.remote-links.edit', $link))->assertForbidden();
        $this->put(route('teacher.remote-links.update', $link), $this->values(['keyword' => 'Momiji']))->assertForbidden();
        $this->assertSame('Sakura', $link->refresh()->keyword);
    }

    // 記録した出席があるときは、コマ（授業・日付・時限）を変えられない。受付時間とキーワードは変えられる
    //   編集の画面には、記録した出席と、照合ログの IP アドレス・ブラウザを出す
    public function test_lesson_is_locked_after_records_but_window_and_keyword_can_change(): void
    {
        $this->store()->assertSessionHasNoErrors();
        $link = RemoteLink::query()->sole();
        $this->put(route('teacher.remote-links.update', $link), $this->values(['period' => 2]))->assertSessionHasNoErrors();
        $this->assertSame(2, $link->refresh()->period); // 記録がなければ、コマも変えられる

        $student = $this->studentOf($this->subject);
        $log = MatchLog::query()->create([
            'student_id' => $student->id, 'accepted' => true, 'model_version' => 'test',
            'remote_link_id' => $link->id, 'ip_address' => '203.0.113.7', 'user_agent' => 'TestPhone/1.0',
        ]);
        Attendance::query()->create([
            'student_id' => $student->id, 'subject_id' => $this->subject->id, 'date' => self::TODAY, 'period' => 2,
            'status' => AttendanceStatus::Present, 'method' => AttendanceMethod::Url,
            'remote_link_id' => $link->id, 'match_log_id' => $log->id, 'checked_at' => '2026-12-16 10:03:00',
        ]);

        $this->put(route('teacher.remote-links.update', $link), $this->values(['period' => 1]))
            ->assertSessionHasErrors('period');
        $this->put(route('teacher.remote-links.update', $link), $this->values(['period' => 2, 'opens_at' => '10:00', 'closes_at' => '10:20', 'keyword' => 'Momiji']))
            ->assertRedirect(route('teacher.remote-links.index'))
            ->assertSessionHasNoErrors();
        $link->refresh();
        $this->assertSame([2, '10:00', '10:20', 'Momiji'], [$link->period, $link->opens_at, $link->closes_at, $link->keyword]);

        $this->get(route('teacher.remote-links.index'))->assertSeeText('1人');
        $this->get(route('teacher.remote-links.edit', $link))->assertOk()
            ->assertSeeText(['この出席URLで記録した出席（1人）', '10:03:00', $student->name, '出席', '203.0.113.7', 'TestPhone/1.0']);
    }

    // コマを変えようとして、入力のチェックを通ったあとに生徒の記録が入ったら、変えない（ロックしてから、もう一度確かめる）
    public function test_lesson_is_not_moved_when_a_record_arrives_after_the_check(): void
    {
        $this->store()->assertSessionHasNoErrors();
        $link = RemoteLink::query()->sole();
        $student = $this->studentOf($this->subject);

        $arrived = false;
        Event::listen(TransactionBeginning::class, function () use (&$arrived, $link, $student): void {
            if (! $arrived) {
                $arrived = true;
                Attendance::query()->create([
                    'student_id' => $student->id, 'subject_id' => $this->subject->id, 'date' => self::TODAY, 'period' => 1,
                    'status' => AttendanceStatus::Present, 'method' => AttendanceMethod::Url, 'remote_link_id' => $link->id,
                ]);
            }
        });

        $this->put(route('teacher.remote-links.update', $link), $this->values(['period' => 2, 'keyword' => 'Momiji']))
            ->assertSessionHasErrors(['period' => 'この出席URLで記録した出席があるため、授業・日付・時限は変えられません（受付時間とキーワードは変えられます）。']);
        $this->assertTrue($arrived);
        $this->assertSame([1, 'Sakura'], [$link->refresh()->period, $link->keyword]);
    }

    /** @param  array<string, mixed>  $values */
    private function store(array $values = []): TestResponse
    {
        return $this->post(route('teacher.remote-links.store'), $this->values($values));
    }

    // 授業の期間の外の日に、確かめてから発行する
    /** @param  array<string, mixed>  $values */
    private function storeOutsideTerm(array $values): void
    {
        $this->store($values)->assertSessionHasErrors('outside_term');
        $this->store($values + ['outside_term_ok' => $this->subject->id.'|'.$values['date']])->assertSessionHasNoErrors();
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function values(array $values = []): array
    {
        return $values + [
            'subject_id' => $this->subject->id,
            'date' => self::TODAY,
            'period' => 1,
            'opens_at' => '09:00',
            'closes_at' => '09:10',
            'keyword' => 'Sakura',
        ];
    }

    /**
     * 自分とほかの先生が担当教師の授業（3限）
     *
     * @param  array<int, list<int|null>>  $days  曜日 => 「教室と担当教師」の行の担当教師
     */
    private function subjectOn(string $name, array $days): Subject
    {
        $subject = SubjectFactory::new()->create(['academic_year_id' => $this->year->id, 'name' => $name]);
        foreach ($days as $day => $rows) {
            $schedule = $subject->schedules()->create(['day_of_week' => $day, 'period_start' => 3, 'period_end' => 3]);
            foreach ($rows as $teacherId) {
                $schedule->rooms()->create(['teacher_id' => $teacherId]);
            }
        }
        $subject->teachers()->attach(Teacher::query()->pluck('id')); // 授業の担当教師は全員

        return $subject;
    }

    // 発行の画面を開いたときに、欄に入っている値
    /** @return array<string, string> */
    private function formValues(TestResponse $page): array
    {
        $html = (string) $page->getContent();
        $values = [];
        foreach (['subject_id', 'date', 'period', 'opens_at', 'closes_at', 'keyword'] as $name) {
            $values[$name] = preg_match('/<select[^>]*name="'.$name.'".*?<\/select>/s', $html, $select) === 1
                ? (preg_match('/<option value="(\d+)"[^>]* selected/', $select[0], $option) === 1 ? $option[1] : '')
                : (preg_match('/<input[^>]*name="'.$name.'" value="([^"]*)"/', $html, $input) === 1 ? $input[1] : 'なし');
        }

        return $values;
    }

    // 授業の欄の選択肢
    /** @return list<string> */
    private function subjectOptions(TestResponse $page): array
    {
        preg_match('/<select[^>]*id="subject_id".*?<\/select>/s', (string) $page->getContent(), $select);
        preg_match_all('/<option value="\d+"[^>]*>(.*?)<\/option>/u', $select[0], $names);

        return $names[1];
    }
}
