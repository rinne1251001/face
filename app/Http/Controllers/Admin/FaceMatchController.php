<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MatchLog;
use App\Models\Student;
use App\Services\Face\FaceIndex;
use App\Services\Face\FaceVector;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

// 照合テスト（管理者がしきい値を調整するための画面。出席は記録しない）
//   照合は、全校で探す FaceIndex::identify()（平均ベクトルで上位5人に絞ってから写真と比べる）
//   受付の「顔認証のみ」は、授業の候補（受講者とそのそっくりさん）の中だけで、同じ2段の比べ方をする（identifyAmong()）
//   なので、ここでの結果が、そのまま受付での結果になる
class FaceMatchController extends Controller
{
    public function show(Request $request): View
    {
        return view('admin.faces.match', [
            'logEnabled' => $request->session()->get('match_log_enabled', true), // 最初は「ログを取る」
        ]);
    }

    public function match(Request $request, FaceIndex $faceIndex): JsonResponse
    {
        $request->validate([
            'model_version' => ['required', 'string', Rule::in([config('face.model_version')])],
            'embedding' => ['required', 'array'],
            // なりすまし対策の値（カメラで照合したときだけ送られてくる。画像ファイルのときは null）
            'real' => ['nullable', 'numeric', 'between:0,1'],
            'live' => ['nullable', 'numeric', 'between:0,1'],
        ], ['model_version.in' => 'モデルのバージョンがサーバー設定と一致しません。']);

        $query = FaceVector::normalize($request->input('embedding'));
        $result = $faceIndex->identify($query);

        // 照合の記録（しきい値の調整に使う）。管理者のテストなので teacher_id・camera_id は入れない
        // 画面で「ログを取らない」にしているときは記録しない
        if ($request->session()->get('match_log_enabled', true)) {
            MatchLog::create($result->toLogAttributes() + [
                'real_score' => $request->filled('real') ? $request->float('real') : null,
                'live_score' => $request->filled('live') ? $request->float('live') : null,
                'model_version' => $request->string('model_version')->toString(),
                'teacher_id' => null,
            ]);
        }

        // 候補の生徒（クラスは今年度の在籍から引く）
        $students = Student::with('currentEnrollment.schoolClass')
            ->whereKey(array_column($result->candidates, 'student_id'))
            ->get()
            ->keyBy('id');

        return response()->json([
            'accepted' => $result->accepted,
            'student' => $result->accepted ? self::summary($students->get($result->bestStudentId)) : null,
            'similarity' => $result->similarity,
            'margin' => $result->margin,
            'threshold' => config('face.threshold'),
            'candidates' => array_map(static fn (array $candidate): array => [
                'student' => self::summary($students->get($candidate['student_id'])),
                'similarity' => $candidate['similarity'],
            ], $result->candidates),
        ]);
    }

    // 照合ログの表の中身（新しい順に30件）。画面の JavaScript から読み込む
    public function logs(): View
    {
        $logs = MatchLog::with('student') // 生徒は MatchLog の student() リレーションで一緒に読み込む
            ->latest('id')
            ->limit(30)
            ->get();

        return view('admin.faces.match-logs', compact('logs'));
    }

    // 「ログを取る／取らない」を切り替える（ログインしている間だけ覚えておく）
    public function toggleLog(Request $request): RedirectResponse
    {
        $enabled = ! $request->session()->get('match_log_enabled', true);
        $request->session()->put('match_log_enabled', $enabled);

        return redirect()->route('admin.face.match.show')
            ->with('status', $enabled ? '照合ログを取るようにしました。' : '照合ログを取らないようにしました。');
    }

    /**
     * 照合テストの画面に返す生徒の情報（特徴量などは含めない。受付の画面と違い、学籍番号も出す）
     *
     * @return array{id: int, name: string, student_number: string, class_name: string|null}|null
     */
    private static function summary(?Student $student): ?array
    {
        if ($student === null) {
            return null;
        }

        return [
            'id' => $student->id,
            'name' => $student->name,
            'student_number' => $student->student_number,
            'class_name' => $student->currentEnrollment?->schoolClass?->name, // 今年度のクラス（クラスが未定、または今年度に在籍していなければ null）
        ];
    }
}