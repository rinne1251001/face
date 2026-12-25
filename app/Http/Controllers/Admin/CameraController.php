<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\ShowsWeekCalendar;
use App\Http\Controllers\Concerns\SortsList;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CameraRequest;
use App\Http\Requests\DateQueryRequest;
use App\Models\Camera;
use App\Models\Classroom;
use App\Services\ClassroomLessons;
use App\Services\LessonPlaces;
use App\Services\WeekTimetable;
use App\Support\Like;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Psr\Clock\ClockInterface;

class CameraController extends Controller
{
    use ShowsWeekCalendar; // calendarWeek()（カレンダーの表示する週）
    use SortsList; // applySort()

    public function __construct(
        protected readonly ClockInterface $clock, // いまの時刻（カレンダーの「今週」。テストでは、固定した時計を結びつけられる）
    ) {}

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
            'last_seen' => 'last_seen_at', // 昇順なら、通信が途絶えて長いカメラから
        ], 'classroom');
        $cameras = $query
            ->orderBy('id') // 同じ値どうしは登録した順
            ->paginate(config()->integer('app.per_page'))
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
    // 入力のチェックは CameraRequest
    public function store(CameraRequest $request): RedirectResponse
    {
        $camera = Camera::create($request->toAttributes());

        return redirect()->route('admin.cameras.show', $camera);
    }

    // 詳細画面
    // カメラの詳細と、カメラのある教室で行う授業の1週間のカレンダー（このカメラが受け付ける授業。?date= でその日の週）
    public function show(DateQueryRequest $request, Camera $camera, WeekTimetable $timetable, ClassroomLessons $lessons, LessonPlaces $places): View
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
    public function update(CameraRequest $request, Camera $camera): RedirectResponse
    {
        // store と同じ CameraRequest を利用（パスワード空欄時は更新しない）
        $camera->update($request->toAttributes());

        return redirect()->route('admin.cameras.show', $camera);
    }

    // 削除処理
    public function destroy(Camera $camera): RedirectResponse
    {
        // 受付の記録があるカメラは削除しない（どのカメラで記録したかが、わからなくなるため。Camera::hasRecords()）
        //   使わなくなったカメラは「ログインできる」を外す。パソコンを取り替えたときは、同じカメラのパスワードを変えて使う
        // 行をロックしてから調べて、同じトランザクションで消す
        //   （記録を書く側は、外部キーの確認でこの行のロックを待つ。調べたあと・消す前に、新しい記録が入ることはない）
        $deleted = DB::transaction(static function () use ($camera): bool {
            Camera::query()->whereKey($camera->id)->lockForUpdate()->firstOrFail(['id']);
            if ($camera->hasRecords()) {
                return false;
            }
            $camera->delete();

            return true;
        });
        if (! $deleted) {
            return back()->with('error', 'このカメラには、受付の記録があるため削除できません。使わないようにするには、編集画面の「ログインできる」のチェックを外してください。');
        }

        return redirect()->route('admin.cameras.index')->with('status', 'カメラを削除しました。');
    }
}
