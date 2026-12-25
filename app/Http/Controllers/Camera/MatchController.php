<?php

declare(strict_types=1);

namespace App\Http\Controllers\Camera;

use App\Actions\Checkin\FaceMatchStatus;
use App\Actions\Checkin\MatchFace;
use App\Actions\Checkin\RecordAttendance;
use App\Actions\Checkin\ResolveCardTouch;
use App\Enums\AttendanceMethod;
use App\Enums\AttendanceStatus;
use App\Enums\CheckinMode;
use App\Http\Controllers\Concerns\AnswersCheckin;
use App\Http\Controllers\Controller;
use App\Http\Requests\Camera\CameraCardRequest;
use App\Http\Requests\Camera\CameraCheckinRequest;
use App\Http\Requests\Camera\CameraModeRequest;
use App\Http\Requests\Checkin\ChallengeBatchRequest;
use App\Models\Camera;
use App\Models\Student;
use App\Models\Subject;
use App\Services\CameraUnlock;
use App\Services\Checkin\ChallengeIssuer;
use App\Services\Checkin\CheckinAudit;
use App\Services\Checkin\CheckinReply;
use App\Services\Checkin\CheckinResponse;
use App\Services\Checkin\CheckinResult;
use App\Services\Checkin\CheckinTime;
use App\Services\Checkin\ClassroomAttendees;
use App\Services\Checkin\ClassroomLessonCache;
use App\Services\Checkin\OccurredAt;
use App\Services\Checkin\RoomAttendees;
use App\Services\CheckinWindow;
use App\Services\Face\FaceIndex;
use App\Services\Face\FaceLookalikes;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Illuminate\View\View;
use Throwable;

// 教室に置いたカメラの出席受付（記録するのは今日の日付だけ）
//   流れは先生の受付（Teacher\CheckinController）と同じ：入校証をかざす（card）→ 顔認証（store）
//   先生の受付と違うところ
//     ・どの授業の出席を取るかは、時刻と教室で自動で決まる（ClassroomLessons）
//       受付時間が重なるとき（例：9:30〜9:50 は1限の遅刻と2限の出席）は、生徒が受けている授業をまとめて記録する
//     ・受付の一時停止・受付の方法の切り替えは、パスワードを入れないとできない（mode）
//       今の状態はカメラの行（cameras.checkin_mode・paused_at）に入れておき、サーバーでも確かめる（画面を書き換えて送られても受け付けない）
//       セッションには入れない（セッションはリクエストの最後にまるごと書き戻されるので、同時に動いていたリクエストが
//       切り替える前の状態で上書きしてしまう）。変えるときは Camera::updateCheckinState() で、その列だけを UPDATE する
//   出席・遅刻の判定に使う時刻は、1回の受付で1つだけ（CheckinTime が決める $occurred->at）
//     端末から captured_at（かざした・写した時刻）が届き、到着時刻との差が許容範囲なら、その時刻を使う
//     回線が切れていて、あとから届いた送信も、同じ日の受付時間の中なら記録する（先生の確認が必要の印を付ける）
//     届くのが遅すぎた打刻（max_delayed_seconds を超えた・別の日）は expired で断る。届いた時刻の時限には記録しない（CheckinTime）
//     closed を返すのは、その打刻の時刻が受付時間の外のとき（その場の送信なら、届いた時刻でも外のとき。OccurredAt::within()）
//   記録しないで断った受付は、受付の監査ログに残す（answer()。AnswersCheckin・CheckinAudit::refused()）
//   なりすまし対策・使い捨ての値・照合・使い回しの検知・照合ログは、先生の受付と共通の MatchFace（App\Actions\Checkin）
//     照合の相手は「この教室で受付中の授業を、この教室で受ける生徒」と、そのそっくりさん（FaceLookalikes）だけ。全校では探さない
//   返事は、先生の受付と同じ形（App\Http\Resources\CheckinResource）
//   この教室で受ける生徒は ClassroomAttendees が決める（受講の判定は、先生の受付・出席一覧と同じ LessonRoster）
//   受付のたびに読むのは、教室の授業と受講生のキャッシュと、授業のモデルを読む SQL 1回だけ
//   入力のチェックは CameraCardRequest（card）と CameraCheckinRequest（store）。request_id などの文は ReadsCheckinMeta で共通
//   request_id は必須（再送を見分けるキー。サーバーで作ると、送り直しのたびに別の受付になってしまう）
//   記録した出席・タッチの記録には、このカメラ（camera_id）も残す（監査のため）
class MatchController extends Controller
{
    private const MAX_PENDING = 65535; // 未送信の件数として残す上限（cameras.pending_count の列に入る大きさ）

