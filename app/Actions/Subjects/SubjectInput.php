<?php

declare(strict_types=1);

namespace App\Actions\Subjects;

/**
 * 授業の登録・編集画面から送られてきた値（Admin\SubjectController::validated() で確かめて、保存する形にそろえたもの）
 *   以前は [授業の項目, 曜日・時限, 担当教師, クラス, 受講生] の5つを並べた配列で返していたため、
 *   受け取る側で順番を取り違えても、PHPStan では気づけなかった。名前の付いたプロパティにして、取り違えられないようにする
 */
final readonly class SubjectInput
{
    /**
     * @param  array{name: string, grade: int, start_date: string|null, end_date: string|null}  $attributes  subjects の列
     * @param  list<array{day_of_week: int, period_start: int, period_end: int, rooms: list<array{school_class_id: int|null, classroom_id: int|null, teacher_id: int|null}>}>  $schedules  曜日・時限と、その曜日の「教室と担当教師」の行（曜日の順）
     * @param  list<int>  $teacherIds  担当教師（空なら全員外す）
     * @param  list<int>  $classIds  受けるクラス（空なら全部外す）
     * @param  array{ids: list<int>, rooms: list<array{student_id: int, day_of_week: int, classroom_id: int}>}|null  $students
     *                                                                                                                          受講生と、受講生ごとの教室（「生徒入力」の欄から送られてきたときだけ。null なら、受講生はクラスで決める）
     */
    public function __construct(
        public array $attributes,
        public array $schedules,
        public array $teacherIds,
        public array $classIds,
        public ?array $students,
    ) {}
}