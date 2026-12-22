<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\FiltersByEnrollment;
use App\Http\Controllers\Concerns\SortsList;
use App\Http\Controllers\Concerns\UsesAcademicYear;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Faces\FaceSampleStoreRequest;
use App\Models\AcademicYear;
use App\Models\FaceSample;
use App\Models\MatchLog;
use App\Models\Student;
use App\Services\Face\EmbeddingShape;
use App\Services\Face\FaceImageStore;
use App\Services\Face\FaceQuality;
use App\Services\Face\FaceVector;
use App\Support\Like;
use Closure;
use Illuminate\Contracts\Database\Query\Expression as ExpressionContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

// 顔写真（サンプルデータ）の登録・画像の表示・削除（管理者のみ）
class FaceSampleController extends Controller
{
    use FiltersByEnrollment; // enrollmentFilters() など（学科・学年・クラスでの絞り込み）
    use SortsList; // applySort()
    use UsesAcademicYear; // yearOrFail()

    // 顔写真一覧の、登録品質での絞り込みの選択肢（URL の ?quality= の値 => 表示。FaceQuality::of() の level）
    private const QUALITY_FILTERS = [
        'good' => '良い',
        'fair' => 'ふつう',
        'poor' => '要再登録',
        'few' => '1枚だけ',
        'none' => '未登録',
    ];

    // 顔写真一覧の、成功率（%）での絞り込みの選択肢（min 以上・max 未満。none は照合の記録がない生徒）
    //   整数で書く（小数を ? に渡すと文字列として送られ、SQLite では数値と比べられないため）
    private const SUCCESS_RANGES = [
        '90-' => ['label' => '90%以上', 'min' => 90, 'max' => null],
        '70-90' => ['label' => '70〜90%', 'min' => 70, 'max' => 90],
        '-70' => ['label' => '70%未満', 'min' => null, 'max' => 70],
        'none' => ['label' => '記録なし', 'min' => null, 'max' => null],
    ];

    // 照合の成功率（%）を出す SQL（照合ログの生徒がこの生徒だった照合のうち、本人と認められた割合。0〜100。照合がなければ null）
    //   なりすましで断った照合は数えない
    private const SUCCESS_RATE_SQL = '(select avg(case when accepted then 100.0 else 0 end) from match_logs where match_logs.student_id = students.id and not match_logs.spoof)';

    // そっくり一覧の、同じ2人の組み合わせの回数での絞り込みの選択肢（min 回以上・max 回以下）
    private const PAIR_COUNT_RANGES = [
        '1' => ['label' => '1回だけ', 'min' => 1, 'max' => 1],
        '2-4' => ['label' => '2〜4回', 'min' => 2, 'max' => 4],
        '5-' => ['label' => '5回以上', 'min' => 5, 'max' => null],
    ];

    public function __construct(
        private FaceQuality $quality,
        private FaceImageStore $images, // 顔写真のファイル（暗号化して保存する。推測できないフォルダ名）
    ) {}

