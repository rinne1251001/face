<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Student;
use App\Models\StudentLeave;
use App\Models\Subject;
use App\Services\Checkin\SubjectLessonCache;
use App\Support\LockedCache;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * 「この生徒は、この日のこの時限に、この授業を受けるか」を決める、ただ1つの部品
 *   出席一覧の表（Teacher\AttendanceController）・先生の受付（Teacher\CheckinController）・
 *   教室のカメラの受付（ClassroomAttendees）・受付画面の人数は、すべてここで判定する
 *   （別々に書くと、1か所だけ直したときに、表示と受付で判定が食い違うため）
 *
 * 受ける条件（takes()。すべて満たすとき）
 *   1. その日に、この授業のその時限がある（祝日・休校・授業の期間の外・全クラスが授業変更でやめた時限は、ない）
 *   2. この授業の受講生で、授業の年度に在籍している（student_subject と enrollments。在籍がない生徒は、受講生でも受けない）
 *      その日が、受講の期間の中（年度の途中で受講を始めた・やめた生徒は、受けていた日だけ。TakingPeriod）
 *   3. その日に、休学中でも退学済みでもない（StudentLeave）
 *   4. クラスの条件（classTakes()）
 *        ・クラス未定の生徒（授業の年度に在籍していて、クラスが決まっていない）は、いつも受ける
 *        ・その時限をクラスで分けていない（受けるクラスの一覧が空）なら、全員が受ける
 *        ・そうでなければ、生徒のクラスが、その時限に受けるクラスに入っている（クラスの授業変更を反映）
 *   教室（この教室で受けるか）は、教室のカメラだけが見る別の条件（ClassroomLessonCache::attendsHere()。生徒ごとに選んだ教室・クラスの教室）
 *
 * 受講生とクラスは、授業・日付ごとにキャッシュする（受付のたびに受講生の SQL を出さない）
 *   キーに時間割と名簿の版（TimetableVersion::withRoster()）を入れるので、時間割・受講する授業・クラスを変えたら、すぐに作り直される
 *   版を上げない変更（休学・退学の登録）は、config/school.php の cache.roster_ttl_seconds 秒たてば反映される
 *   作り直すのは、同じ授業・同じ日について1つのリクエストだけ（LockedCache）
 */
