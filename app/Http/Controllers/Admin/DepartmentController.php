<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\SortsList;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\DepartmentRequest;
use App\Models\AcademicYear;
use App\Models\Department;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

// 学科の一覧・追加・編集・削除（管理者のみ）
// 修業年限（何年で卒業するか）は学科ごとに決まり、年度更新の「卒業」の判定に使う
class DepartmentController extends Controller
{
    use SortsList; // applySort()

    // 一覧（学科名・修業年限・生徒数で並び替えできる。何も指定がなければ登録した順）
    public function index(Request $request): Response
    {
        $query = Department::query()
            ->withCount($this->studentsCount()); // 生徒数（今年度の在籍。$department->students_count で使える）と、在籍があるか（enrollments_count）

        [$sort, $direction] = $this->applySort($query, $request, [
            'id' => 'id',                  // 登録した順（見出しはない。何も指定がないときの並び順）
            'name' => 'name',
            'years' => 'years',
            'students' => 'students_count', // withCount で作った「生徒数」の列
        ], 'id');
        $departments = $query->orderBy('id')->get(); // 同じ値どうしは登録した順

        // Ajax（見出しを押した並び替え）のときは、一覧の表の部分だけを返す
        $view = $request->ajax() ? 'admin.departments.partials.list' : 'admin.departments.index';

        return response()
            ->view($view, [
                'year' => AcademicYear::currentOrNewest(), // 生徒数を数えた年度（見出しに出す）
                ...compact('departments', 'sort', 'direction'),
            ])
            // 同じ URL で「ページ全体」と「表だけ」を返し分けるので、ブラウザのキャッシュで混ざらないようにする
            ->header('Vary', 'X-Requested-With');
    }

    public function create(): View
    {
        return view('admin.departments.form', ['department' => new Department]);
    }

    // 入力のチェックは DepartmentRequest（修業年限は、在校生のいちばん上の学年より短くできない）
    public function store(DepartmentRequest $request): RedirectResponse
    {
        $department = Department::create($request->toAttributes());

        return redirect()->route('admin.departments.show', $department)->with('status', "「{$department->name}」を追加しました。");
    }

    public function show(Department $department): View
    {
        $department->loadCount($this->studentsCount());

        return view('admin.departments.show', [
            'department' => $department,
            'year' => AcademicYear::currentOrNewest(), // 生徒数を数えた年度
        ]);
    }

    public function edit(Department $department): View
    {
        return view('admin.departments.form', compact('department'));
    }

    public function update(DepartmentRequest $request, Department $department): RedirectResponse
    {
        $department->update($request->toAttributes());

        return redirect()->route('admin.departments.show', $department)->with('status', '保存しました。');
    }

    public function destroy(Department $department): RedirectResponse
    {
        // 生徒がいる学科（どこかの年度に在籍がある学科）は削除できない（データベースでも止めているが、わかりやすい文を出すため先に確かめる）
        if ($department->enrollments()->exists()) {
            return back()->with('error', "「{$department->name}」には在籍した生徒（卒業生も含む）がいるため削除できません。");
        }

        $department->delete();

        return redirect()->route('admin.departments.index')->with('status', '削除しました。');
    }

    // 生徒数（今年度この学科に在籍している生徒の人数。卒業生は数えない）と、どこかの年度に在籍があるか
    //   年度を指定しない画面は今年度だけを出す（ほかの一覧と同じ。今年度がなければ、いちばん新しい年度）
    //   削除できるかは、卒業生も含めて在籍があるかで決まる（destroy()）ので、enrollments_count も一緒に数える
    /** @return array<int|string, \Closure|string> */
    private function studentsCount(): array
    {
        $yearId = AcademicYear::currentOrNewest()?->id;

        return [
            // 生徒数：今年度（今年度がなければ、いちばん新しい年度）に在籍している生徒の数
            'enrollments as students_count' => fn (Builder $query) => $query
                ->where('academic_year_id', $yearId)
                ->select(DB::raw('count(distinct student_id)')),
            // どこかの年度に在籍がある（卒業生も含む）か。あれば削除できない（destroy() と同じ条件。削除ボタンを出すかに使う）
            'enrollments as enrollments_count',
        ];
    }
}
