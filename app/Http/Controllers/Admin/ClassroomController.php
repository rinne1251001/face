<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

// 必要なクラスや機能をインポートする
use App\Http\Controllers\Concerns\ShowsWeekCalendar;
use App\Http\Controllers\Concerns\SortsList;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ClassroomRequest;
use App\Http\Requests\DateQueryRequest;
use App\Models\AcademicYear;
use App\Models\Classroom;
use App\Models\SchoolClass;
use App\Services\ClassroomLessons;
use App\Services\LessonPlaces;
use App\Services\WeekTimetable;
use App\Support\Like;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Psr\Clock\ClockInterface;

// クラス宣言
class ClassroomController extends Controller
{
    use ShowsWeekCalendar; // calendarWeek()（カレンダーの表示する週）
    use SortsList;

    public function __construct(
        protected readonly ClockInterface $clock, // いまの時刻（カレンダーの「今週」。テストでは、固定した時計を結びつけられる）
    ) {}

    // 一覧画面
    public function index(Request $request): Response
    {
        // 検索の文字（空のときや、URL をいじって文字以外が送られてきたときは絞り込まない）
        $input = $request->query('q');
        $q = is_string($input) ? trim($input) : '';

        // 空白（全角の空白も）で区切って、キーワードごとに分ける
        // 例：「3階 A組」→ ['3階', 'A組']（両方に当てはまる教室だけを出す）
        $keywords = preg_split('/[\s　]+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        // 階（「階」のままなら null。地下は -1 のようにマイナスの数字で送られてくる）
        $input = $request->query('floor');
        $floor = is_string($input) && preg_match('/^-?\d+$/', $input) ? (int) $input : null;

        // 紐づくクラス：'with'（クラスあり）か 'without'（クラスなし）。それ以外は「すべて」
        $classFilter = $request->query('classes');
        if (! in_array($classFilter, ['with', 'without'], true)) {
            $classFilter = '';
        }

        // 教室に紐づくクラスは、今年度（今年度がなければ、いちばん新しい年度）のものだけを使う
        // （クラスは年度ごとに別の行なので、絞らないと過去の年度のクラスまで出てしまう）
        $yearId = AcademicYear::currentOrNewest()?->id;
        //   with() にはリレーション（HasMany）、whereHas() にはクエリ（Builder）が渡される
        $inYear = static fn (Builder|HasMany $c): Builder|HasMany => $c->where('school_classes.academic_year_id', $yearId);

        $query = Classroom::query()
            ->with('schoolClasses', fn ($c) => $inYear($c)->orderBy('name'))
            // 階を選んでいるときだけ、その階の教室に絞り込む
            ->when($floor !== null, fn ($w) => $w->where('floor', $floor))
            // whereHas()：その年度のクラスが1つ以上ある教室 ／ whereDoesntHave()：1つもない教室
            ->when($classFilter === 'with', fn ($w) => $w->whereHas('schoolClasses', $inYear))
            ->when($classFilter === 'without', fn ($w) => $w->whereDoesntHave('schoolClasses', $inYear));

        // キーワードが、教室名・クラス名のどちらかに含まれる教室
        foreach ($keywords as $keyword) {
            $like = Like::contains($keyword); // 入力の % と _ は、その文字として探す
            $query->where(fn ($w) => $w
                ->whereRaw(Like::sql('name'), [$like])
                ->orWhereHas('schoolClasses', fn ($c) => $inYear($c)->whereRaw(Like::sql('name'), [$like])));
        }

        // 並び替え（何も指定がなければ階の順）
        [$sort, $direction] = $this->applySort($query, $request, $this->sortColumns($yearId), 'floor');

        $rooms = $query
            ->orderBy('name') // 同じ値どうしは教室名の順（同じ階の中など）
            ->orderBy('id')
            ->paginate(config()->integer('app.per_page'))
            ->withQueryString();

        // 階の選択肢（登録されている階だけ。小さい順）
        $floors = Classroom::query()->select('floor')->distinct()->orderBy('floor')->get();

        // 何か1つでも絞り込んでいるか（「クリア」の表示や、0件のときの文に使う）
        $filtering = $q !== '' || $floor !== null || $classFilter !== '';

        // Ajax（見出しを押した並び替え）のときは、一覧の表の部分だけを返す
        $view = $request->ajax() ? 'admin.rooms.partials.list' : 'admin.rooms.index';

        return response()
            ->view($view, compact('rooms', 'q', 'floor', 'floors', 'classFilter', 'filtering', 'sort', 'direction'))
            // 同じ URL で「ページ全体」と「表だけ」を返し分けるので、ブラウザのキャッシュで混ざらないようにする
            ->header('Vary', 'X-Requested-With');
    }

    // 新規作成画面
    public function create(): View
    {
        // まだデータベースに保存されていない中身が空のSubjectオブジェクトを生成
        // old('入力項目名')だけでなく、old('入力項目名', $subject->カラム名)と書くことができるのでcreateとeditを同じ画面にまとめられる
        return view('admin.rooms.form', ['room' => new Classroom]);
    }

    // 新規作成保存処理
    // 入力のチェックは ClassroomRequest
    public function store(ClassroomRequest $request): RedirectResponse
    {
        $room = Classroom::create($request->toAttributes());

        return redirect()->route('admin.rooms.show', $room)->with('status', '教室を追加しました。');
    }

    // 詳細画面
    // 教室の詳細と、この教室で行う授業の1週間のカレンダー（?date= でその日の週）
    public function show(DateQueryRequest $request, Classroom $room, WeekTimetable $timetable, ClassroomLessons $lessons, LessonPlaces $places): View
    {
        $calendar = $this->calendarWeek($request); // 表示する週（教室は年度によらないので、範囲は制限しない）

        return view('admin.rooms.show', [
            'room' => $room,
            // 授業名の下には、その日この教室を担当する先生を出す（LessonPlaces::teachersIn()）
            'week' => $timetable->buildForClassroom($calendar['monday'], $room->id, $lessons, $places->teachersIn($room->id)),
            ...$calendar,
        ]);
    }

    // 編集画面
    public function edit(Classroom $room): View
    {
        $yearId = AcademicYear::currentOrNewest()?->id;

        $room->load([
            'camera',
            'schoolClasses' => fn ($query) => $query
                ->where('academic_year_id', $yearId)
                ->orderBy('name'),
        ]);

        return view('admin.rooms.form', compact('room'));

    }

    // 編集保存処理
    public function update(ClassroomRequest $request, Classroom $room): RedirectResponse
    {
        $room->update($request->toAttributes());

        return redirect()->route('admin.rooms.show', $room)->with('status', '保存しました。');
    }

    // 削除処理
    public function destroy(Classroom $room): RedirectResponse
    {
        // 行をロックしてから調べて、同じトランザクションで消す
        //   （この教室を選んで保存する側は、外部キーの確認でこの行のロックを待つ。調べたあと・消す前に、使われ始めることはない）
        $refused = DB::transaction(function () use ($room): ?string {
            Classroom::query()->whereKey($room->id)->lockForUpdate()->firstOrFail(['id']);

            // カメラがある教室は削除しない（削除すると、カメラの登録も一緒に消えてしまうため）
            if ($room->camera()->exists()) {
                return "「{$room->name}」にはカメラが登録されているため削除できません。先にカメラを削除するか、別の教室に移してください。";
            }

            // 使っている教室は削除しない（削除すると、時間割の教室が「未設定」に、生徒ごとの教室が「指定なし」に、黙って変わってしまうため）
            $usage = $room->usage(CarbonImmutable::instance($this->clock->now()));
            $places = array_filter([
                $usage['schedules'] > 0 ? "授業の時間割（{$usage['schedules']}件）" : null,
                $usage['homerooms'] > 0 ? "ホームルーム（{$usage['homerooms']}クラス）" : null,
                $usage['students'] > 0 ? "生徒ごとの教室（{$usage['students']}人）" : null,
            ]);
            if ($places !== []) {
                return "「{$room->name}」は、".implode('・', $places).'で使われているため削除できません。先に、授業・クラス・生徒の画面で、別の教室に変えてください。';
            }

            $room->delete();

            return null;
        });
        if ($refused !== null) {
            return back()->with('error', $refused);
        }

        return redirect()->route('admin.rooms.index')->with('status', '教室を削除しました。');
    }

    // 一覧で並び替えできる列（URL の ?sort= に使うキー => 並び替えに使う列）
    /** @return array<string, mixed> */
    private function sortColumns(?int $yearId): array
    {
        return [
            'name' => 'name',
            'floor' => 'floor',
            // クラス名は別のテーブルにあるので、その教室のクラス名を取り出すサブクエリで並び替える
            // （クラスが複数あるときは、名前がいちばん先になるものを使う）
            'class' => SchoolClass::selectRaw('min(name)')
                ->whereColumn('school_classes.classroom_id', 'classrooms.id')
                ->where('school_classes.academic_year_id', $yearId),
        ];
    }
}
