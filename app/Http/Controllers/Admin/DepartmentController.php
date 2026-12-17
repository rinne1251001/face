<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\SortsList;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Department;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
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
            ->withCount($this->studentsCount()); // 生徒数（卒業生も含む。$department->students_count で使える）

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
            ->view($view, compact('departments', 'sort', 'direction'))
            // 同じ URL で「ページ全体」と「表だけ」を返し分けるので、ブラウザのキャッシュで混ざらないようにする
            ->header('Vary', 'X-Requested-With');
    }

    public function create(): View
    {
        return view('admin.departments.form', ['department' => new Department]);
    }

    public function store(Request $request): RedirectResponse
    {
        $department = Department::create($this->validated($request));

        return redirect()->route('admin.departments.show', $department)->with('status', "「{$department->name}」を追加しました。");
    }

    public function show(Department $department): View
    {
        $department->loadCount($this->studentsCount());

        return view('admin.departments.show', compact('department'));
    }

    public function edit(Department $department): View
    {
        return view('admin.departments.form', compact('department'));
    }

    public function update(Request $request, Department $department): RedirectResponse
    {
        $department->update($this->validated($request, $department));

        return redirect()->route('admin.departments.show', $department)->with('status', '保存しました。');
    }

    public function destroy(Department $department): RedirectResponse
    {
        // 生徒がいる学科（どこかの年度に在籍がある学科）は削除できない（データベースでも止めているが、わかりやすい文を出すため先に確かめる）
        if ($department->enrollments()->exists()) {
            return back()->with('error', "「{$department->name}」には生徒がいるため削除できません。");
        }

        $department->delete();

        return redirect()->route('admin.departments.index')->with('status', '削除しました。');
    }

    // 生徒数（この学科に在籍したことのある生徒の人数。卒業生も含む）
    //   在籍は年度ごとに1件あるので、同じ生徒を何回も数えないように count(distinct student_id) で数える
    //   転科した生徒は、前の学科と今の学科の両方に数える
    /** @return array<string, \Closure> */
    private function studentsCount(): array
    {
        return ['enrollments as students_count' => fn ($query) => $query->select(DB::raw('count(distinct student_id)'))];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Department $department = null): array
    {
        // 修業年限は、この学科の在校生（今年度とこれからの年度の在籍）のいちばん上の学年より短くできない
        // （短くすると、その学年の生徒が年度更新のときに進級も卒業もできなくなるため）
        $minYears = 1;
        if ($department?->exists) {
            $minYears = max(1, (int) $department->enrollments()
                ->whereIn('academic_year_id', AcademicYear::query()->whereDate('end_date', '>=', today())->select('id'))
                ->max('grade'));
        }

        return $request->validate([
            'name' => ['required', 'string', 'max:50', Rule::unique('departments')->ignore($department)],
            'years' => ['required', 'integer', 'between:1,6', "min:{$minYears}"],
        ], [
            'years.min' => "在校生に{$minYears}年生がいるため、修業年限は{$minYears}年より短くできません。",
        ], [
            'name' => '学科名',
            'years' => '修業年限',
        ]);
    }
}