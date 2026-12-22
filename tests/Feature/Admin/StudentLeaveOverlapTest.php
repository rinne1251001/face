<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Student;
use App\Models\StudentLeave;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 休学・退学の期間の重なり（Admin\StudentLeaveController）
 *   生徒の行をロックしてから確かめるので、ロックを待つ間に確定した記録も見て断る
 */
class StudentLeaveOverlapTest extends TestCase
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
    }

    public function test_leave_saved_while_waiting_for_the_lock_is_seen(): void
    {
        $this->whenStudentIsLocked(fn () => $this->leave('2026-12-10', '2026-12-20'));

        $this->post(route('admin.students.leaves.store', $this->student), ['type' => 'leave', 'start_date' => '2026-12-15', 'end_date' => '2026-12-25'])
            ->assertSessionHasErrors('start_date', null, 'leave');
        $this->assertSame(1, StudentLeave::query()->count());
    }

    public function test_end_date_is_checked_after_the_lock(): void
    {
        $leave = $this->leave('2026-12-01', '2026-12-05');
        $this->whenStudentIsLocked(fn () => $this->leave('2026-12-10', '2026-12-20'));

        $this->patch(route('admin.students.leaves.update', $leave), ['end_date' => '2026-12-15'])
            ->assertSessionHasErrors('end_date', null, 'leave');
        $this->assertSame('2026-12-05', $leave->refresh()->end_date?->toDateString());

        $this->patch(route('admin.students.leaves.update', $leave), ['end_date' => '2026-12-09'])->assertSessionHasNoErrors();
        $this->assertSame('2026-12-09', $leave->refresh()->end_date?->toDateString());
    }

    public function test_withdrawal_is_refused_once_the_result_is_decided(): void
    {
        $this->whenStudentIsLocked(fn () => $this->student->enrollments()->update(['result' => 'graduated']));

        $this->post(route('admin.students.leaves.store', $this->student), ['type' => 'withdrawal', 'start_date' => self::TODAY])
            ->assertSessionHasErrors('start_date', null, 'leave');
        $this->assertTrue($this->student->refresh()->is_active);
    }

    // 取り消しも、生徒の行をロックしてから確かめる（ロックを待つ間に取り消されていたら 404。照合の対象に戻すこともしない）
    public function test_cancelling_twice_does_not_reactivate_the_student(): void
    {
        $this->post(route('admin.students.leaves.store', $this->student), ['type' => 'withdrawal', 'start_date' => self::TODAY])->assertSessionHasNoErrors();
        $withdrawal = StudentLeave::query()->sole();
        $this->whenStudentIsLocked(static fn () => StudentLeave::query()->delete());

        $this->delete(route('admin.students.leaves.destroy', $withdrawal))->assertNotFound();
        $this->assertFalse($this->student->refresh()->is_active);
    }

    public function test_cancelling_a_withdrawal_restores_the_student(): void
    {
        $this->post(route('admin.students.leaves.store', $this->student), ['type' => 'withdrawal', 'start_date' => self::TODAY])->assertSessionHasNoErrors();
        $this->assertFalse($this->student->refresh()->is_active);

        $this->delete(route('admin.students.leaves.destroy', StudentLeave::query()->sole()))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue($this->student->refresh()->is_active);
        $this->assertNull($this->student->enrollments()->sole()->result);
        $this->assertSame(0, StudentLeave::query()->count());
    }

    private function leave(string $start, string $end): StudentLeave
    {
        return StudentLeave::query()->create(['student_id' => $this->student->id, 'type' => 'leave', 'start_date' => $start, 'end_date' => $end]);
    }

    // トランザクションの中で、生徒の行をロックした直後（ロックを待っている間に、ほかの管理者の保存が確定したことにする）
    private function whenStudentIsLocked(callable $callback): void
    {
        $done = false;
        $level = DB::transactionLevel();
        DB::listen(function (QueryExecuted $query) use (&$done, $level, $callback): void {
            if (! $done && DB::transactionLevel() > $level && preg_match('/^select .id. from .students./', $query->sql) === 1) {
                $done = true;
                $callback();
            }
        });
    }
}
