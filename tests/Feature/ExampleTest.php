<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// トップページは教師のホームへ。ログインしていなければ、教師のログイン画面が開く
class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_top_page_redirects_to_teacher_home(): void
    {
        $this->get('/')->assertRedirect('/teacher');
    }

    public function test_teacher_login_page_opens(): void
    {
        $this->withoutVite();

        $this->get('/teacher')->assertRedirect(route('teacher.login'));
        $this->get(route('teacher.login'))->assertOk();
    }
}
