<?php

declare(strict_types=1);

namespace App\Actions\Subjects;

/**
 * 授業の登録・編集画面から送られてきた値（Requests\Admin\SubjectRequest で確かめて、toInput() で保存する形にそろえたもの）
 *   以前は [授業の項目, 曜日・時限, 担当教師, クラス, 受講生] の5つを並べた配列で返していたため、
 *   受け取る側で順番を取り違えても、PHPStan では気づけなかった。名前の付いたプロパティにして、取り違えられないようにする
 */
final readonly class SubjectInput
{
    /**
     * 受講生（$students）は、「生徒入力」の欄から送られてきたときだけ（null なら、受講生はクラスで決める）
     *   ids    … 受講生
     *   starts … 受講を始める日（生徒ID => 'Y-m-d' か TakingPeriod::FROM_START）
     *   before … 画面を開いたときの受講生（そのあとで変わっていたら、保存しない。SyncSubjectStudents::ensureNotChanged()）
     *   never  … 外した生徒は、最初から受講していなかったことにする（登録の間違い）
     *   rooms  … 受講生ごとの教室
     *
     * @param  array{name: string, grade: int, rooms_by_class: bool, start_date: string|null, end_date: string|null}  $attributes  subjects の列（rooms_by_class が false なら、$schedules の rooms にクラスの行は入れない）
     * @param  list<array{day_of_week: int, period_start: int, period_end: int, rooms: list<array{school_class_id: int|null, classroom_id: int|null, teacher_id: int|null}>}>  $schedules  曜日・時限と、その曜日の「教室と担当教師」の行（曜日の順）
     * @param  list<int>  $teacherIds  担当教師（空なら全員外す）
     * @param  list<int>  $classIds  受けるクラス（空なら全部外す）
     * @param  array{ids: list<int>, starts: array<int, string>, before: list<int>, never: bool, rooms: list<array{student_id: int, day_of_week: int, classroom_id: int}>}|null  $students
     * @param  string|null  $scheduleSince  新しい時間割になる日（'Y-m-d' か TakingPeriod::FROM_START。画面から送られてこなければ null … ChangeTimetable が決める）
     */
    public function __construct(
        public array $attributes,
        public array $schedules,
        public array $teacherIds,
        public array $classIds,
        public ?array $students,
        public ?string $scheduleSince = null,
    ) {}

    /**
     * 「教室と担当教師」の1行分の値を、数字（選んでいなければ null）にそろえる
     *   保存する値（SubjectRequest::toInput()）と、入力エラーで戻ってきた画面（Admin\SubjectController::roomsForForm()）で同じそろえ方をする
     *
     * @param  array<mixed>  $room
     * @return array{school_class_id: int|null, classroom_id: int|null, teacher_id: int|null}
     */
    public static function roomRow(array $room): array
    {
        $id = static fn (string $key): ?int => is_numeric($room[$key] ?? null) ? (int) $room[$key] : null;

        return ['school_class_id' => $id('school_class_id'), 'classroom_id' => $id('classroom_id'), 'teacher_id' => $id('teacher_id')];
    }
}
