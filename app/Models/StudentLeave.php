<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

// 年度の途中の休学・退学（1件 ＝ 1つの期間）
//   この期間の生徒は、授業を「受けるはずの生徒」に入れない
//     ・出席の集計で欠席に数えない（AttendanceStats）
//     ・受付しない（教室のカメラ・先生の受付。返事は「受講者ではありません」と同じ）
//     ・先生の出席一覧・クラスの出欠の表に出さない（表の下に名前だけ出す）
//   休学 … start_date 〜 end_date（end_date が null なら、終わりは未定）。照合の対象（is_active）は変えない
//   退学 … start_date から先ずっと。登録すると、その年度の在籍の結果を「退学」にし、照合の対象から外し、入校証を使用停止にする
//         （年度末の年度更新でする退学と同じ。年度更新の進級の対象にも入らない）
class StudentLeave extends Model
{
    // 種類（DB に入る値 => 画面に出す名前）
    public const TYPES = [
        'leave' => '休学',
        'withdrawal' => '退学',
    ];

    protected $fillable = ['student_id', 'type', 'start_date', 'end_date', 'note'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'student_id' => 'integer',
            'start_date' => 'immutable_date',
            'end_date' => 'immutable_date',
        ];
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function isWithdrawal(): bool
    {
        return $this->type === 'withdrawal';
    }

    // 画面に出す名前（休学・退学）
    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    // 画面に出す期間（例：「2026/11/01〜2026/12/20」「2026/11/01〜（未定）」「2026/11/01〜」）
    public function periodLabel(): string
    {
        $start = $this->start_date->format('Y/m/d');

        return match (true) {
            $this->isWithdrawal() => "{$start}〜",
            $this->end_date === null => "{$start}〜（未定）",
            default => "{$start}〜{$this->end_date->format('Y/m/d')}",
        };
    }

    // その日にかかっている期間だけに絞る（使い方：StudentLeave::query()->covering($date)）
    /** @param  Builder<StudentLeave>  $query */
    public function scopeCovering(Builder $query, CarbonInterface $date): void
    {
        self::whereCovers($query->getQuery(), $date->toDateString());
    }

    // [$from, $to] のどこかにかかっている期間だけに絞る（使い方：StudentLeave::query()->overlapping($from, $to)）
    //   $to が null なら、$from から先ずっと
    /** @param  Builder<StudentLeave>  $query */
    public function scopeOverlapping(Builder $query, CarbonInterface $from, ?CarbonInterface $to): void
    {
        $query->where(fn (Builder $q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->whereDate('start_date', '<=', $to));
    }

    // 素の SQL（DB::table()）で「その日にかかっている」を書くとき（教室のカメラの受講者の SQL など）
    //   $table … student_leaves の別名（join していなければ 'student_leaves'）
    //   日付の列は whereDate で比べる（SQLite では、日付に時刻が付いて入ることがあるため。ほかの表と同じ）
    public static function whereCovers(QueryBuilder $query, string $day, string $table = 'student_leaves'): QueryBuilder
    {
        return $query
            ->whereDate("{$table}.start_date", '<=', $day)
            ->where(fn (QueryBuilder $q) => $q->whereNull("{$table}.end_date")->orWhereDate("{$table}.end_date", '>=', $day));
    }

    // その日に、休学中・退学済みの生徒の ID（$studentIds を渡すと、その中だけ調べる）
    /**
     * @param  list<int>|null  $studentIds
     * @return list<int>
     */
    public static function awayOn(CarbonInterface $date, ?array $studentIds = null): array
    {
        if ($studentIds === []) {
            return [];
        }

        $ids = [];
        foreach ($studentIds === null ? [null] : array_chunk(array_values(array_unique($studentIds)), 1000) as $chunk) {
            $query = self::query()->covering($date)->distinct();
            if ($chunk !== null) {
                $query->whereIn('student_id', $chunk);
            }
            foreach ($query->pluck('student_id') as $id) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    // その日に、この生徒は休学中・退学済みか
    public static function isAway(int $studentId, CarbonInterface $date): bool
    {
        return self::query()->where('student_id', $studentId)->covering($date)->exists();
    }

    /**
     * 生徒ごとの、[$from, $to] にかかる期間（出席の集計で、1年分をまとめて読むときに使う）
     *
     * @param  list<int>  $studentIds
     * @return array<int, list<array{0: string, 1: string|null}>> 生徒ID => [[初日, 最終日（null は終わりなし）], ...]（日付は Y-m-d）
     */
    public static function periodsFor(array $studentIds, CarbonInterface $from, CarbonInterface $to): array
    {
        $periods = [];
        foreach (array_chunk(array_values(array_unique($studentIds)), 1000) as $chunk) {
            DB::table('student_leaves')
                ->whereIn('student_id', $chunk)
                ->whereDate('start_date', '<=', $to->toDateString())
                ->where(fn (QueryBuilder $q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $from->toDateString()))
                ->get(['student_id', 'start_date', 'end_date'])
                ->each(static function (object $row) use (&$periods): void {
                    $periods[(int) $row->student_id][] = [
                        substr((string) $row->start_date, 0, 10),
                        $row->end_date === null ? null : substr((string) $row->end_date, 0, 10),
                    ];
                });
        }

        return $periods;
    }

    // periodsFor() の期間のどれかに、その日（Y-m-d）が入るか
    /** @param  list<array{0: string, 1: string|null}>  $periods */
    public static function covers(array $periods, string $day): bool
    {
        foreach ($periods as [$start, $end]) {
            if ($start <= $day && ($end === null || $day <= $end)) {
                return true;
            }
        }

        return false;
    }
}