    // 顔写真の一覧（生徒ごとに、顔写真・登録品質・特徴量・照合の成功率）。config('app.per_page') 人ずつ
    //   検索・学科・学年・クラス・登録品質・成功率での絞り込みと、並び替えができる
    //   何も並び替えていなければ、照合の対象（停止中でない）生徒を先に、学籍番号の順
    //   学科・学年・クラスは、今年度（?year= があればその年度）の在籍で絞り込む
    public function index(Request $request): Response|RedirectResponse
    {
        if (! AcademicYear::query()->exists()) {
            return redirect()->route('admin.years.index')->with('status', '先に「年度更新」から年度を登録してください。');
        }
        $year = $this->yearOrFail($request);
        $version = config('face.model_version');

        // 検索の文字（文字以外が送られてきたときは絞り込まない）
        $input = $request->query('q');
        $q = is_string($input) ? trim($input) : '';
        $filters = $this->enrollmentFilters($request); // 学科・学年・クラス
        $quality = $this->choice($request, 'quality', self::QUALITY_FILTERS);
        $success = $this->choice($request, 'success', self::SUCCESS_RANGES);

        // 今のモデルの写真（照合に使われる写真）だけにする条件
        $usable = fn (Builder $f): Builder => $f->where('model_version', $version);

        // 写真は、一覧に出す列だけ読む。特徴量（暗号化した約7KB）は、今のモデルの写真の分だけ読む
        // （登録品質 FaceQuality::of() が使う。古いモデルの写真の特徴量は使わないので、DB から送らせない）
        $query = Student::query()
            ->with(['faceSamples' => fn ($q) => $q
                ->select(['id', 'student_id', 'image_path', 'dimension', 'model_version', 'created_at'])
                ->selectRaw('case when model_version = ? then embedding end as embedding', [$version])
                ->orderBy('id')])
            ->withCount(['faceSamples as usable_count' => $usable]) // 照合に使える写真の枚数（「特徴量」の並び替えに使う）
            // キーワード：名前・フリガナ・学籍番号
            ->when($q !== '', fn ($w) => $w->where(fn ($w) => $w
                ->whereRaw(Like::sql('name'), [Like::contains($q)])
                ->orWhereRaw(Like::sql('furigana'), [Like::contains($q)])
                ->orWhereRaw(Like::sql('student_number'), [Like::contains($q)])))
            // 年度：その年度に在籍している生徒だけ（?year= がなければ今年度。卒業生の写真は、その年度を選ぶと見える）
            //   学科・学年・クラスを選んでいたら、その年度の在籍で絞り込む
            ->whereHas('enrollments', $this->enrollmentCondition($year, $filters))
            // 登録品質のうち、写真の枚数だけで決まるもの（未登録 … 今のモデルの写真がない／1枚だけ）
            ->when($quality === 'none', fn ($w) => $w->whereDoesntHave('faceSamples', $usable))
            ->when($quality === 'few', fn ($w) => $w->whereHas('faceSamples', $usable, '=', 1));

        // 成功率
        if ($success === 'none') {
            // 照合の記録がない生徒（なりすましで断った照合を除く）
            $query->whereNotExists(fn (QueryBuilder $l) => $l->from('match_logs')
                ->whereColumn('match_logs.student_id', 'students.id')
                ->where('match_logs.spoof', false));
        } elseif ($success !== '') {
            $range = self::SUCCESS_RANGES[$success];
            if ($range['min'] !== null) {
                $query->whereRaw(self::SUCCESS_RATE_SQL.' >= ?', [$range['min']]);
            }
            if ($range['max'] !== null) {
                $query->whereRaw(self::SUCCESS_RATE_SQL.' < ?', [$range['max']]);
            }
        }

        // 登録品質のうち、写真どうしを比べて決まるもの（良い・ふつう・要再登録）は、SQL だけでは絞り込めない
        // ほかの条件で絞り込んだ生徒の登録品質を FaceQuality に聞いて（写真が変わるまでキャッシュされる）、当てはまる生徒の ID で絞り込む
        if (in_array($quality, ['good', 'fair', 'poor'], true)) {
            $levels = $this->quality->levels((clone $query)->select('students.id'));
            $query->whereIn('students.id', array_keys($levels, $quality, true));
        }

        // 並び替え（何も指定がなければ、照合の対象の生徒を先に、学籍番号の順）
        if (! $request->filled('sort')) {
            $query->orderByDesc('is_active');
        }
        [$sort, $direction] = $this->applySort($query, $request, [
            'number' => 'student_number', // 学籍番号の順（見出しはない。何も指定がないときの並び順）
            'name' => 'furigana',
            // 登録品質：良い → ふつう → 要再登録 → 1枚だけ → 未登録 の順（重いので、この列で並び替えるときだけ計算する）
            'quality' => $request->query('sort') === 'quality' ? $this->qualityRank($query) : 'students.id',
            'samples' => 'usable_count', // 照合に使える写真の枚数
            'success' => DB::raw(self::SUCCESS_RATE_SQL), // 照合の成功率（記録がない生徒は、昇順で先頭）
        ], 'number');

        $students = $query
            ->orderBy('student_number') // 同じ値どうしは学籍番号の順
            ->orderBy('id')
            ->paginate(config()->integer('app.per_page'))
            ->withQueryString(); // ページ送り・並び替えのリンクにも、検索・絞り込みの条件を付ける

        // 照合の成功率：照合ログの生徒がこの生徒だった回数と、そのうち本人と認められた（accepted）回数
        //   学生証ありの照合は学生証の持ち主、学生証なしの照合はいちばん近かった生徒の記録になる
        $logs = MatchLog::query()
            ->whereIn('student_id', $students->pluck('id'))
            ->where('spoof', false) // なりすましで断った照合は数えない（写真の登録の良し悪しとは関係ない）
            ->selectRaw('student_id, count(*) as total, sum(case when accepted then 1 else 0 end) as accepted')
            ->groupBy('student_id')
            ->toBase() // 集計した行は MatchLog のモデルではないので、素の行として受け取る
            ->get()
            ->keyBy('student_id');

        // 何か1つでも絞り込んでいるか（「クリア」の表示と、0件のときの文に使う）
        $filtering = $q !== '' || $this->hasEnrollmentFilter($filters) || $quality !== '' || $success !== '';

        $data = [
            'students' => $students,
            // 生徒ID => 登録品質（FaceQuality::of() を参照）
            'qualities' => $students->mapWithKeys(fn (Student $student) => [$student->id => $this->quality->of($student->faceSamples)])->all(),
            // 生徒ID => ['total' => 照合の回数, 'accepted' => 本人と認められた回数]
            'matchCounts' => $logs->map(fn (object $row): array => ['total' => self::intOf($row->total ?? null), 'accepted' => self::intOf($row->accepted ?? null)])->all(),
            'modelVersion' => $version,
            'threshold' => config('face.threshold'),
            ...compact('filtering', 'sort', 'direction'),
        ];

        // Ajax（並び替え・ページ送り）のときは、一覧の表の部分だけを返す
        if ($request->ajax()) {
            return response()->view('admin.faces.partials.list', $data)->header('Vary', 'X-Requested-With');
        }

        return response()
            ->view('admin.faces.index', $data + [
                'year' => $year,
                ...$this->enrollmentFilterOptions($year), // 学科・学年・クラスの選択肢
                'qualityFilters' => self::QUALITY_FILTERS,
                'successRanges' => self::SUCCESS_RANGES,
                ...compact('q', 'filters', 'quality', 'success'),
            ])
            // 同じ URL で「ページ全体」と「表だけ」を返し分けるので、ブラウザのキャッシュで混ざらないようにする
            ->header('Vary', 'X-Requested-With');
    }

