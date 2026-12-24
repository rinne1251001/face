<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Models\Student;
use App\Models\Subject;
use App\Services\LessonRoster;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * 授業を1つ決めて受け付けるとき（先生の受付・出席URL）に共通の確認と、その返事
 *   ・その日のその時限に、この授業があるか（祝日・休校・授業の期間の外・全クラスが授業変更でやめた時限なら、ない）
 *     今日の時限は SubjectLessonCache から読む（受付のたびに、受講生全員と在籍を読まない）
 *   ・この生徒が、その日のその時限にこの授業を受けるか（受講者・休学中か・クラスの授業変更。LessonRoster::takes()）
 *   受付時間（いつまで受け付けるか）は、受付ごとに違う（先生の受付は時限、出席URLは先生が決めた時間）ので、呼ぶ側で確かめる
 *   教室のカメラは、教室といまの授業から受講者を決める（ClassroomAttendees）ので、これは使わない
 */
final readonly class LessonGate
{
    public function __construct(
        private SubjectLessonCache $lessons,
        private LessonRoster $roster,
    ) {}

    // その日のその時限に、この授業があるか
    public function hasLesson(Subject $subject, CarbonInterface $date, int $period): bool
    {
        return in_array($period, $this->lessons->periodsOn($subject, self::day($date)), true);
    }

    // この生徒が、その日のその時限にこの授業を受けるか
    public function takes(Student $student, Subject $subject, CarbonInterface $date, int $period): bool
    {
        return $this->roster->takes($student, $subject, self::day($date), $period);
    }

    /**
     * 出席URLを使えるコマか（発行のとき RemoteLinkRequest と、生徒の受付 RemoteCheckinController で同じものを使う）
     *   その日のその時限に授業があるコマと、授業の期間の外でも、曜日と時限が時間割どおりのコマ（補講など。Subject::periodsOutsideTermOn()）
     *   祝日・休校・授業変更でなくなった時限は使えない
     */
    public function hasRemoteLesson(Subject $subject, CarbonInterface $date, int $period): bool
    {
        return $this->hasLesson($subject, $date, $period)
            || in_array($period, $subject->periodsOutsideTermOn(self::day($date)), true);
    }

    /**
     * この生徒が、出席URLのコマを受けるか（hasRemoteLesson() が true のコマで使う）
     *   授業の期間の外のコマは、その日に通っている受講生の全員が受ける（出席一覧で、時間割にない時限に記録があるときと同じ）
     */
    public function takesRemoteLesson(Student $student, Subject $subject, CarbonInterface $date, int $period): bool
    {
        return $this->hasLesson($subject, $date, $period)
            ? $this->takes($student, $subject, $date, $period)
            : in_array($student->id, $this->rosterIds($subject, $date), true);
    }

    /**
     * その日の、この授業の受講者（照合の候補は、これにそっくりさんを足したもの）。その日に休学中・退学済みの生徒は入れない
     *
     * @return list<int>
     */
    public function rosterIds(Subject $subject, CarbonInterface $date): array
    {
        return array_keys($this->roster->studentsOn($subject, self::day($date)));
    }

    /**
     * その日のその時限に、この授業がないときの返事（受付時間の外と同じ closed。端末は送り直さない）
     *
     * @param  string  $when  「今日の1限」「12/16（水）1限」など
     * @param  string  $next  あとに続ける文（どうすればよいか）
     */
    public static function noLessonReply(string $when, string $next): CheckinReply
    {
        return CheckinReply::of(CheckinResult::Closed, "{$when}に、この授業はありません（休校・授業変更など）。{$next}");
    }

    /**
     * この生徒が、この授業のこの時限を受けないときの返事
     *   生徒の名前・クラスも、受けない理由（受講者でない・授業変更）も入れない（どの受付でも同じ文。カメラの受付と同じ考え方）
     *     入校証だけなら、拾った入校証をかざすだけで、持ち主の名前やクラスの予定がわかってしまう
     *     顔認証だけなら、照合が別人を選んだときに、その人の名前がわかってしまう
     */
    public static function notEnrolledReply(): CheckinReply
    {
        $hint = 'この時限のこの授業の受講者ではありません';

        return CheckinReply::of(CheckinResult::NotEnrolled, "{$hint}。")->with(['hint' => $hint]);
    }

    private static function day(CarbonInterface $date): CarbonImmutable
    {
        return CarbonImmutable::instance($date)->startOfDay();
    }
}