    use AnswersCheckin; // answer()（返事を JSON にする。断った受付は監査ログに残す）

    public function __construct(
        private CheckinTime $checkinTime,
        private ClassroomLessonCache $roomLessons, // 教室ごとの「その日の授業」のキャッシュ（画面の上の「いまの授業」）
        private ClassroomAttendees $attendees,     // この教室で、いま受付時間の授業を受ける生徒
        private FaceIndex $faceIndex,
        private FaceLookalikes $lookalikes,        // 顔が似ている生徒どうしの紐づけ（照合の候補に足す）
        private readonly CheckinAudit $audit,      // 受付の監査ログ（断った受付・発行できなかった使い捨ての値）
        private int $queuedAfterSeconds,           // これより遅れて届いた受付は「端末にためておいた受付」（config/school.php の checkin.queued_after_seconds）
        private int $warmAheadSeconds,             // この秒数のうちに受付が始まる授業の照合の候補も、先に用意しておく（config/face.php の index.warm_ahead_seconds）
    ) {}

    // 受付の画面（返事を返したあとで、照合の準備をする。prepareFaces()）
    public function index(Request $request, ChallengeIssuer $issuer): View
    {
        $now = $this->checkinTime->now();
        $camera = $this->camera($request);
        defer(fn () => $this->prepareFaces($camera, $now));

        return view('camera.match', [
            'camera' => $camera,
            'header' => $this->header($camera, $now),
            'state' => $camera->checkinState(),
            'challengePool' => $issuer->poolSize(), // 使い捨ての値を、端末に何個までためておくか
        ]);
    }

    // 画面の上の「いまの授業」（画面が定期的に読み込んで、授業を自動で切り替える）
    // server_time_ms … サーバーの現在時刻（UNIX時刻のミリ秒）。端末が自分の時計とのずれを知るために使う
    // 返事を返したあとで、照合の準備をする（prepareFaces()。カメラは待たない）
    public function lessons(Request $request): JsonResponse
    {
        $receivedAt = $this->checkinTime->now(); // このリクエストの「今」は1回だけ取る
        $camera = $this->camera($request);
        $pending = $request->query('pending'); // 端末にたまっている、未送信の受付の件数（前の版の画面からは送られてこない）
        $pendingCount = is_string($pending) && ctype_digit($pending) ? min((int) $pending, self::MAX_PENDING) : null;
        defer(fn () => $camera->markSeen($receivedAt, $pendingCount)); // 返事のあとで書く（失敗しても、授業の一覧は返す）
        defer(fn () => $this->prepareFaces($camera, $receivedAt));

        return response()->json(
            $this->header($camera, $receivedAt)
            + $camera->checkinState()
            + [
                'server_time_ms' => $receivedAt->getTimestampMs(),
                'asset_version' => Vite::manifestHash(), // 画面のファイル（JS・CSS）の版。デプロイで変わる
            ],
        );
    }