    // 登録品質で並び替えるための値（良い 4・ふつう 3・要再登録 2・1枚だけ 1・未登録 0）
    //   登録品質は PHP で計算するので、絞り込んだ生徒の分を計算して「生徒ID が○○なら 4」という SQL の式にする
    //   （式に入れるのは、データベースから取り出した生徒ID（数字）だけ）
    /** @param  Builder<Student>  $query */
    private function qualityRank(Builder $query): ExpressionContract
    {
        $students = (clone $query)->select('students.id'); // 生徒の ID だけを取り出すクエリ
        $levels = $this->quality->levels($students); // 生徒ID => good／fair／poor（今のモデルの写真が2枚以上の生徒）
        // 今のモデルの写真が1枚だけの生徒
        $few = FaceSample::query()
            ->whereIn('student_id', $students)
            ->where('model_version', config('face.model_version'))
            ->groupBy('student_id')
            ->havingRaw('count(*) = 1')
            ->pluck('student_id')
            ->map(fn (mixed $id): int => self::intOf($id))
            ->all();

        $groups = [4 => array_keys($levels, 'good', true), 3 => array_keys($levels, 'fair', true), 2 => array_keys($levels, 'poor', true), 1 => $few];
        $cases = '';
        foreach ($groups as $rank => $ids) {
            if ($ids !== []) {
                $cases .= ' when students.id in ('.implode(',', array_map('intval', $ids)).") then {$rank}";
            }
        }

        // （PHPStan は「SQL の文は、書いたままの文字だけにする」ように求めるが、ここに入るのは intval した生徒ID と数字だけなので安全）
        return new Expression($cases === '' ? '0' : "case{$cases} else 0 end"); // @phpstan-ignore argument.type
    }

    // URL の値が選択肢のキーなら、その値。そうでなければ ''（すべて）
    /** @param  array<array-key, mixed>  $options */
    private function choice(Request $request, string $key, array $options): string
    {
        $value = $request->query($key);

        return is_string($value) && array_key_exists($value, $options) ? $value : '';
    }

