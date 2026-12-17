<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\ShowsWeekCalendar;
use App\Http\Controllers\Concerns\SortsList;
use App\Http\Controllers\Controller;
use App\Models\Camera;
use App\Models\Classroom;
use App\Services\ClassroomLessons;
use App\Services\LessonPlaces;
use App\Services\WeekTimetable;
use App\Support\Like;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CameraController extends Controller
{
    use ShowsWeekCalendar; // calendarWeek()（カレンダーの表示する週）
    use SortsList; // applySort()

    // ログインできるかでの絞り込みの選択肢（URL の ?login= の値 => 表示）
    private const LOGIN_FILTERS = [
        'yes' => 'ログインできる',
        'no' => 'ログイン不可',
    ];

    // 一覧画面（検索・階・ログインできるかでの絞り込み・並び替え）
    public function index(Request $request): Response
    {
        // 検索の文字（文字以外が送られてきたときは絞り込まない）
        $input = $request->query('q');
        $q = is_string($input) ? trim($input) : '';
        // 階の選択肢：カメラがある教室の階だけ（例：[1 => '1階', 4 => '4階']）
        $floors = Classroom::whereHas('camera')->orderBy('floor')->get()
            ->mapWithKeys(fn (Classroom $classroom) => [$classroom->floor => $classroom->floor_label])
            ->all();
        // 階：選択肢にある階だけ受け付ける（地下1階は -1）。それ以外は null（すべて）
        $input = $request->query('floor');
        $floor = is_string($input) && is_numeric($input) && array_key_exists((int) $input, $floors) ? (int) $input : null;
        // ログインできるか：LOGIN_FILTERS のキーだけ受け付ける
        $login = $request->query('login');
        if (! is_string($login) || ! array_key_exists($login, self::LOGIN_FILTERS)) {
            $login = '';
        }

        $query = Camera::query()
            ->with('classroom') // 教室名も一緒に読み込む（1台ごとに SQL が増えないように）
            // キーワード：教室名・ログインID
            ->when($q !== '', fn ($w) => $w->where(fn ($w) => $w
                ->whereHas('classroom', fn ($c) => $c->whereRaw(Like::sql('name'), [Like::contains($q)]))
                ->orWhereRaw(Like::sql('login_id'), [Like::contains($q)])))
            ->when($floor !== null, fn ($w) => $w->whereHas('classroom', fn ($c) => $c->where('floor', $floor)))
            ->when($login !== '', fn ($w) => $w->where('can_login', $login === 'yes'));

        // 並び替え（何も指定がなければ教室名の順）
        [$sort, $direction] = $this->applySort($query, $request, [
            // 教室名は別のテーブルにあるので、サブクエリで取り出して並び替える
            'classroom' => Classroom::select('name')->whereColumn('classrooms.id', 'cameras.classroom_id'),
            'login_id' => 'login_id',
            'can_login' => 'can_login',
        ], 'classroom');
        $cameras = $query
            ->orderBy('id') // 同じ値どうしは登録した順
            ->paginate(config('app.per_page'))
            ->withQueryString();

        // 何か1つでも絞り込んでいるか（「クリア」の表示と、0件のときの文に使う）
        $filtering = $q !== '' || $floor !== null || $login !== '';

        // Ajax（見出しを押した並び替え）のときは、一覧の表の部分だけを返す
        $view = $request->ajax() ? 'admin.cameras.partials.list' : 'admin.cameras.index';

        return response()
            ->view($view, [
                'cameras' => $cameras,
                'floors' => $floors,
                'loginFilters' => self::LOGIN_FILTERS,
                ...compact('q', 'floor', 'login', 'filtering', 'sort', 'direction'),
            ])
            // 同じ URL で「ページ全体」と「表だけ」を返し分けるので、ブラウザのキャッシュで混ざらないようにする
            ->header('Vary', 'X-Requested-With');
    }

    // 新規作成画面
    public function create(): View
    {
        // まだカメラがない教室だけ（1つの教室に1台）
        $rooms = Classroom::doesntHave('camera')->orderBy('name')->get();
        // 新しいカメラは、最初から「ログインできる」にチェックを入れておく
        return view('admin.cameras.form', ['camera' => new Camera(['can_login' => true]), 'rooms' => $rooms]);
    }

    // 新規作成保存処理
    public function store(Request $request): RedirectResponse
    {
        $camera = Camera::create($this->validated($request));

        return redirect()->route('admin.cameras.show', $camera);
    }

    // 詳細画面
    // カメラの詳細と、カメラのある教室で行う授業の1週間のカレンダー（このカメラが受け付ける授業。?date= でその日の週）
    public function show(Request $request, Camera $camera, WeekTimetable $timetable, ClassroomLessons $lessons, LessonPlaces $places): View
    {
        $classroom = $camera->classroom;
        $calendar = $this->calendarWeek($request); // 表示する週（教室は年度によらないので、範囲は制限しない）

        return view('admin.cameras.show', [
            'camera' => $camera,
            'classroom' => $classroom,
            // 授業名の下には、その日この教室を担当する先生を出す（LessonPlaces::teachersIn()）
            'week' => $timetable->buildForClassroom($calendar['monday'], $camera->classroom_id, $lessons, $places->teachersIn($camera->classroom_id)),
            ...$calendar,
        ]);
    }

    // 編集画面
    public function edit(Camera $camera): View
    {
        // カメラがない教室と、このカメラの今の教室
        $rooms = Classroom::doesntHave('camera')
            ->orWhere('id', $camera->classroom_id)
            ->orderBy('name')
            ->get();
        return view('admin.cameras.form', compact('camera', 'rooms'));
    }

    // 編集保存処理
    public function update(Request $request, Camera $camera): RedirectResponse
    {
        // store と同じ validated() を利用（パスワード空欄時は更新しない）
        $camera->update($this->validated($request, $camera));

        return redirect()->route('admin.cameras.show', $camera);
    }

    // 削除処理
    public function destroy(Camera $camera): RedirectResponse
    {
        $camera->delete();

        return redirect()->route('admin.cameras.index');
    }

    // バリデーション処理
    /** @return array<string, mixed> */
    private function validated(Request $request, ?Camera $camera = null): array // Camara → Camera に修正
    {
        $data = $request->validate([
            // 1つの教室に1台（編集のときは、このカメラ自身を除いて確かめる）
            'classroom_id' => ['required', 'exists:classrooms,id', Rule::unique('cameras', 'classroom_id')->ignore($camera)],
            // ログインID：必須（編集画面にも今のIDが入っている）。半角の英数字・ハイフン・アンダーバーだけ。ほかのカメラと重ならない
            'login_id'     => ['required', 'string', 'min:5', 'max:50', 'alpha_dash:ascii', Rule::unique('cameras', 'login_id')->ignore($camera)],
            // 確認欄（password_confirmation）と同じでなければ断る（打ち間違えたまま保存しないように）
            'password'     => [$camera ? 'nullable' : 'required', 'string', 'min:8', 'max:100', 'confirmed'],
        ], [
            'password.confirmed' => 'パスワードと、確認のためのパスワードが一致しません。',
            'classroom_id.unique' => 'この教室には、もうカメラがあります。',
            'login_id.unique' => 'このログインIDは、ほかのカメラで使われています。',
        ], [
            'classroom_id' => '教室名',
            'login_id'     => 'ログインID',
            'password'     => 'パスワード',
        ]);

        if (blank($data['password'] ?? null)) {
            unset($data['password']);
        }

        // ログインできるか（チェックを外すと送られてこないので false。ログイン中のカメラも、次の操作でログアウトになる）
        $data['can_login'] = $request->boolean('can_login');

        return $data; // [$data] ではなく $data をそのまま返す
    }
}