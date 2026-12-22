<?php

declare(strict_types=1);

namespace Tests\Feature\Teacher;

use App\Enums\AttendanceMethod;
use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\MatchLog;
use App\Models\RemoteLink;
use App\Models\Subject;
use App\Models\Teacher;
use Database\Factories\TeacherFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    /** @param  array<string, mixed>  $values */
    private function store(array $values = []): TestResponse
    {
        return $this->post(route('teacher.remote-links.store'), $this->values($values));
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
}
