<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;  // 例：Admin/FaceMatchController.phpなら「Admin」

// 必要なクラスや機能をインポートする
use App\Http\Controllers\Concerns\FiltersByEnrollment;
use App\Http\Controllers\Concerns\SortsList;
use App\Http\Controllers\Concerns\UsesAcademicYear;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Student;
use App\Models\StudentCard;
use App\Support\Like;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

// クラス宣言
class StudentCardController extends Controller
{
    use FiltersByEnrollment; // enrollmentFilters() など（学科・学年・クラスでの絞り込み）
    use SortsList; // applySort()
    use UsesAcademicYear; // yearOrFail()

    // 有効かどうかでの絞り込みの選択肢（URL の ?active= の値 => 表示）
    private const ACTIVE_FILTERS = [
        'yes' => '有効',
        'no' => '停止中',
    ];

    // 一覧画面（検索・学科・学年・クラス・生徒・有効かどうかでの絞り込み・並び替え）
    //   学科・学年・クラス・生徒は、今年度（?year= があればその年度）の在籍で絞り込む
    public function index(Request $request): Response|RedirectResponse
    {
        if (! AcademicYear::query()->exists()) {
            return redirect()->route('admin.years.index')->with('status', '先に「年度更新」から年度を登録してください。');
        }
        $year = $this->yearOrFail($request);

        // 検索の文字（文字以外が送られてきたときは絞り込まない）
        $input = $request->query('q');
        $q = is_string($input) ? trim($input) : '';
        $filters = $this->enrollmentFilters($request); // 学科・学年・クラス
        // 生徒：'none' なら持ち主のいない入校証だけ。数字ならその生徒の入校証。どちらでもなければ 0（すべて）
        $studentId = $request->query('student_id') === 'none' ? 'none' : $request->integer('student_id');
        // 有効かどうか：ACTIVE_FILTERS のキーだけ受け付ける
        $active = $request->query('active');
        if (! is_string($active) || ! array_key_exists($active, self::ACTIVE_FILTERS)) {
            $active = '';
        }

        $query = StudentCard::query()
            ->with('student') // 生徒の名前も一緒に読み込む（1枚ごとに SQL が増えないように）
            // キーワード：持ち主の名前・フリガナ・学籍番号、IDm（IDm は大文字で保存しているので、大文字にして探す）
            ->when($q !== '', fn ($w) => $w->where(fn ($w) => $w
                ->whereHas('student', fn ($s) => $s
                    ->whereRaw(Like::sql('name'), [Like::contains($q)])
                    ->orWhereRaw(Like::sql('furigana'), [Like::contains($q)])
                    ->orWhereRaw(Like::sql('student_number'), [Like::contains($q)]))
                ->orWhereRaw(Like::sql('idm'), [Like::contains(mb_strtoupper($q))])))
            // 学科・学年・クラス：持ち主の、その年度の在籍で絞り込む
            ->when($this->hasEnrollmentFilter($filters), fn ($w) => $w->whereHas('student.enrollments', $this->enrollmentCondition($year, $filters)))
            ->when($studentId === 'none', fn ($w) => $w->whereNull('student_id'))
            ->when(is_int($studentId) && $studentId > 0, fn ($w) => $w->where('student_id', $studentId))
            ->when($active !== '', fn ($w) => $w->where('is_active', $active === 'yes'));

        // 並び替え（何も指定がなければ、生徒の名前（フリガナ）の順）
        [$sort, $direction] = $this->applySort($query, $request, [
            // 生徒の名前は別のテーブルにあるので、サブクエリで取り出す（持ち主がいない入校証は、昇順で先頭）
            'student' => Student::select('furigana')->whereColumn('students.id', 'student_cards.student_id'),
            'idm' => 'idm',
            'active' => 'is_active',
        ], 'student');

        $cards = $query
            ->orderBy('idm') // 同じ値どうしは IDm の順
            ->paginate(config('app.per_page'))
            ->withQueryString(); // ページ送り・並び替えのリンクにも、検索・絞り込みの条件を付ける

        // 何か1つでも絞り込んでいるか（「クリア」の表示と、0件のときの文に使う）
        $filtering = $q !== '' || $this->hasEnrollmentFilter($filters) || $studentId !== 0 || $active !== '';

        // Ajax（並び替え・ページ送り）のときは、一覧の表の部分だけを返す
        if ($request->ajax()) {
            return response()
                ->view('admin.cards.partials.list', compact('cards', 'filtering', 'sort', 'direction'))
                ->header('Vary', 'X-Requested-With');
        }

        return response()
            ->view('admin.cards.index', [
                'year' => $year,
                'cards' => $cards,
                ...$this->enrollmentFilterOptions($year), // 学科・学年・クラスの選択肢
                // 生徒の選択肢：その年度に在籍している生徒（学科・学年・クラスを選んでいたら、その生徒だけ。フリガナ順）
                'students' => Student::query()
                    ->whereHas('enrollments', $this->enrollmentCondition($year, $filters))
                    ->orderBy('furigana')
                    ->get(['id', 'name', 'student_number']),
                'activeFilters' => self::ACTIVE_FILTERS,
                ...compact('q', 'filters', 'studentId', 'active', 'filtering', 'sort', 'direction'),
            ])
            // 同じ URL で「ページ全体」と「表だけ」を返し分けるので、ブラウザのキャッシュで混ざらないようにする
            ->header('Vary', 'X-Requested-With');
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

        $card = StudentCard::create($validated);

        return redirect()->route('admin.cards.show', $card)->with('status', '入校証を追加しました。');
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

        return redirect()->route('admin.cards.show', $card)->with('status', '入校証を更新しました。');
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