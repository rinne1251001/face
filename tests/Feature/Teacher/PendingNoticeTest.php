<?php

declare(strict_types=1);

namespace Tests\Feature\Teacher;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 端末にたまった受付の「未送信 n 件」（layouts/app.blade.php の #checkin-pending。件数は resources/js/app.js が入れる）
 */
class PendingNoticeTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    // 先生のどの画面にも置く（はじめは隠しておく）。受付の画面（そこから送る）と、ログインの画面・管理者の画面には置かない
    public function test_notice_is_on_every_teacher_screen_except_checkin(): void
    {
        $this->withoutVite();
        $this->setUpSchool();
        $this->get(route('teacher.login'))->assertOk()->assertDontSee('checkin-pending', false);

        $teacher = $this->actingAsTeacher();
        $subject = $this->wednesdaySubject($teacher);
        foreach ([route('teacher.dashboard'), route('teacher.subjects.show', $subject), route('teacher.subjects.attendance', $subject), route('teacher.settings.index')] as $url) {
            $this->get($url)->assertOk()
                ->assertSeeInOrder(['id="checkin-pending"', 'data-owner="teacher:'.$teacher->id.'" hidden', 'href="'.route('teacher.dashboard').'"'], false);
        }
        $this->get(route('teacher.checkin.show', $subject))->assertOk()
            ->assertDontSee('id="checkin-pending"', false)
            ->assertSee('data-owner="teacher:'.$teacher->id.'"', false);

        $this->actingAsAdmin();
        $this->get(route('admin.students.index'))->assertOk()->assertDontSee('checkin-pending', false);
    }
}
