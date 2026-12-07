<?php

namespace App\Http\Controllers\Admin;  // 例：Admin/FaceMatchController.phpなら「Admin」

// 必要なクラスや機能をインポートする
use App\Models\StudentCard;
use App\Models\Student;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

// クラス宣言
class StudentCardController extends Controller
{
    // 一覧画面
    public function index(): View
    {
        // student_cardsテーブルのデータをコレクション形式で一括取得
        $cards = StudentCard::query()
            ->paginate(config('app.per_page'));

        // resources/views/admin/cards/index.blade.phpのファイルを画面に表示
        return view('admin.cards.index', compact('cards'));
    }

    // 新規作成画面
    public function create(): View
    {
        $students = Student::all();

        return view('admin.cards.form', ['card' => new StudentCard(), 'students' => $students]);
    }

    // 新規作成保存処理
    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validated($request);

        StudentCard::create($validated);

        return redirect()->route('admin.cards.index')->with('status', '入校証を追加しました。');
    }

    // 詳細画面
    public function show(string $id): View
    {
        $card = StudentCard::findOrFail($id);

        return view('admin.cards.show', compact('card'));
    }

    // 編集画面
    public function update(Request $request, StudentCard $card): RedirectResponse
    {
        $card->update($this->validated($request, $card));

        return redirect()->route('admin.cards.index')->with('status', '入校証を更新しました。');
    }

    // 編集保存処理
    public function edit(string $id): View
    {
        $card = StudentCard::findOrFail($id);
        $students = Student::all();

        return view('admin.cards.form', compact('card', 'students'));
    }
    // 削除処理
    public function destroy(StudentCard $card): RedirectResponse
    {
        $card->delete();

        return redirect()->route('admin.cards.index');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?StudentCard $card = null): array
    {
        // IDm は、保存するときと同じ形（大文字の16進数。空白・コロン・ハイフンは除く）にそろえてからチェックする
        $request->merge(['idm' => StudentCard::normalizeIdm(is_string($request->input('idm')) ? $request->input('idm') : null)]);

        $data = $request->validate([
            // 生徒は空（まだ決まっていない）でもよい。選ぶなら、停止中でない生徒だけ（照合・登録の画面と同じ）
            'student_id' => ['nullable', 'integer', Rule::exists('students', 'id')->where('is_active', true)],
            'idm' => [
                'required',
                'string',
                'regex:'.StudentCard::IDM_PATTERN, // 16桁の16進数
                Rule::unique('student_cards', 'idm')->ignore($card),
            ],
        ], [
            'student_id.exists' => '停止中の生徒には、入校証を登録できません。',
            'idm.regex' => 'IDm は16桁の16進数（0〜9・A〜F）で入力してください。',
            'idm.unique' => 'この IDm の入校証は、既に登録されています。',
        ], [
            'student_id' => '生徒',
            'idm' => 'IDm',
        ]);

        // チェックボックスは、外すと送られてこないので、送られてこなければ「停止」にする
        $data['is_active'] = $request->boolean('is_active');

        return $data;
    }
}