    // 顔認証で使う使い捨ての値と、求める動作をまとめて発行する（端末は回線が切れても使えるよう、先にもらっておく）
    //   返事が届かずに送り直されたら（同じ batch_id）、前と同じ値を返す
    //   上限に届いて発行できなければ、理由を返事（reason・message）と受付の監査ログに出す
    public function challenges(ChallengeBatchRequest $request, ChallengeIssuer $issuer): JsonResponse
    {
        $source = ['camera_id' => $this->camera($request)->id];
        // まだ使われていない値は、このログインの分だけを数える（ログアウトとログインを繰り返しても、もらえなくならないように）
        $batch = $issuer->issue($source, $issuer->loginKey($request->session(), 'camera'), $this->checkinTime->now(), batchId: $request->batchId());
        if ($batch->limitReached) {
            $this->audit->challengeLimitReached($source, $batch->unused, $request->ip());
        }

        return response()->json(['enabled' => $issuer->enabled()] + $batch->toResponse());
    }

    // 受付の一時停止・再開と、受付の方法の切り替え（パスワードがいる）
    //   カメラの行の、その列だけを書き換える（同時に動いているほかのリクエストに上書きされない。Camera::updateCheckinState()）
    //   入力のチェックは CameraModeRequest
    public function mode(CameraModeRequest $request, CameraUnlock $unlock): JsonResponse
    {
        $camera = $this->camera($request);
        $unlock->check($request, $camera);

        // [受付の方法, 一時停止するか]（null は変えない）
        $action = $request->action();
        [$mode, $paused] = match ($action) {
            'pause' => [null, true],
            'resume' => [null, false],
            default => [CheckinMode::from($action), null],
        };
        $camera->updateCheckinState($mode, $paused);

        return response()->json($camera->checkinState());
    }

    // 入校証がかざされたとき：持ち主を調べて、顔認証に進めるかを返す
    // 入校証のみの受付のときは、顔認証をしないで、ここで出席を記録する
    // 入校証の持ち主・記録済みか・顔認証へ進む返事は、先生の受付と共通の ResolveCardTouch（App\Actions\Checkin）
    // 同じ request_id のタッチがすでに届いていれば（返事だけが回線で失われた送り直し）、最初のタッチと同じ扱いにする
    //   受付の方法は最初のタッチのもの（タッチの記録の card_only）。一時停止・受付の方法の切り替えでは断らない
    //   （断ると、記録できていたのに端末が「記録されませんでした」と出してしまう）
    //   受付時間は、最初のタッチで決めた時刻で確かめる（CheckinTime::resent()。送り直しが遅れて届いても、最初と同じ判定になる）
    public function card(CameraCardRequest $request, RecordAttendance $record, ResolveCardTouch $resolveCard): JsonResponse
    {
        $receivedAt = $this->checkinTime->now(); // このリクエストの「今」は1回だけ取る
        $camera = $this->camera($request);
        $source = ['camera_id' => $camera->id]; // 記録した端末（出席・タッチの記録に残す）
        $requestId = $request->requestId();
        $idm = $request->idm();

        // 出席・遅刻の判定に使う時刻（この受付の中では、ずっとこの時刻を使う）
        $captured = $this->checkinTime->resolve($request->capturedAt(), $receivedAt, $request->sentAt());
        $answer = fn (CheckinReply $reply, ?Student $student = null): JsonResponse => $this->answer($reply, $requestId, $source, $captured, $student, $request->ip());

        // 0. 受け付けてよいか（一時停止中・顔認証のみの受付中・この教室の受付時間の外なら、ここで止める）
        //    最初のタッチがすでに届いていれば、その受付の方法と時刻で続ける（一時停止・受付の方法の切り替えでは止めない）
        $firstTouch = $resolveCard->firstTouch($requestId, $source, $idm);
        $occurred = $this->checkinTime->resent($captured, $firstTouch);
        $mode = match (true) {
            $firstTouch === null => $camera->checkinMode(),
            $firstTouch->card_only => CheckinMode::Card,
            default => CheckinMode::CardFace,
        };
        [$stopped, $occurred] = $this->gate($camera, $mode === CheckinMode::Face, $occurred, resent: $firstTouch !== null);
        if ($stopped !== null) {
            return $answer($stopped);
        }

        // 1. 登録されている入校証か → タッチの記録を残す（どのカメラでかざされたか・入校証のみの受付か）
        //    → 使える入校証・生徒か（先生の受付と同じ）
        //    同じ request_id が、別の入校証・別の端末・別の受付の方法のタッチで使われていたら 409
        $student = $resolveCard->handle($idm, $requestId, $source, $occurred, cardOnly: $mode === CheckinMode::Card);
        if ($student instanceof CheckinReply) {
            return $answer($student);
        }

        // 2. この教室の、いまの授業の受講者か（受講者でなければ、顔認証には進まない）
        $slots = $this->attendeesAt($camera, $occurred->at)->slotsFor($student->id);
        if ($slots === []) {
            return $answer($this->notEnrolledReply(), $student);
        }

        // 3. 入校証のみの受付なら、ここで記録する（記録の方法は card）
        //    「記録済みか」の確認より先に置く。同じ request_id の再送は RecordAttendance が
        //    「今回の記録」として返すので、送り直しても返事は「記録しました」のまま
        if ($mode === CheckinMode::Card) {
            $outcome = $record->handle($student, $slots, AttendanceMethod::Card, $occurred, $requestId, $source);

            return $answer(CheckinResponse::from($outcome), $student);
        }

        // 4. どの授業も記録済みなら、顔認証はしない（その日の記録は SQL 1回で読む）
        $already = $resolveCard->alreadyRecorded($student, $slots, $occurred->at);
        if ($already !== null) {
            return $answer($already, $student);
        }

        // 5. 顔認証へ進む
        return $answer($resolveCard->ready($student), $student);
    }