final readonly class LessonRoster
{
    // キャッシュの中身の形を変えたら上げる
    private const FORMAT = 4; // 4 … クラスを、その日のクラスにした（年度の途中でクラスを替えた生徒。PastClass）

    public function __construct(
        private LockedCache $cache,
        private TimetableVersion $timetable,
        private SubjectLessonCache $lessons,
        private int $ttlSeconds,
    ) {}

    /**
     * その日の時限（Subject::periodsOn() と同じ値。SubjectLessonCache から読む）
     *
     * @return list<int>
     */
    public function periodsOn(Subject $subject, CarbonInterface $date): array
    {
        return $this->lessons->periodsOn($subject, $date);
    }

    /**
     * その日に通っている受講生（授業の年度に在籍している生徒だけ。休学中・退学済みの生徒は入れない）と、授業の年度のクラス
     *
     * @return array<int, int|null> 生徒ID => クラスID（クラス未定なら null）。生徒IDの順
     */
    public function studentsOn(Subject $subject, CarbonInterface $date): array
    {
        return $this->dayOf($subject, $date)['attending'];
    }

    /**
     * その日に休学中・退学済みの受講生（授業の年度に在籍している生徒だけ）と、授業の年度のクラス
     *
     * @return array<int, int|null> 生徒ID => クラスID（クラス未定なら null）。生徒IDの順
     */
    public function awayOn(Subject $subject, CarbonInterface $date): array
    {
        return $this->dayOf($subject, $date)['away'];
    }

    // この生徒が、この日のこの時限に、この授業を受けるか（上の 1〜4 をすべて満たすか）
    public function takes(Student|int $student, Subject $subject, CarbonInterface $date, int $period): bool
    {
        $studentId = $student instanceof Student ? $student->id : $student;
        $students = $this->studentsOn($subject, $date);

        return array_key_exists($studentId, $students)
            && $this->takersAmong([$studentId => $students[$studentId]], $subject, $date, $period) !== [];
    }

    /**
     * この日のこの時限に、この授業を受ける生徒（takes() が true の生徒）
     *
     * @return array<int, int|null> 生徒ID => クラスID
     */
    public function takersOn(Subject $subject, CarbonInterface $date, int $period): array
    {
        return $this->takersAmong($this->studentsOn($subject, $date), $subject, $date, $period);
    }

    /**
     * その日に休学中・退学済みでなければ、この時限を受けていた受講生（出席一覧の「表に出していない生徒」）
     *
     * @return array<int, int|null> 生徒ID => クラスID
     */
    public function awayTakersOn(Subject $subject, CarbonInterface $date, int $period): array
    {
        return $this->takersAmong($this->awayOn($subject, $date), $subject, $date, $period);
    }

    /**
     * クラスの条件（上の 4）。生徒のクラスと、その時限に受けるクラスの一覧で決める
     *
     * @param  list<int>  $classIds  その時限に受けるクラス（SubjectLessonCache::classIdsOn()）
     */
    public static function classTakes(?int $classId, array $classIds): bool
    {
        return $classId === null || $classIds === [] || in_array($classId, $classIds, true);
    }

    /**
     * 生徒の中から、この時限を受ける生徒だけを残す（上の 1 と 4）
     *
     * @param  array<int, int|null>  $students  生徒ID => クラスID
     * @return array<int, int|null>
     */
    private function takersAmong(array $students, Subject $subject, CarbonInterface $date, int $period): array
    {
        if ($students === [] || ! in_array($period, $this->periodsOn($subject, $date), true)) {
            return [];
        }

        $classIds = $this->lessons->classIdsOn($subject, $date, $period);

        return array_filter($students, static fn (?int $classId): bool => self::classTakes($classId, $classIds));
    }

    /**
     * 授業・日付ごとの受講生（キャッシュ）
     *
     * @return array{attending: array<int, int|null>, away: array<int, int|null>}
     */
    private function dayOf(Subject $subject, CarbonInterface $date): array
    {
        $day = $date->toDateString();
        $key = sprintf('lesson_roster:f%d:%s:v%s:%d', self::FORMAT, $day, $this->timetable->withRoster(), $subject->id);

        return $this->cache->remember($key, $this->ttlSeconds, fn (): array => $this->build($subject, $day));
    }

    /**
     * 受講生・クラス・その日に休学中か を、SQL 1回で読む
     *   授業の年度に在籍している受講生だけ（join。在籍がない生徒は、student_subject に行があっても入れない）
     *   その日が受講の期間の中の生徒だけ（TakingPeriod::whereTaking()）
     *   クラスは、この授業の年度の在籍の、その日のクラス（年度の途中で替えた生徒は、替える前の日なら前のクラス。PastClass。決まっていなければ null）
     *   休学中か は、その日にかかっている休学・退学の期間があるか（StudentLeave::whereCovers()。索引で探せる書き方）
     *
     * @return array{attending: array<int, int|null>, away: array<int, int|null>}
     */
    private function build(Subject $subject, string $day): array
    {
        $away = StudentLeave::whereCovers(
            DB::table('student_leaves')->selectRaw('1')->whereColumn('student_leaves.student_id', 'student_subject.student_id'),
            $day,
        )->limit(1);

        $taking = TakingPeriod::whereTaking(DB::table('student_subject'), $day)
            ->join('enrollments', static fn (JoinClause $join): JoinClause => $join
                ->on('enrollments.student_id', '=', 'student_subject.student_id')
                ->where('enrollments.academic_year_id', '=', $subject->academic_year_id));
        $rows = PastClass::joinOn($taking, $day)
            ->where('student_subject.subject_id', $subject->id)
            ->orderBy('student_subject.student_id')
            ->select('student_subject.student_id')
            ->selectRaw(PastClass::CLASS_ID.' as school_class_id')
            ->selectSub($away, 'away') // その日にかかる期間があれば 1、なければ null
            ->get();

        $attending = [];
        $awayStudents = [];
        foreach ($rows as $row) {
            if (! is_numeric($row->student_id)) {
                continue; // 外部キーの列なので、ここには来ない
            }
            $studentId = (int) $row->student_id;
            $classId = is_numeric($row->school_class_id) ? (int) $row->school_class_id : null; // クラス未定なら null
            if ($row->away !== null) {
                $awayStudents[$studentId] = $classId;
            } else {
                $attending[$studentId] = $classId;
            }
        }

        return ['attending' => $attending, 'away' => $awayStudents];
    }
}