    // そっくり一覧（本人と認められなかった照合）
    //   ?similarity=high（ふだん）… 1位の類似度がしきい値（face.threshold）以上で、1位と2位の類似度の差（margin）が
    //                               規定値（face.margin）より小さかった照合（＝そっくりな生徒がいて認められなかった照合）
    //   ?similarity=low … 1位の類似度がしきい値より低かった照合すべて（だれにも似ていない顔。margin は問わない）
    //   ?similarity=all … high と low の両方（本人と認められなかった照合すべて。本人と認められた照合は、この画面には出さない）
    //   それ以外の値・指定なし … high
    //   検索・学科・学年・クラス・生徒・回数での絞り込みと、並び替えができる（何も並び替えていなければ新しい順）
    //   学科・学年・クラス・生徒は、①（いちばん近かった生徒）か②（2番目に近かった生徒）のどちらかが当てはまる照合
    public function lookalikes(Request $request): Response|RedirectResponse
    {
        if (! AcademicYear::query()->exists()) {
            return redirect()->route('admin.years.index')->with('status', '先に「年度更新」から年度を登録してください。');
        }
        $year = $this->yearOrFail($request);

        $similarity = match ($request->query('similarity')) {
            'low' => 'low',
            'all' => 'all',
            default => 'high', // 指定なし（はじめて開いたとき）も high
        };
        // 選択肢ごとの、一覧に出す照合の条件（一覧・件数・「何回目か」を数えるときに使う）
        //   生徒が削除された照合（と、顔がだれも登録されていないときの照合）は、どれにも出さない
        //   列名にテーブル名を付けていないので、回数を数えるサブクエリ（pair）の中でも、そのまま使える
        // そっくり：類似度はしきい値以上なのに、2位との差が小さかった（登録が1人だけだと2位がいないので margin は null）
        $isHigh = fn (Builder|QueryBuilder $query): Builder|QueryBuilder => $query
            ->whereNotNull('student_id')
            ->where('similarity', '>=', config('face.threshold'))
            ->whereNotNull('margin')
            ->where('margin', '<', config('face.margin'));
        // だれにも似ていない：類似度がしきい値より低かった照合すべて（margin は問わない）
        $isLow = fn (Builder|QueryBuilder $query): Builder|QueryBuilder => $query
            ->whereNotNull('student_id')
            ->where('similarity', '<', config('face.threshold'));
        $conditions = [
            'high' => $isHigh,
            'low' => $isLow,
            // すべて：high か low（( … ) or ( … ) のかっこを付けて、ほかの絞り込みと混ざらないようにする）
            'all' => fn (Builder|QueryBuilder $query): Builder|QueryBuilder => $query->where(fn (Builder|QueryBuilder $w) => $w->where($isHigh)->orWhere($isLow)),
        ];
        // 年度：その年度の期間に照合した記録だけ（?year= がなければ今年度。照合ログの一覧と同じ）
        //   一覧・件数・人数・「何回目か」・生徒の選択肢のすべてで、この期間の照合だけを数える
        $yearFrom = $year->start_date->copy()->startOfDay();
        $yearUntil = $year->end_date->copy()->addDay()->startOfDay();
        //   （回数を数えるサブクエリ（pair）では素のクエリビルダーで呼ばれるので、どちらも受け取る）
        $inYear = fn (Builder|QueryBuilder $query) => $query->where('created_at', '>=', $yearFrom)->where('created_at', '<', $yearUntil);
        $isLookalike = fn (Builder|QueryBuilder $query) => $conditions[$similarity]($inYear($query));

        // 選択肢ごとの件数と人数（いちばん近かった生徒①の人数）。絞り込みに関係なく、選択肢に表示する
        //   high と low を1回の SQL で数える（照合ログを2回読まない）。条件は $conditions と同じ
        $threshold = config()->float('face.threshold');
        $margin = config()->float('face.margin');
        $high = 'similarity >= ? and margin is not null and margin < ?';
        $low = 'similarity < ?';
        $row = MatchLog::query()->where($inYear)->whereNotNull('student_id')->whereNotNull('similarity')->toBase()
            ->selectRaw(
                "sum(case when {$high} then 1 else 0 end) as high_logs, count(distinct case when {$high} then student_id end) as high_students,"
                ." sum(case when {$low} then 1 else 0 end) as low_logs, count(distinct case when {$low} then student_id end) as low_students",
                [$threshold, $margin, $threshold, $margin, $threshold, $threshold],
            )
            ->first();
        $counts = [
            'high' => ['logs' => self::intOf($row->high_logs ?? null), 'students' => self::intOf($row->high_students ?? null)],
            'low' => ['logs' => self::intOf($row->low_logs ?? null), 'students' => self::intOf($row->low_students ?? null)],
        ];

        // 検索の文字（文字以外が送られてきたときは絞り込まない）
        $input = $request->query('q');
        $q = is_string($input) ? trim($input) : '';
        $filters = $this->enrollmentFilters($request); // 学科・学年・クラス
        $studentId = $request->integer('student_id');
        $pairCount = $this->choice($request, 'count', self::PAIR_COUNT_RANGES);

        // ①か②のどちらかが、条件に当てはまる照合（$condition は生徒のクエリへの条件）
        $eitherStudent = fn (Builder $query, Closure $condition): Builder => $query->where(fn (Builder $w) => $w
            ->whereHas('student', $condition)
            ->orWhereHas('secondStudent', $condition));

        // 顔写真は、今の照合モデルの写真（照合に使われている写真）。画面に出すのは写真だけなので、特徴量の列は読まない
        $faces = fn (HasMany $q): HasMany => $q
            ->select(['id', 'student_id', 'image_path'])
            ->where('model_version', config('face.model_version'))
            ->whereNotNull('image_path')
            ->orderBy('id');
        /** @var Builder<MatchLog> $query */
        $query = MatchLog::query()
            ->where($isLookalike)
            ->with(['teacher', 'camera.classroom', 'student.faceSamples' => $faces, 'secondStudent.faceSamples' => $faces])
            // キーワード：①か②の名前・フリガナ・学籍番号
            ->when($q !== '', fn (Builder $w) => $eitherStudent($w, fn (Builder $s) => $s->where(fn (Builder $s) => $s
                ->whereRaw(Like::sql('name'), [Like::contains($q)])
                ->orWhereRaw(Like::sql('furigana'), [Like::contains($q)])
                ->orWhereRaw(Like::sql('student_number'), [Like::contains($q)]))))
            // 学科・学年・クラス：①か②の、その年度の在籍で絞り込む
            ->when($this->hasEnrollmentFilter($filters), fn (Builder $w) => $eitherStudent($w, fn (Builder $s) => $s
                ->whereHas('enrollments', $this->enrollmentCondition($year, $filters))))
            // 生徒：①か②がその生徒
            ->when($studentId > 0, fn (Builder $w) => $w->where(fn (Builder $w) => $w
                ->where('match_logs.student_id', $studentId)
                ->orWhere('match_logs.second_student_id', $studentId)));

        // 回数：同じ2人の組み合わせが、この一覧（high・low・all）に全部で何回出ているか
        if ($pairCount !== '') {
            $range = self::PAIR_COUNT_RANGES[$pairCount];
            $query->where($this->pairCount($isLookalike), '>=', $range['min']);
            if ($range['max'] !== null) {
                $query->where($this->pairCount($isLookalike), '<=', $range['max']);
            }
        }

        // 絞り込んだあとの、①の人数（表の上に出す。並び替え・ページ送りを付ける前に数える）
        $filteredStudents = (clone $query)->distinct()->count('match_logs.student_id');

        // 並び替え（何も指定がなければ、新しい順）
        [$sort, $direction] = $this->applySort($query, $request, [
            'created' => 'match_logs.created_at',
            // ①・②の名前は別のテーブルにあるので、サブクエリでフリガナを取り出す（②がいない照合は、昇順で先頭）
            'student' => Student::select('furigana')->whereColumn('students.id', 'match_logs.student_id'),
            'second' => Student::select('furigana')->whereColumn('students.id', 'match_logs.second_student_id'),
            'margin' => 'match_logs.margin',
            // 回数：この組み合わせの何回目か（重いので、この列で並び替えるときだけ計算する）
            'nth' => $request->query('sort') === 'nth' ? $this->pairCount($isLookalike, true) : 'match_logs.id',
        ], 'created', 'desc');

        $logs = $query
            ->orderByDesc('match_logs.created_at') // 同じ値どうしは新しい順（同じ時刻なら、あとに記録したほうが先）
            ->orderByDesc('match_logs.id')
            ->paginate(config()->integer('app.per_page'))
            ->withQueryString(); // ページ送り・並び替えのリンクにも、?similarity= や絞り込みの条件を付ける

        // 同じ2人の組み合わせが、この一覧に何回目に出たか（古い順に数える）と、全部で何回か
        //   1位と2位が入れ替わっても同じ組み合わせとして数える。2位の記録がない照合は、1位の生徒だけで数える（pair_key。MatchLog::pairKeyOf()）
        //   （絞り込みに関係なく、この一覧（high・low・all）の全部の照合で数える。pair_key の索引で、このページの組み合わせの分だけ読む）
        $keys = $logs->pluck('pair_key')->filter()->unique()->values();
        $nth = [];
        $totals = [];
        MatchLog::query()
            ->where($isLookalike)
            ->whereIn('pair_key', $keys)
            ->orderBy('created_at') // 古い順に数える
            ->orderBy('id')
            ->get(['id', 'pair_key'])
            ->each(function (MatchLog $log) use (&$nth, &$totals) {
                $key = (string) $log->pair_key;
                $totals[$key] = ($totals[$key] ?? 0) + 1;
                $nth[$log->id] = $totals[$key];
            });

        // 何か1つでも絞り込んでいるか（「クリア」の表示と、件数・0件のときの文に使う）
        $filtering = $q !== '' || $this->hasEnrollmentFilter($filters) || $studentId > 0 || $pairCount !== '';

        $data = [
            'logs' => $logs,
            'nth' => $nth,       // 照合ID => この2人の組み合わせの何回目か
            // 照合ID => この2人の組み合わせが全部で何回か
            'totals' => $logs->mapWithKeys(fn (MatchLog $log) => [$log->id => $totals[(string) $log->pair_key] ?? 0])->all(),
            'similarity' => $similarity,
            'counts' => $counts, // 'high' / 'low' => ['logs' => 件数, 'students' => 人数]
            // 絞り込んだあとの件数と、①の人数（表の上に出す）
            'filteredCounts' => ['logs' => $logs->total(), 'students' => $filteredStudents],
            'margin' => config('face.margin'),
            'threshold' => config('face.threshold'),
            ...compact('filtering', 'sort', 'direction'),
        ];

        // Ajax（並び替え・ページ送り）のときは、一覧の表の部分だけを返す
        if ($request->ajax()) {
            return response()->view('admin.faces.partials.lookalikes-list', $data)->header('Vary', 'X-Requested-With');
        }

        return response()
            ->view('admin.faces.lookalikes', $data + [
                'year' => $year,
                ...$this->enrollmentFilterOptions($year), // 学科・学年・クラスの選択肢
                // 生徒の選択肢：この一覧（high・low・all）に①か②で出てくる生徒（フリガナ順）
                'students' => Student::query()
                    ->where(fn ($w) => $w
                        ->whereIn('id', MatchLog::query()->where($isLookalike)->select('student_id'))
                        ->orWhereIn('id', MatchLog::query()->where($isLookalike)->whereNotNull('second_student_id')->select('second_student_id')))
                    ->orderBy('furigana')
                    ->get(['id', 'name', 'student_number']),
                'pairCountRanges' => self::PAIR_COUNT_RANGES,
                ...compact('q', 'filters', 'studentId', 'pairCount'),
            ])
            // 同じ URL で「ページ全体」と「表だけ」を返し分けるので、ブラウザのキャッシュで混ざらないようにする
            ->header('Vary', 'X-Requested-With');
    }