    // カメラの画面から特徴量を受け取り、照合して出席を記録する
    // 入校証をかざしたあとの顔認証では、その入校証の IDm も一緒に送られてくる（顔が入校証の持ち主と同じときだけ記録する）
    // 入力のチェックは CameraCheckinRequest がする（IDm は大文字の16進数にそろえてある）
    // なりすまし対策・使い捨ての値・照合・照合ログは、先生の受付と同じ MatchFace がする。ここでは「どの授業を記録するか」だけを決める
    // 同じ request_id の送信がすでに届いていれば（照合ログがある。返事だけが回線で失われた送り直し）、
    //   一時停止・受付の方法の切り替えでは断らない（MatchFace の手順 0 が、最初の送信と同じ中身かを確かめて、同じ結果を返す）
    public function store(CameraCheckinRequest $request, MatchFace $matchFace, RecordAttendance $record, ResolveCardTouch $resolveCard): JsonResponse
    {
        $receivedAt = $this->checkinTime->now(); // このリクエストの「今」は1回だけ取る
        $captured = $this->checkinTime->resolve($request->capturedAt(), $receivedAt, $request->sentAt());
        $camera = $this->camera($request);
        $source = ['camera_id' => $camera->id]; // だれの受付か（照合ログ・出席の記録に残す）
        $answer = fn (CheckinReply $reply, ?Student $student = null): JsonResponse => $this->answer($reply, $request->requestId(), $source, $captured, $student, $request->ip());

        // 0. 受け付けてよいか（照合する前に止める。照合ログを残さないため）
        //    入校証あり → 入校証＋顔認証の受付中だけ ／ 入校証なし → 顔認証のみの受付中だけ
        //    最初の送信がすでに届いていれば、一時停止・受付の方法では止めない。受付時間は、最初の送信で決めた時刻で確かめる
        $expected = $request->filled('idm') ? CheckinMode::CardFace : CheckinMode::Face;
        $first = $matchFace->firstLog($request->requestId(), $source);
        $occurred = $this->checkinTime->resent($captured, $first);
        [$stopped, $occurred] = $this->gate($camera, $camera->checkinMode() !== $expected, $occurred, resent: $first !== null);
        if ($stopped !== null) {
            return $answer($stopped);
        }

        // 入校証の持ち主（入校証を使わない受付のときは null のまま）
        //   card と同じ ResolveCardTouch::handle() で確かめる（返す文も同じ。先生の受付とも同じ）
        //   タッチの記録は card のときに残しているので、ここでは request_id・端末を渡さない（記録を増やさない）
        $cardStudent = null;
        if ($request->filled('idm')) {
            $owner = $resolveCard->handle($request->string('idm')->toString()); // IDm は CameraCheckinRequest で大文字の16進数にそろえてある
            if ($owner instanceof CheckinReply) {
                return $answer($owner);
            }
            $cardStudent = $owner;
        }

        // 1. この教室で受付中の授業を、この教室で受ける生徒（ClassroomAttendees。受講の判定は LessonRoster）
        //    入校証の持ち主が入っていなければ、照合せずに断る（card で確かめ済みなので、ふつうは来ない）
        $attendees = $this->attendeesAt($camera, $occurred->at);
        if ($cardStudent !== null && ! $attendees->has($cardStudent->id)) {
            return $answer($this->notEnrolledReply(), $cardStudent);
        }

        // 2. 使い捨ての値 → なりすまし対策 → 照合 → 使い回しの検知 → 照合ログ（MatchFace）
        //    候補は、受講者と、そのそっくりさん（受講者でないそっくりさんを、受講者のだれかとして記録しないため）
        //    入校証あり … 持ち主の写真と、ほかの候補の写真を比べる（verify）
        //    入校証なし … 候補の中だけで照合する（identifyAmong）。候補にいなければ「一致しない」（全校では探さない）
        //    なりすましで断ったときも、だれの入校証で試されたかを残すため、照合ログは書く
        $candidates = $this->lookalikes->withLookalikes($attendees->studentIds());
        $match = $matchFace->handle(
            $request->faceSubmission(),
            $cardStudent,
            $cardStudent !== null ? array_values(array_diff($candidates, [$cardStudent->id])) : $candidates,
            $source, // カメラの受付（先生の受付なら teacher_id が入る）
            $first === null ? $occurred : $captured, // 送り直しの期限は、この送信が届いた時刻で確かめる（MatchFace::firstLog()）
        );
        // なりすまし・使い回し・入校証の持ち主と不一致（別の生徒の名前は出さない）・候補のだれとも不一致
        if ($match->status !== FaceMatchStatus::Matched || $match->student === null) {
            return $answer(CheckinResponse::rejected($match, $cardStudent), $cardStudent);
        }
        $student = $match->student;

        // 3. 一致したのが、受講者ではない「そっくりさん」だった（名前は出さない）
        $slots = $attendees->slotsFor($student->id);
        if ($slots === []) {
            return $answer($this->notEnrolledReply(), $student);
        }

        // 4. 出席か遅刻を記録する（入校証をかざしてから顔認証をしたら card_face、顔認証だけなら face）
        $outcome = $record->handle(
            $student,
            $slots,
            $cardStudent !== null ? AttendanceMethod::CardFace : AttendanceMethod::Face,
            $occurred,
            $request->requestId(),
            $source,
            $match->log?->id,
        );

        return $answer(CheckinResponse::from($outcome), $student);
    }

