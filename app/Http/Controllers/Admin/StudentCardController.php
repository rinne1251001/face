<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;  // 例：Admin/FaceMatchController.phpなら「Admin」

// 必要なクラスや機能をインポートする
use App\Http\Controllers\Concerns\FiltersByEnrollment;
use App\Http\Controllers\Concerns\ReadsSearchTerm;
use App\Http\Controllers\Concerns\SortsList;
use App\Http\Controllers\Concerns\UsesAcademicYear;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StudentCardRequest;
use App\Models\AcademicYear;
use App\Models\Student;
use App\Models\StudentCard;
use App\Support\Like;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

// クラス宣言
class StudentCardController extends Controller
{
    use FiltersByEnrollment; // enrollmentFilters() など（学科・学年・クラスでの絞り込み）
    use ReadsSearchTerm; // searchTerm()（検索の文字は URL に出さない）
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

        // 検索の文字（URL には出さない。ReadsSearchTerm）
        $q = $this->searchTerm($request, 'cards');
        $idm = preg_match(StudentCard::IDM_PATTERN, (string) StudentCard::normalizeIdm($q)) === 1 ? StudentCard::normalizeIdm($q) : null;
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
            // キーワード：持ち主の名前・フリガナ・学籍番号、IDm（IDm は暗号化して保存しているので、16桁すべてを入れたときだけ探せる）
            ->when($q !== '', fn ($w) => $w->where(fn ($w) => $w
                ->whereHas('student', fn ($s) => $s
                    ->whereRaw(Like::sql('name'), [Like::contains($q)])
                    ->orWhereRaw(Like::sql('furigana'), [Like::contains($q)])
                    ->orWhereRaw(Like::sql('student_number'), [Like::contains($q)]))
                ->when($idm !== null, fn ($w) => $w->orWhere(fn ($w) => $w->forIdm((string) $idm)))))
            // 年度：持ち主がその年度に在籍している入校証だけ（?year= がなければ今年度。卒業生の入校証は、その年度を選ぶと見える）
            //   持ち主のいない入校証は、どの年度にも出す（年度に関係なく、だれかに紐づけるのを待っているため）
            //   学科・学年・クラスを選んでいたら、持ち主の、その年度の在籍で絞り込む（持ち主のいない入校証は出さない）
            ->where(fn ($w) => $w
                ->whereHas('student.enrollments', $this->enrollmentCondition($year, $filters))
                ->when(! $this->hasEnrollmentFilter($filters), fn ($w) => $w->orWhereNull('student_id')))
            ->when($studentId === 'none', fn ($w) => $w->whereNull('student_id'))
            ->when(is_int($studentId) && $studentId > 0, fn ($w) => $w->where('student_id', $studentId))
            ->when($active !== '', fn ($w) => $w->where('is_active', $active === 'yes'));

        // 並び替え（何も指定がなければ、生徒の名前（フリガナ）の順）
        [$sort, $direction] = $this->applySort($query, $request, [
            // 生徒の名前は別のテーブルにあるので、サブクエリで取り出す（持ち主がいない入校証は、昇順で先頭）
            'student' => Student::select('furigana')->whereColumn('students.id', 'student_cards.student_id'),
            'active' => 'is_active',
        ], 'student');

        $cards = $query
            ->orderBy('id') // 同じ値どうしは登録した順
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

    // 新規作成画面（持ち主に選べるのは、停止中でない生徒だけ。selectableStudents()）
    public function create(): View
    {
        return view('admin.cards.form', ['card' => new StudentCard, 'students' => $this->selectableStudents()]);
    }

    // 新規作成保存処理
    // 入力のチェック（IDm は大文字の16進数にそろえてから）は StudentCardRequest
    public function store(StudentCardRequest $request): RedirectResponse
    {
        $card = StudentCard::create($request->toAttributes());

        return redirect()->route('admin.cards.show', $card)->with('status', '入校証を追加しました。');
    }

    // 詳細画面
    public function show(string $id): View
    {
        $card = StudentCard::findOrFail($id);

        return view('admin.cards.show', compact('card'));
    }

    // 編集画面
    public function update(StudentCardRequest $request, StudentCard $card): RedirectResponse
    {
        $card->update($request->toAttributes());

        return redirect()->route('admin.cards.show', $card)->with('status', '入校証を更新しました。');
    }

    // 編集保存処理（持ち主に選べるのは、停止中でない生徒と、今の持ち主。selectableStudents()）
    public function edit(string $id): View
    {
        $card = StudentCard::findOrFail($id);
        $students = $this->selectableStudents($card);

        return view('admin.cards.form', compact('card', 'students'));
    }

    // 削除処理
    public function destroy(StudentCard $card): RedirectResponse
    {
        // タッチの記録がある入校証は削除しない（だれが・いつタッチしたかの記録を残すため）
        //   データベースでも card_reads.student_card_id を restrictOnDelete にしてあるので、ここを通らない削除も断られる
        //   なくした・使わなくなった入校証は「有効かどうか」を外す。タッチの記録は保持期間を過ぎると消えるので、そのあとなら削除できる
        // 行をロックしてから調べて、同じトランザクションで消す
        //   （記録を書く側は、外部キーの確認でこの行のロックを待つ。調べたあと・消す前に、新しい記録が入ることはない）
        $deleted = DB::transaction(static function () use ($card): bool {
            StudentCard::query()->whereKey($card->id)->lockForUpdate()->firstOrFail(['id']);
            if ($card->reads()->exists()) {
                return false;
            }
            $card->delete();

            return true;
        });
        if (! $deleted) {
            $days = config()->integer('school.retention.card_reads_days', 90);

            return back()->with('error', "この入校証には、タッチの記録があるため削除できません。使わないようにするには、編集画面の「有効かどうか」のチェックを外してください（タッチの記録は{$days}日で消えるので、そのあとは削除できます）。");
        }

        return redirect()->route('admin.cards.index')->with('status', '入校証を削除しました。');
    }

    /**
     * 入校証の持ち主に選べる生徒（フォームの選択肢。名前のフリガナの順）
     *   停止中の生徒（卒業・退学した生徒は、年度更新で停止中になる）は出さない（保存しても StudentCardRequest で断られるため）
     *   編集のときは、今の持ち主が停止中でも選択肢に残す（持ち主を変えずに、IDm や有効かどうかだけを直せるように。
     *   選択肢にないと、ほかの生徒が選ばれた状態で開いてしまう。StudentCardRequest も、今の持ち主のままなら受け付ける）
     *
     * @return Collection<int, Student>
     */
    private function selectableStudents(?StudentCard $card = null): Collection
    {
        $ownerId = $card?->student_id;

        return Student::query()
            ->where(fn ($query) => $query
                ->where('is_active', true)
                ->when($ownerId !== null, fn ($query) => $query->orWhere('id', $ownerId)))
            ->orderBy('furigana')
            ->orderBy('id')
            ->get(['id', 'name', 'is_active']);
    }
}