    // 同じ2人の組み合わせが、そっくり一覧（high・low・all）に何回出ているかを数えるサブクエリ
    //   $untilThis が true なら「この照合までに何回目か」（古い順。同じ時刻なら、先に記録したほうが先）
    //   組み合わせは pair_key で比べる（1位と2位が入れ替わっても同じ値。索引 match_logs_pair_key_index が使える）
    //   数える側の照合は pair という名前にする（外側の照合は match_logs）
    //   サブクエリを作る関数を返す（where(関数, '>=', 2) や orderBy(関数) に渡すと、Laravel がサブクエリにしてくれる）
    private function pairCount(Closure $isLookalike, bool $untilThis = false): Closure
    {
        return fn (QueryBuilder $pair) => $pair
            ->from('match_logs as pair')
            ->selectRaw('count(*)')
            ->whereColumn('pair.pair_key', 'match_logs.pair_key')
            ->where($isLookalike) // 列名にテーブル名を付けていないので、pair の列で数える
            ->when($untilThis, fn (QueryBuilder $p) => $p->where(fn (QueryBuilder $p) => $p
                ->whereColumn('pair.created_at', '<', 'match_logs.created_at')
                ->orWhere(fn (QueryBuilder $p) => $p
                    ->whereColumn('pair.created_at', 'match_logs.created_at')
                    ->whereColumn('pair.id', '<=', 'match_logs.id'))));
    }