    // 照合の準備（lessons() の返事を返したあと。画面が授業の一覧を読み直すたび＝最大60秒ごと）
    //   1. 写真が変わっていれば、そっくりさんの紐づけを計算し直す（変わった生徒の分だけ。FaceLookalikes::refreshAfterCheckin()）
    //      授業の時間帯（登校の受付と重なる時間）と、全員分が必要なときは、ここでは計算せずにジョブ・コマンドにまわす
    //   2. いま受付中の授業と、warmAheadSeconds 秒のうちに受付が始まる授業の候補（受講者とそのそっくりさん）の
    //      特徴量を、メモリ（APCu）に置いておく。最初に受付する生徒も、写真の読み込み・復号を待たない
    //   失敗しても受付は止めない（記録して、次の読み直しでやり直す）
    private function prepareFaces(Camera $camera, CarbonImmutable $now): void
    {
        try {
            $this->lookalikes->refreshAfterCheckin($now);

            $warmed = [];
            foreach ([$now, $now->addSeconds($this->warmAheadSeconds)] as $at) {
                if (! $at->isSameDay($now)) {
                    continue;
                }
                $roster = $this->attendeesAt($camera, $at)->studentIds();
                if ($roster === []) {
                    continue;
                }
                $candidates = $this->lookalikes->withLookalikes($roster);
                $key = implode(',', $candidates);
                if (! isset($warmed[$key])) {
                    $warmed[$key] = true;
                    $this->faceIndex->warmCandidates($candidates);
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    // この教室で $at に受付時間の授業と、それをこの教室で受ける生徒（ClassroomAttendees）
    private function attendeesAt(Camera $camera, CarbonImmutable $at): RoomAttendees
    {
        return $this->attendees->at($camera->classroom_id, $at);
    }

    // ログイン中のカメラ（教室も読み込む）
    private function camera(Request $request): Camera
    {
        /** @var Camera $camera */
        $camera = $request->user('camera');

        return $camera->loadMissing('classroom');
    }

    // 受け付けてよいか。受け付けないときは返事、受け付けるときは判定に使う時刻（決め直したもの）
    //   $wrongMode … 画面の受付の方法が、カメラの行の受付の方法と違う（別のタブ・別の端末で切り替えた、など）
    //   届くのが遅すぎた打刻（期限切れ）は、いちばん先に断る（いまの時限の打刻として扱わない）
    //   その場の送信なら、端末の時刻で受付時間の外でも、サーバーに届いた時刻で中なら、届いた時刻で受け付ける（OccurredAt::within()）
    //   端末にためておいた受付（回線が切れていた間の分）は、かざした・写した時点では受付中だったので、
    //   あとから一時停止していても断らない（授業の終わりに一時停止したあとで、まとめて届くことがある）
    //   ためておいた受付とみなすのは、その時刻（端末の時刻）で出席・遅刻を判定する受付だけ（OccurredAt::wasQueued()）
    //   受付の方法の違いは、ためておいた受付でも断る（入校証のみへのすり替えを防ぐ）。端末は「記録されなかった受付」に残す
    //   受付の状態（一時停止・受付の方法）は、このリクエストでログインの確認のときに読んだカメラの行の値（Camera::checkinState()）
    //   $resent … 同じ request_id の最初の送信が、すでに届いている（タッチの記録・照合ログがある）
    //             最初の送信は、届いたときに一時停止・受付の方法を確かめて受け付けているので、ここでは確かめない
    //             （返事だけが失われた送り直しを断ると、記録できていたのに、端末が「記録されませんでした」と出してしまう）
    //             中身が最初の送信と同じかは、ResolveCardTouch（タッチの記録）・MatchFace（照合ログ）が確かめる（違えば 409）
    /** @return array{0: CheckinReply|null, 1: OccurredAt} */
    private function gate(Camera $camera, bool $wrongMode, OccurredAt $occurred, bool $resent = false): array
    {
        if ($occurred->expired) {
            return [CheckinReply::expired(), $occurred];
        }
        if (! $resent && ! $occurred->wasQueued($this->queuedAfterSeconds) && $camera->isPaused()) {
            return [CheckinReply::of(CheckinResult::Paused, '受付を一時停止しています。'), $occurred];
        }
        if (! $resent && $wrongMode) {
            return [CheckinReply::of(CheckinResult::ModeChanged, '受付の方法が変わりました。もう一度お願いします。'), $occurred];
        }

        $within = $occurred->within(fn (CarbonImmutable $at): bool => $this->header($camera, $at)['open']);
        if ($within === null) {
            $header = $this->header($camera, $occurred->receivedAt);

            return [CheckinReply::of(CheckinResult::Closed, "受付時間外です。{$header['lessons'][0]['sub']}"), $occurred];
        }

        return [null, $within];
    }

    // 画面の上に出す「いまの授業」
    //   open       … この教室で、いま受付時間の授業があるか
    //   lessons    … 画面の上に出す行（title が大きい文字、sub が小さい文字）
    //   refresh_in … 次に表示が変わる（受付が始まる・遅刻になる・受付が終わる）までの秒数（最大60秒）
    // 授業の一覧は ClassroomLessonCache から読む（ClassroomLessons::forDay() は年度の全授業を読むので、ポーリングや受付のたびには呼ばない。
    // 全校の分を1日に1回だけ作り、時間割・生徒のクラス・受講する授業を変えると、すぐに作り直される）
    /** @return array{open: bool, lessons: list<array{title: string, sub: string}>, refresh_in: int} */
    private function header(Camera $camera, CarbonInterface $now): array
    {
        $today = CarbonImmutable::instance($now)->startOfDay();
        // キャッシュには授業ID・授業名・時限だけが入っているので、受付時間（window）はここで付ける
        $lessons = array_map(
            fn (array $lesson) => $lesson + ['window' => CheckinWindow::for($today, $lesson['period'])],
            $this->roomLessons->forClassroom($camera->classroom_id, $today),
        );
        $day = Subject::DAYS[$today->dayOfWeekIso].'曜';

        $open = array_values(array_filter($lessons, fn (array $lesson) => $lesson['window']->isOpenAt($now)));
        if ($open !== []) {
            $items = array_map(fn (array $lesson) => [
                'title' => $lesson['subject_name'],
                'sub' => "{$day}{$lesson['period']}限（{$this->windowLabel($lesson['window'], $now)}）",
            ], $open);
        } else {
            // 受付時間の外：次の授業を出す
            $next = collect($lessons)->first(fn (array $lesson) => $lesson['window']->opensAt->gt($now));
            $items = [[
                'title' => '受付時間外',
                'sub' => match (true) {
                    $next !== null => "次の授業は {$next['period']}限 {$next['subject_name']}（{$next['window']->opensAt->format('G:i')}から受付）",
                    $lessons === [] => '今日は、この教室の授業はありません',
                    default => '今日の授業は終わりました',
                },
            ]];
        }

        // 次に表示が変わる時刻（受付の開始・遅刻になる分・受付の終了の次の分）までの秒数
        $changes = collect($lessons)
            ->flatMap(fn (array $lesson) => [
                $lesson['window']->opensAt,
                $lesson['window']->startsAt->copy()->addMinute(),
                $lesson['window']->closesAt->copy()->addMinute(),
            ])
            ->filter(fn (CarbonInterface $time) => $time->gt($now));
        $refreshIn = $changes->isEmpty() ? 60 : (int) ceil($now->diffInSeconds($changes->min()));

        return ['open' => $open !== [], 'lessons' => $items, 'refresh_in' => max(1, min(60, $refreshIn))];
    }

    // 受付時間の表示：出席になる間は「8:30~9:00」、遅刻になる間は「遅刻 9:01~9:50」
    private function windowLabel(CheckinWindow $window, CarbonInterface $now): string
    {
        return $window->statusAt($now) === AttendanceStatus::Late
            ? '遅刻 '.$window->startsAt->copy()->addMinute()->format('G:i').'~'.$window->closesAt->format('G:i')
            : $window->opensAt->format('G:i').'~'.$window->startsAt->format('G:i');
    }

    // 受講者でないときの返事には、生徒の名前・クラスも、ほかの教室の名前も入れない（どの受付の方法でも同じ文）
    //   入校証だけなら、拾った入校証をかざすだけで、持ち主の名前やいまいる教室がわかってしまう
    //   顔認証だけなら、照合が受講者でないそっくりさんを選んだときに、その人の名前がわかってしまう
    //   （入校証＋顔認証で顔が一致しないときは、MatchFace が mismatch を返すので、ここには来ない）
    //   message … 状態の行に出す文
    //   hint    … カメラの上の案内と、顔の枠に出す文
    private function notEnrolledReply(): CheckinReply
    {
        $hint = 'この教室の今の授業の受講者ではありません';

        return CheckinReply::of(CheckinResult::NotEnrolled, "{$hint}。")->with(['hint' => $hint]);
    }
}
