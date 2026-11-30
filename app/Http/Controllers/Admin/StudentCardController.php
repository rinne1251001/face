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
        $cards = StudentCard::all();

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

    private function validated(Request $request, ?StudentCard $card = null): array
    {
        return $request->validate([
            'student_id' => ['nullable', 'exists:students,id'],
            'idm' => [
                'required',
                'string',
                'size:16',
                Rule::unique('student_cards', 'idm')->ignore($card),
            ],
            'is_active' => ['boolean'],
        ], [], [
            'student_id' => '生徒',
            'idm' => 'IDm',
            'is_active' => '有効かどうか',
        ]);
    }
}