    // admin/faces/register.blade.php（顔の登録画面）を表示
    public function create(Student $student): View
    {
        return view('admin.faces.register', compact('student'));
    }

    // クライアントから送信された複数の顔サンプルデータを保存
    //   写真は JPEG かを確かめて読み直し（EXIF などのメタデータを落とす）、暗号化してから置く（FaceImageStore）
    //   古い写真の行を消すのと新しい写真の行を作るのは、同じトランザクションでする（途中で失敗したら、古い写真が残る）
    //   古い写真のファイルは、確定したあとで消す。新しい写真のファイルは、失敗したら消す
    //   行は1枚ずつ消す・作る（FaceIndexObserver が動いて、照合の版が上がる。まとめて delete() すると動かない）
    //   入力のチェック（モデルのバージョン・枚数）は FaceSampleStoreRequest
    public function store(FaceSampleStoreRequest $request, Student $student, EmbeddingShape $shape): JsonResponse
    {
        $modelVersion = $request->safe()->string('model_version')->toString(); // 今の照合モデル（FaceSampleStoreRequest で確かめてある）

        // すべて検証してから保存する（特徴量の次元数は EmbeddingShape。config/face.php の min_dimension・max_dimension）
        $prepared = [];
        foreach ($request->samples() as $i => $sample) {
            $prepared[] = [
                'vector' => FaceVector::normalize($sample['embedding'], $shape, "samples.$i.embedding"),
                'jpeg' => $this->images->sanitizeDataUrl($sample['image'], "samples.$i.image"),
            ];
        }

        $paths = [];    // 新しく置いた写真のファイル（失敗したら消す）
        $oldPaths = []; // それまでの写真のファイル（確定したら消す）
        try {
            DB::transaction(function () use ($prepared, $student, $modelVersion, &$paths, &$oldPaths) {
                // 同じ生徒の登録が同時に2つ来ても、入れ替えが混ざらないように、生徒の行をロックする
                Student::query()->whereKey($student->id)->lockForUpdate()->first();

                // それまでの写真を消す（どのモデルの写真も全部）
                foreach ($student->faceSamples()->get(['id', 'student_id', 'image_path']) as $old) {
                    if ($old->image_path !== null) {
                        $oldPaths[] = $old->image_path;
                    }
                    $old->delete();
                }

                foreach ($prepared as $p) {
                    $path = $this->images->put($student->id, $p['jpeg']);
                    $paths[] = $path;

                    $student->faceSamples()->create([
                        'image_path' => $path,
                        'embedding' => $p['vector'],
                        'dimension' => count($p['vector']),
                        'model_version' => $modelVersion,
                    ]);
                }

                // 古い写真のファイルは、確定したあとで消す（失敗して巻き戻ったときに、写真だけが消えないように）
                DB::afterCommit(fn () => $this->images->delete($oldPaths));
            });
        } catch (\Throwable $e) {
            $this->images->delete($paths); // DB保存に失敗したら、新しく置いた画像を消す（古い写真はそのまま）
            throw $e;
        }

        // 登録が終わったら、生徒の詳細へ移る（送信は JavaScript なので、移る先の URL を返して、画面側で移る）
        $saved = count($prepared);
        session()->flash('status', "顔写真を{$saved}枚登録しました。");

        return response()->json([
            'saved' => $saved,
            'total' => $saved,
            'redirect' => route('admin.students.show', $student),
        ]);
    }

    // 顔写真画像を表示する（ログイン中の管理者だけが見られる。復号してから返す）
    public function image(FaceSample $faceSample): Response
    {
        $jpeg = $faceSample->image_path !== null ? $this->images->get($faceSample->image_path) : null;
        abort_if($jpeg === null, 404);

        return response($jpeg, 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    // 顔写真を1枚削除する
    //   行を消してから（照合の版も同じトランザクションで上がる）、確定したあとでファイルを消す。
    //   DB 側で失敗したときに、写真だけが消えた行が残らないように（生徒の削除と同じ順番）
    public function destroy(FaceSample $faceSample): RedirectResponse
    {
        $path = $faceSample->image_path;
        DB::transaction(function () use ($faceSample, $path): void {
            $faceSample->delete();
            if ($path !== null) {
                DB::afterCommit(fn () => $this->images->delete($path));
            }
        });

        return back()->with('status', '顔写真を1枚削除しました。');
    }

    // 集計した値（SQL の count・sum の結果。DB によって文字や数で返る）を int にする（なければ 0）
    private static function intOf(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
