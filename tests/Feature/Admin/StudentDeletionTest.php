<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Attendance;
use App\Models\AttendanceChange;
use App\Models\CardRead;
use App\Models\Student;
use Database\Factories\AttendanceFactory;
use Database\Factories\MatchLogFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 出席・出欠の変更・入校証のタッチ・照合ログがある生徒は削除できない（だれの記録だったかを、監査のために残す）
 *   画面からの削除は断り、データベースでも外部キー（restrictOnDelete）で断る
 */
class StudentDeletionTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSchool();
        $this->actingAsAdmin();
    }

    public function test_student_with_attendance_is_not_deleted(): void
    {
        $subject = $this->wednesdaySubject();
        $student = $this->studentOf($subject);
        AttendanceFactory::new()->create(['student_id' => $student->id, 'subject_id' => $subject->id, 'date' => self::TODAY]);

        $this->from(route('admin.students.edit', $student))
            ->delete(route('admin.students.destroy', [$student, 'year' => 2026]))
            ->assertRedirect(route('admin.students.edit', $student))
            ->assertSessionHas('error');

        $this->assertModelExists($student);
        $this->assertSame(1, Attendance::query()->where('student_id', $student->id)->count());
    }

    // 入校証のタッチ・照合ログ・出欠の変更の記録があるときも、だれの記録だったかを残すために削除しない
    public function test_student_with_touch_match_log_or_change_is_not_deleted(): void
    {
        $subject = $this->wednesdaySubject();
        $student = $this->studentOf($subject);
        $card = $student->cards()->create(['idm' => '0123456789ABCDEF', 'is_active' => true]);
        $records = [
            fn (): Model => CardRead::query()->create(['student_card_id' => $card->id, 'student_id' => $student->id]),
            fn (): Model => MatchLogFactory::new()->create(['student_id' => $student->id]),
            fn (): Model => AttendanceChange::query()->create(['student_id' => $student->id, 'subject_id' => $subject->id, 'date' => self::TODAY, 'period' => 1]),
        ];
        foreach ($records as $create) {
            $record = $create();
            $this->from(route('admin.students.edit', $student))->delete(route('admin.students.destroy', [$student, 'year' => 2026]))
                ->assertRedirect(route('admin.students.edit', $student))
                ->assertSessionHas('error', fn (string $message): bool => str_contains($message, '削除できません'));
            $this->assertModelExists($student);
            $record->delete();
        }

        // 2番目に近かっただけの照合ログは、その生徒の記録とはみなさない
        MatchLogFactory::new()->create(['student_id' => $this->studentOf()->id, 'second_student_id' => $student->id]);
        $this->delete(route('admin.students.destroy', [$student, 'year' => 2026]))->assertSessionHas('status');
        $this->assertModelMissing($student);
    }

    // 画面を通らない削除も、外部キー制約で断られる
    public function test_database_refuses_to_delete_student_with_touch_or_match_log(): void
    {
        [$touched, $matched] = [$this->studentOf(), $this->studentOf()];
        $card = $touched->cards()->create(['idm' => '0123456789ABCDEF', 'is_active' => true]);
        CardRead::query()->create(['student_card_id' => $card->id, 'student_id' => $touched->id]);
        MatchLogFactory::new()->create(['student_id' => $matched->id]);

        foreach ([$touched, $matched] as $student) {
            try {
                DB::transaction(static fn () => Student::query()->whereKey($student->id)->delete());
                $this->fail('記録がある生徒を、データベースから削除できました。');
            } catch (QueryException) {
                $this->assertModelExists($student);
            }
        }
    }

    public function test_student_without_attendance_is_deleted(): void
    {
        $student = $this->studentOf($this->wednesdaySubject());

        $this->delete(route('admin.students.destroy', [$student, 'year' => 2026]))
            ->assertRedirect(route('admin.students.index', ['year' => 2026]))
            ->assertSessionHas('status');

        $this->assertModelMissing($student);
    }

    public function test_database_refuses_to_delete_student_with_attendance(): void
    {
        $subject = $this->wednesdaySubject();
        $student = $this->studentOf($subject);
        AttendanceFactory::new()->create(['student_id' => $student->id, 'subject_id' => $subject->id, 'date' => self::TODAY]);

        $this->expectException(QueryException::class);

        Student::query()->whereKey($student->id)->delete(); // 画面を通らない削除（外部キー制約で断られる）
    }
}
