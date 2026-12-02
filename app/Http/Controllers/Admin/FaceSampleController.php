<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FaceSample;
use App\Models\MatchLog;
use App\Models\Student;
use App\Services\FaceMatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

// 顔写真（サンプルデータ）の登録・画像の表示・削除（管理者のみ）
class FaceSampleController extends Controller
{
    public function __construct(private FaceMatcher $matcher) {}

    // 顔写真の一覧（生徒ごとに、顔写真・登録品質・特徴量・照合の成功率）。20人ずつ
    //   照合の対象（停止中でない）生徒を先に、学籍番号の順
    public function index(): View
    {
        $students = Student::query()
            ->with(['faceSamples' => fn ($q) => $q->orderBy('id')])
            ->orderByDesc('is_active')
            ->orderBy('student_number')
            ->paginate(20);

        // 照合の成功率：照合で「いちばん近い」と判定されたのがこの生徒だった回数と、そのうち本人と認められた（accepted）回数
        //   （先生の受付と、管理者の照合テスト（ログを取るとき）の記録。生徒IDごとに1回の SQL でまとめて数える）
        $logs = MatchLog::query()
            ->whereIn('student_id', $students->pluck('id'))
            ->selectRaw('student_id, count(*) as total, sum(case when accepted then 1 else 0 end) as accepted')
            ->groupBy('student_id')
            ->toBase() // 集計した行は MatchLog のモデルではないので、素の行として受け取る
            ->get()
            ->keyBy('student_id');

        return view('admin.faces.index', [
            'students' => $students,
            // 生徒ID => 登録品質（下の quality() を参照）
            'qualities' => $students->mapWithKeys(fn (Student $student) => [$student->id => $this->quality($student->faceSamples)])->all(),
            // 生徒ID => ['total' => 照合の回数, 'accepted' => 本人と認められた回数]
            'matchCounts' => $logs->map(fn ($row) => ['total' => (int) $row->total, 'accepted' => (int) $row->accepted])->all(),
            'modelVersion' => config('face.model_version'),
            'threshold' => config('face.threshold'),
        ]);
    }

    // そっくり一覧：照合で、1位の生徒と2位の生徒の類似度の差（margin）が規定値（config の face.margin）より小さかった照合
    //   ＝ 1位の生徒に似ているのに、ほかの生徒とも同じくらい似ていたため、本人と認められなかった照合（照合の判定と同じ「より小さい」）
    //   ふだんは、1位の類似度がしきい値（face.threshold）以上のものだけ（だれにも似ていない顔は、そっくりとは言えないので出さない）
    //   ?all=1 で、類似度が低いものも出す。新しい順に30件ずつ
    public function lookalikes(Request $request): View
    {
        $all = $request->boolean('all');
        // この一覧に出す照合の条件（一覧と、「何回目か」を数えるときの両方で使う）
        $isLookalike = fn ($query) => $query
            ->whereNotNull('student_id')                  // 生徒が削除された照合は出さない
            ->whereNotNull('margin')                      // 登録が1人だけだと、2位がいないので margin は null
            ->where('margin', '<', config('face.margin'))
            ->when(! $all, fn ($query) => $query->where('similarity', '>=', config('face.threshold')));

        $logs = MatchLog::query()
            ->where($isLookalike)
            ->with([
                'teacher',
                // 顔写真は、今の照合モデルの写真（照合に使われている写真）
                'student.faceSamples' => fn ($q) => $q->where('model_version', config('face.model_version'))->whereNotNull('image_path')->orderBy('id'),
            ])
            ->orderByDesc('created_at') // 新しい順（同じ時刻なら、あとに記録したほうが先）
            ->orderByDesc('id')
            ->paginate(30)
            ->withQueryString(); // ページ送りのリンクにも ?all= を付ける

        // 生徒ごとに、この一覧に出る照合の何回目か（古い順に数える）と、全部で何回か
        $nth = [];
        $totals = [];
        MatchLog::query()
            ->where($isLookalike)
            ->whereIn('student_id', $logs->pluck('student_id')->unique())
            ->orderBy('created_at') // 古い順に数える
            ->orderBy('id')
            ->get(['id', 'student_id'])
            ->each(function (MatchLog $log) use (&$nth, &$totals) {
                $totals[$log->student_id] = ($totals[$log->student_id] ?? 0) + 1;
                $nth[$log->id] = $totals[$log->student_id];
            });

        return view('admin.faces.lookalikes', [
            'logs' => $logs,
            'nth' => $nth,       // 照合ID => この生徒の何回目か
            'totals' => $totals, // 生徒ID => 全部で何回か
            'all' => $all,
            'studentsCount' => MatchLog::query()->where($isLookalike)->distinct()->count('student_id'), // 一覧に出る生徒の人数
            'margin' => config('face.margin'),
            'threshold' => config('face.threshold'),
        ]);
    }

