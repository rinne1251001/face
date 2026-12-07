<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FaceSample;
use App\Models\MatchLog;
use App\Models\Student;
use App\Services\Face\FaceQuality;
use App\Services\Face\FaceVector;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
    public function __construct(private FaceQuality $quality) {}

    // 顔写真の一覧（生徒ごとに、顔写真・登録品質・特徴量・照合の成功率）。20人ずつ
    //   照合の対象（停止中でない）生徒を先に、学籍番号の順
    public function index(): View
    {
        $students = Student::query()
            ->with(['faceSamples' => fn ($q) => $q->orderBy('id')])
            ->orderByDesc('is_active')
            ->orderBy('student_number')
            ->paginate(config('app.per_page'));

        // 照合の成功率：照合ログの生徒がこの生徒だった回数と、そのうち本人と認められた（accepted）回数
        //   入校証ありの照合は入校証の持ち主、入校証なしの照合はいちばん近かった生徒の記録になる
        //   （先生の受付・教室のカメラ・管理者の照合テスト（ログを取るとき）の記録。生徒IDごとに1回の SQL でまとめて数える）
        $logs = MatchLog::query()
            ->whereIn('student_id', $students->pluck('id'))
            ->where('spoof', false) // なりすましで断った照合は数えない（写真の登録の良し悪しとは関係ない）
            ->selectRaw('student_id, count(*) as total, sum(case when accepted then 1 else 0 end) as accepted')
            ->groupBy('student_id')
            ->toBase() // 集計した行は MatchLog のモデルではないので、素の行として受け取る
            ->get()
            ->keyBy('student_id');

        return view('admin.faces.index', [
            'students' => $students,
            // 生徒ID => 登録品質（FaceQuality::of() を参照）
            'qualities' => $students->mapWithKeys(fn (Student $student) => [$student->id => $this->quality->of($student->faceSamples)])->all(),
            // 生徒ID => ['total' => 照合の回数, 'accepted' => 本人と認められた回数]
            'matchCounts' => $logs->map(fn ($row) => ['total' => (int) $row->total, 'accepted' => (int) $row->accepted])->all(),
            'modelVersion' => config('face.model_version'),
            'threshold' => config('face.threshold'),
        ]);
    }

    // そっくり一覧（本人と認められなかった照合）
    //   ?similarity=high（ふだん）… 1位の類似度がしきい値（face.threshold）以上で、1位と2位の類似度の差（margin）が
    //                               規定値（face.margin）より小さかった照合（＝そっくりな生徒がいて認められなかった照合）
    //   ?similarity=low … 1位の類似度がしきい値より低かった照合すべて（だれにも似ていない顔。margin は問わない）
    //   新しい順に30件ずつ
    public function lookalikes(Request $request): View
    {
        $similarity = $request->query('similarity') === 'low' ? 'low' : 'high';
        // 選択肢ごとの、一覧に出す照合の条件（一覧・件数・「何回目か」を数えるときに使う）
        //   生徒が削除された照合（と、顔がだれも登録されていないときの照合）は、どちらにも出さない
        $conditions = [
            // そっくり：類似度はしきい値以上なのに、2位との差が小さかった（登録が1人だけだと2位がいないので margin は null）
            'high' => fn ($query) => $query
                ->whereNotNull('student_id')
                ->where('similarity', '>=', config('face.threshold'))
                ->whereNotNull('margin')
                ->where('margin', '<', config('face.margin')),
            // だれにも似ていない：類似度がしきい値より低かった照合すべて（margin は問わない）
            'low' => fn ($query) => $query
                ->whereNotNull('student_id')
                ->where('similarity', '<', config('face.threshold')),
        ];
        $isLookalike = $conditions[$similarity];

        // 選択肢ごとの件数と人数（いちばん近かった生徒①の人数）。選んでいないほうの件数も、選択肢に表示する
        $counts = [];
        foreach ($conditions as $key => $condition) {
            $row = MatchLog::query()->where($condition)->toBase()
                ->selectRaw('count(*) as logs, count(distinct student_id) as students')
                ->first();
            $counts[$key] = ['logs' => (int) ($row->logs ?? 0), 'students' => (int) ($row->students ?? 0)];
        }

        // 顔写真は、今の照合モデルの写真（照合に使われている写真）
        $faces = fn ($q) => $q->where('model_version', config('face.model_version'))->whereNotNull('image_path')->orderBy('id');
        $logs = MatchLog::query()
            ->where($isLookalike)
            ->with(['teacher', 'camera.classroom', 'student.faceSamples' => $faces, 'secondStudent.faceSamples' => $faces])
            ->orderByDesc('created_at') // 新しい順（同じ時刻なら、あとに記録したほうが先）
            ->orderByDesc('id')
            ->paginate(config('app.per_page'))
            ->withQueryString(); // ページ送りのリンクにも ?similarity= を付ける

        // 同じ2人の組み合わせが、この一覧に何回目に出たか（古い順に数える）と、全部で何回か
        //   1位と2位が入れ替わっても同じ組み合わせとして数える。2位の記録がない照合は、1位の生徒だけで数える
        $pairKey = fn ($first, $second) => $second === null ? "{$first}-" : min($first, $second).'-'.max($first, $second);
        $ids = $logs->pluck('student_id')->merge($logs->pluck('second_student_id'))->filter()->unique()->values();
        $nth = [];
        $totals = [];
        MatchLog::query()
            ->where($isLookalike)
            ->where(fn ($q) => $q->whereIn('student_id', $ids)->orWhereIn('second_student_id', $ids))
            ->orderBy('created_at') // 古い順に数える
            ->orderBy('id')
            ->get(['id', 'student_id', 'second_student_id'])
            ->each(function (MatchLog $log) use (&$nth, &$totals, $pairKey) {
                $key = $pairKey($log->student_id, $log->second_student_id);
                $totals[$key] = ($totals[$key] ?? 0) + 1;
                $nth[$log->id] = $totals[$key];
            });

        return view('admin.faces.lookalikes', [
            'logs' => $logs,
            'nth' => $nth,       // 照合ID => この2人の組み合わせの何回目か
            // 照合ID => この2人の組み合わせが全部で何回か
            'totals' => $logs->mapWithKeys(fn (MatchLog $log) => [$log->id => $totals[$pairKey($log->student_id, $log->second_student_id)] ?? 0])->all(),
            'similarity' => $similarity,
            'counts' => $counts, // 'high' / 'low' => ['logs' => 件数, 'students' => 人数]
            'margin' => config('face.margin'),
            'threshold' => config('face.threshold'),
        ]);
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
                'vector' => FaceVector::normalize($sample['embedding'], "samples.$i.embedding"),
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
        // 照合の索引（FaceIndex）は、FaceSample の observer が版を上げるので、ここで消すものはない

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
        $faceSample->delete(); // 照合の索引（FaceIndex）は、observer が版を上げる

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