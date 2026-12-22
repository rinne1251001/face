<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Attendance;
use App\Models\AttendanceChange;
use App\Models\Camera;
use App\Models\CardRead;
use App\Models\RemoteLink;
use App\Models\Student;
use App\Models\StudentCard;
use App\Models\Subject;
use App\Models\Teacher;
use Database\Factories\AttendanceFactory;
use Database\Factories\ClassroomFactory;
use Database\Factories\MatchLogFactory;
use Database\Factories\TeacherFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 記録がある教師・カメラ・入校証は削除できない（だれが・どこで・いつ記録したかを、監査のために残す）
 *   画面からの削除は断り、データベースでも外部キー（restrictOnDelete）で断る。記録がなければ削除できる
 */
class RecordedDeletionTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private Teacher $teacher;

    private Camera $camera;

    private StudentCard $card;

    private Student $student;

    private Subject $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSchool();
        $this->actingAsAdmin();
        $this->subject = $this->wednesdaySubject();
        $this->student = $this->studentOf($this->subject);
        $this->teacher = TeacherFactory::new()->create();
        $this->camera = Camera::query()->create(['classroom_id' => ClassroomFactory::new()->create()->id, 'login_id' => 'camera_test', 'password' => 'password123', 'can_login' => true]);
        $this->card = $this->student->cards()->create(['idm' => '0123456789ABCDEF', 'is_active' => true]);
    }

    public function test_teacher_camera_and_card_without_records_are_deleted(): void
    {
        $this->subject->teachers()->attach($this->teacher->id); // 担当の設定だけなら、記録ではない

        $this->delete(route('admin.teachers.destroy', $this->teacher))->assertRedirect(route('admin.teachers.index'))->assertSessionHas('status');
        $this->delete(route('admin.cameras.destroy', $this->camera))->assertRedirect(route('admin.cameras.index'))->assertSessionHas('status');
        $this->delete(route('admin.cards.destroy', $this->card))->assertRedirect(route('admin.cards.index'))->assertSessionHas('status');

        $this->assertModelMissing($this->teacher);
        $this->assertModelMissing($this->camera);
        $this->assertModelMissing($this->card);
    }

    public function test_teacher_with_any_kind_of_record_is_not_deleted(): void
    {
        $records = [
            '手動の出欠' => fn (): Model => $this->attendance(['teacher_id' => $this->teacher->id]),
            '先生の受付' => fn (): Model => $this->attendance(['recorded_by_teacher_id' => $this->teacher->id]),
            '出欠の変更' => fn (): Model => AttendanceChange::query()->create(['student_id' => $this->student->id, 'subject_id' => $this->subject->id, 'date' => self::TODAY, 'period' => 1, 'teacher_id' => $this->teacher->id]),
            '照合ログ' => fn (): Model => MatchLogFactory::new()->create(['student_id' => $this->student->id, 'teacher_id' => $this->teacher->id]),
            '入校証のタッチ' => fn (): Model => CardRead::query()->create(['student_card_id' => $this->card->id, 'student_id' => $this->student->id, 'recorded_by_teacher_id' => $this->teacher->id]),
            '出席URL' => fn (): Model => RemoteLink::query()->create(['subject_id' => $this->subject->id, 'date' => self::TODAY, 'period' => 1, 'opens_at' => '09:00', 'closes_at' => '09:10', 'keyword' => 'x', 'teacher_id' => $this->teacher->id]),
        ];
        foreach ($records as $label => $create) {
            $record = $create();
            $this->assertRefused(route('admin.teachers.destroy', $this->teacher), $this->teacher, 'ログイン可', $label);
            $record->delete();
        }

        $this->delete(route('admin.teachers.destroy', $this->teacher))->assertSessionHas('status');
        $this->assertModelMissing($this->teacher);
    }

    public function test_camera_with_any_kind_of_record_is_not_deleted(): void
    {
        $records = [
            '出席の記録' => fn (): Model => $this->attendance(['camera_id' => $this->camera->id]),
            '照合ログ' => fn (): Model => MatchLogFactory::new()->create(['student_id' => $this->student->id, 'camera_id' => $this->camera->id]),
            '入校証のタッチ' => fn (): Model => CardRead::query()->create(['student_card_id' => $this->card->id, 'student_id' => $this->student->id, 'camera_id' => $this->camera->id]),
        ];
        foreach ($records as $label => $create) {
            $record = $create();
            $this->assertRefused(route('admin.cameras.destroy', $this->camera), $this->camera, 'ログインできる', $label);
            $record->delete();
        }
    }

    // 入校証：タッチの記録が残っている間は削除できない。保持期間を過ぎて消えれば、削除できる
    public function test_card_is_deletable_only_after_its_touches_have_expired(): void
    {
        CardRead::query()->create(['student_card_id' => $this->card->id, 'student_id' => $this->student->id]);
        $this->assertRefused(route('admin.cards.destroy', $this->card), $this->card, '90日', 'タッチ');
        $this->assertSame(1, CardRead::query()->count());

        $this->travel(91)->days();
        $this->artisan('records:prune')->assertSuccessful();
        $this->delete(route('admin.cards.destroy', $this->card))->assertSessionHas('status');
        $this->assertModelMissing($this->card);
    }

    // 画面からの削除は断って前の画面に戻す。画面を通らない削除も、データベースが断る
    private function assertRefused(string $url, Model $model, string $hint, string $label): void
    {
        $this->from('/admin/back')->delete($url)->assertRedirect('/admin/back')
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, '削除できません') && str_contains($message, $hint));
        $this->assertModelExists($model);

        try {
            DB::transaction(static fn () => $model->newQuery()->whereKey($model->getKey())->delete());
            $this->fail("{$label}があるのに、データベースから削除できました。");
        } catch (QueryException) {
            $this->assertModelExists($model);
        }
    }

    /** @param  array<string, int>  $source */
    private function attendance(array $source): Attendance
    {
        return AttendanceFactory::new()->create(['student_id' => $this->student->id, 'subject_id' => $this->subject->id, 'date' => self::TODAY] + $source);
    }
}