    // 登録品質：登録した写真どうしが、照合で「同じ人」と認められるくらい似ているか
    //   写真ごとに、同じ生徒のほかの写真との類似度のうち一番高いものを出し、照合のしきい値（config の face.threshold）以上なら合格
    //   （照合と同じ考え方：照合では、生徒ごとに一番近い写真の類似度を使う）
    //   使うのは、今の照合モデルの写真だけ（古いモデルの写真は照合に使われないため）
    /**
     * @param  Collection<int, FaceSample>  $samples
     * @return array{level: string, label: string, passed: int, usable: int, scores: array<int, float>}
     *   level … none（今のモデルの写真がない）／few（1枚だけで判定できない）／good／fair／poor
     *   scores … 写真ID => 一番似ているほかの写真との類似度（一覧で、低い写真に印を付ける）
     */
    private function quality(Collection $samples): array
    {
        $usable = $samples->where('model_version', config('face.model_version'))->values();
        $result = ['passed' => 0, 'usable' => $usable->count(), 'scores' => []];

        if ($usable->count() < 2) {
            return $result + ($usable->isEmpty()
                ? ['level' => 'none', 'label' => '未登録']
                : ['level' => 'few', 'label' => '1枚だけ（2枚以上で判定）']);
        }

        // 写真ID => 特徴量（$sample->embedding は読むたびに JSON から作り直されて遅いので、先に1回だけ取り出す）
        $vectors = $usable->mapWithKeys(fn (FaceSample $sample) => [$sample->id => $sample->embedding])->all();

        foreach ($vectors as $id => $vector) {
            $best = null;
            foreach ($vectors as $otherId => $other) {
                if ($otherId === $id || count($other) !== count($vector)) {
                    continue;
                }
                // 登録した特徴量は長さ1にそろえてあるので、内積 = コサイン類似度
                $dot = 0.0;
                foreach ($vector as $i => $value) {
                    $dot += $value * $other[$i];
                }
                $best = max($best ?? $dot, $dot);
            }
            if ($best !== null) {
                $result['scores'][$id] = round($best, 3);
                $result['passed'] += $best >= config('face.threshold') ? 1 : 0;
            }
        }

        $level = match (true) {
            $result['passed'] === $usable->count() => 'good',
            $result['passed'] * 2 >= $usable->count() => 'fair',
            default => 'poor',
        };
        $label = ['good' => '良い', 'fair' => 'ふつう', 'poor' => '要再登録'][$level];

        return $result + ['level' => $level, 'label' => "{$label}（{$result['passed']}/{$usable->count()}枚）"];
    }

    // admin/faces/register.blade.php（顔の登録画面）を表示
    public function create(Student $student): View
    {
        return view('admin.faces.register', compact('student'));
    }

    // クライアントから送信された複数の顔サンプルデータを保存
    public function store(Request $request, Student $student): JsonResponse
    {
        $data = $request->validate([
            'model_version' => ['required', 'string', Rule::in([config('face.model_version')])],
            'samples' => ['required', 'array', 'min:1', 'max:'.config('face.max_samples_per_request')],
            'samples.*.embedding' => ['required', 'array'],
            'samples.*.image' => ['required', 'string', 'max:3000000'],
        ], ['model_version.in' => 'モデルのバージョンがサーバー設定と一致しません。']);

        // すべて検証してから保存する
        $prepared = [];
        foreach ($data['samples'] as $i => $sample) {
            $prepared[] = [
                'vector' => FaceMatcher::toUnitVector($sample['embedding'], "samples.$i.embedding"),
                'jpeg' => $this->decodeJpeg($sample['image'], "samples.$i.image"),
            ];
        }

        $paths = [];
        try {
            DB::transaction(function () use ($prepared, $student, $data, &$paths) {
                foreach ($prepared as $p) {
                    $path = "faces/{$student->id}/".Str::uuid().'.jpg';
                    Storage::disk('local')->put($path, $p['jpeg']);
                    $paths[] = $path;

                    $student->faceSamples()->create([
                        'image_path' => $path,
                        'embedding' => $p['vector'],
                        'dimension' => count($p['vector']),
                        'model_version' => $data['model_version'],
                    ]);
                }
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($paths); // DB保存に失敗したら画像も消す
            throw $e;
        }

        $this->matcher->flush();

        return response()->json([
            'saved' => count($prepared),
            'total' => $student->faceSamples()->count(),
        ]);
    }

    // 顔写真画像を表示する（ログイン中の管理者だけが見られる）
    public function image(FaceSample $faceSample): StreamedResponse
    {
        abort_unless($faceSample->image_path && Storage::disk('local')->exists($faceSample->image_path), 404);

        return Storage::disk('local')->response($faceSample->image_path, null, [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    // 顔写真を1枚削除する
    public function destroy(FaceSample $faceSample): RedirectResponse
    {
        if ($faceSample->image_path) {
            Storage::disk('local')->delete($faceSample->image_path);
        }
        $faceSample->delete();
        $this->matcher->flush();

        return back()->with('status', '顔写真を1枚削除しました。');
    }

    // Data URL 形式の画像を JPEG のバイナリに変換する（不正なデータはエラー）
    private function decodeJpeg(string $dataUrl, string $field): string
    {
        $prefix = 'data:image/jpeg;base64,';
        $binary = str_starts_with($dataUrl, $prefix)
            ? base64_decode(substr($dataUrl, strlen($prefix)), true)
            : false;

        if ($binary === false || @getimagesizefromstring($binary) === false) {
            throw ValidationException::withMessages([$field => '画像データが正しくありません。']);
        }

        return $binary;
    }
}