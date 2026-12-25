<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Checkin\FaceMatchOutcome;
use App\Actions\Checkin\FaceMatchStatus;
use App\Actions\Checkin\MatchFace;
use App\Actions\Checkin\RecordAttendance;
use App\Enums\AttendanceMethod;
use App\Http\Requests\Remote\RemoteCheckinRequest;
use App\Http\Requests\Remote\RemoteIdentifyRequest;
use App\Http\Resources\CheckinResource;
use App\Models\Attendance;
use App\Models\AttendanceChange;
use App\Models\FaceSample;
use App\Models\RemoteLink;
use App\Models\Student;
use App\Models\Subject;
use App\Services\Checkin\ChallengeIssuer;
use App\Services\Checkin\CheckinAudit;
use App\Services\Checkin\CheckinOutcome;
use App\Services\Checkin\CheckinReply;
use App\Services\Checkin\CheckinResponse;
use App\Services\Checkin\CheckinResult;
use App\Services\Checkin\CheckinTime;
use App\Services\Checkin\LessonGate;
use App\Services\Checkin\LessonSlot;
use App\Services\Checkin\RemoteTicket;
use App\Services\Checkin\WrongKeywords;
use App\Services\Face\FaceLookalikes;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

// 出席URL（/remote/{token}。App\Models\RemoteLink）：生徒が自分の端末で出席を記録する。ログインはいらない
//   流れ：画面を開く（show）→ 学籍番号とキーワード（identify）→ 顔認証（store）
//     identify … 受付時間か → キーワードが合うか → その日のその時限に授業があるか → 学籍番号の生徒が受講者か
//                → 顔写真があるか。すべて通れば、生徒をセッションに入れて、使い捨ての値を1つ発行する
//                生徒の名前も、記録済みかも、出欠の種類（出席・遅刻・公欠・欠席）も、まだ返さない
//                （URL とキーワードを知っている人が、学籍番号からクラスメートの名前や出欠を調べられないように）
//     store    … セッションの生徒の顔とだけ比べる（入校証ありの受付と同じ MatchFace の verify。学籍番号は、入校証の代わり）
//                一致したら、記録の方法を URL（AttendanceMethod::Url）にして記録する。名前と出欠の種類を返すのはここ
//   返事は、ほかの受付と同じ形（CheckinReply → CheckinResource。{ result, message, ... }）
//   授業があるか・受講者か・その返事は、先生の受付と共通の LessonGate（出席URLだけは、授業の期間の外でも、曜日と時限が時間割どおりなら使える）
//   受付時間は、先生が出席URLごとに決めた時間（教室のカメラの受付時間とは別）。受付時間の中は出席（RemoteLink::window()）
//   判定に使う時刻は、サーバーに届いた時刻（生徒の端末の時計は使わない。端末に受付をためておく仕組みもない）
//     送り直し（同じ request_id の最初の送信が届いていた）は、最初の送信が届いた時刻で判定する（MatchFace::firstLog()・CheckinTime::resent()）
//   監査：照合ログに、送ってきた端末の IP アドレス・ブラウザ・端末の目印も残す（断った照合も含む）。
//         照合ログに残らない断り（学籍番号・キーワードの間違いなど）は、受付の監査ログに残す（CheckinAudit::remoteRejected()）
//   同じ端末から：同じ出席URLで、同じ端末からほかの生徒も記録したら、どちらの出席にも「要確認」を付ける（flagSharedDevice()）
//   整理券：画面を開いたブラウザに配る（RemoteTicket）。送信は整理券を持っているブラウザからだけ受け付け、回数制限も整理券ごとに数える
//     （学校の中では、みんなが同じ接続元なので、接続元で数えると、1人が送り続けるだけで全員が止まる）
//     キーワードの間違いが多すぎる接続元からの、はじめてのブラウザの記録には「要確認」を付ける（WrongKeywords）
class RemoteCheckinController extends Controller
{
    // セッションに入れる、学籍番号とキーワードが合った生徒（後ろに出席URLの id を付ける）
    private const SESSION_KEY = 'remote_checkin.';

    public function __construct(
        private readonly CheckinTime $checkinTime,
        private readonly LessonGate $lessonGate,
        private readonly FaceLookalikes $lookalikes,
        private readonly CheckinAudit $audit,
        private readonly RemoteTicket $tickets,       // 整理券（ブラウザごとの、署名付きのクッキー）
        private readonly WrongKeywords $wrongKeywords, // キーワードの間違いの回数（多すぎる接続元からの記録に「要確認」を付ける）
    ) {}

    // 受付の画面（検索結果に出ないように、noindex を付ける）
    //   整理券を配る（このあとの送信に付いてくる。すでに持っていれば、そのまま使ってもらう。RemoteTicket）
    //   セッションは使わない（ルートで外してある。画面を開くだけの送信が続いても、セッションが増えないように）
    public function show(Request $request, RemoteLink $remoteLink): Response
    {
        $now = $this->checkinTime->now();
        $window = $remoteLink->window();

        $response = response()
            ->view('remote.checkin', [
                'link' => $remoteLink,
                'subject' => $this->subjectOf($remoteLink),
                'open' => $window->isOpenAt($now),      // いま受け付けているか
                'ended' => $window->hasClosed($now),    // 受付が終わったか
            ])
            ->header('X-Robots-Tag', 'noindex, nofollow');
        $ticket = $this->tickets->forPage($request);

        return $ticket === null ? $response : $response->withCookie($ticket);
    }

    // 学籍番号とキーワード（合っていれば、顔認証に進む）
    //   返事で、学籍番号が「ある・ない」「受講者・受講者でない」を区別しない（どちらも invalid の同じ文）
    //   授業があるかは、学籍番号を調べる前に確かめる（授業がないことは、学籍番号が正しいかとは関係がない）
    //   顔写真がない（no_face）は、受講者だとわかってから返すので、キーワードを知っている人には
    //   「この学籍番号の生徒が、この授業の受講者だ」ということまではわかる。クラスメートどうしで知っていることなので、受け入れる
    public function identify(RemoteIdentifyRequest $request, RemoteLink $remoteLink, ChallengeIssuer $issuer): JsonResponse
    {
        $now = $this->checkinTime->now();
        $subject = $this->subjectOf($remoteLink);
        $date = $this->lessonDate($remoteLink);

        // 1. 受付時間か（キーワードを確かめる前に断る。受付時間の外には、合っているかどうかも教えない）
        if (! $remoteLink->window()->isOpenAt($now)) {
            return $this->rejected($request, $remoteLink, null, 'closed', CheckinReply::of(CheckinResult::Closed, $this->closedMessage($remoteLink, $now)));
        }

        // 2. キーワード（違っていれば、学籍番号は調べない）
        if (! $remoteLink->keywordMatches($request->keyword())) {
            $this->wrongKeywords->record($remoteLink, $request->ip());

            return $this->rejected($request, $remoteLink, null, 'invalid', self::invalidReply());
        }

        // 3. その日のその時限に、この授業があるか（出席URLを発行したあとで、休校・授業変更が入ったとき）
        if (! $this->lessonGate->hasRemoteLesson($subject, $date, $remoteLink->period)) {
            return $this->rejected($request, $remoteLink, null, 'no_lesson', $this->noLessonReply($remoteLink));
        }

        // 4. 学籍番号の生徒が、この時限のこの授業の受講者か（停止中の生徒・受講者でない・休学中・授業変更で受けない）
        //    「学籍番号が違う」と同じ返事にする（監査ログには、受講者でない生徒の ID を残す）
        $student = Student::query()
            ->where('student_number', $request->studentNumber())
            ->where('is_active', true)
            ->first();
        if ($student === null) {
            return $this->rejected($request, $remoteLink, null, 'invalid', self::invalidReply());
        }
        if (! $this->lessonGate->takesRemoteLesson($student, $subject, $date, $remoteLink->period)) {
            return $this->rejected($request, $remoteLink, $student->id, 'not_enrolled', self::invalidReply());
        }

        // 5. 顔写真が登録されているか（ないと、何度やっても一致しない。照合に使うのと同じ版の写真だけを数える）
        $hasFace = FaceSample::query()
            ->where('student_id', $student->id)
            ->where('model_version', config()->string('face.model_version'))
            ->exists();
        if (! $hasFace) {
            return $this->rejected($request, $remoteLink, $student->id, 'no_face', CheckinReply::of(
                CheckinResult::NoFace,
                '顔写真が登録されていないため、出席URLでは記録できません。先生に伝えてください。',
            ));
        }

        // 6. 顔認証へ：生徒をセッションに入れて、使い捨ての値を1つ発行する
        //    もう記録があっても、ここでは言わない（顔が一致するまでは、本人かわからないため。記録済みは store() が、顔が一致したあとで返す）
        //    まだ使われていない値は、出席URL・ブラウザのセッションごとに数える（多すぎると 0 個。ChallengeIssuer::issue()）
        $request->session()->put(self::SESSION_KEY.$remoteLink->id, $student->id);
        $source = ['remote_link_id' => $remoteLink->id];
        $batch = $issuer->issue($source, $issuer->loginKey($request->session(), 'remote'), $now, 1);
        if ($batch->limitReached) {
            $this->audit->challengeLimitReached($source, $batch->unused, $request->ip());

            return $this->rejected($request, $remoteLink, $student->id, 'busy', CheckinReply::of(
                CheckinResult::Busy,
                'この端末で、使い終わっていない確認が多すぎるため、いまは進めません。しばらく待ってから、もう一度お願いします。',
            ));
        }

        // 使い捨ての値と、求める動作（使わない設定なら null）
        return CheckinResource::reply(CheckinReply::of(CheckinResult::Ready, 'カメラに顔を向けてください。')->with([
            'challenge_nonce' => $batch->challenges[0]['nonce'] ?? null,
            'challenge_action' => $batch->challenges[0]['action'] ?? null,
        ]));
    }

    // 顔認証（セッションの生徒の顔とだけ比べる）→ 一致したら記録する
    public function store(RemoteCheckinRequest $request, RemoteLink $remoteLink, MatchFace $matchFace, RecordAttendance $record): JsonResponse
    {
        $receivedAt = $this->checkinTime->now(); // このリクエストの「今」は1回だけ取る
        $subject = $this->subjectOf($remoteLink);
        $date = $this->lessonDate($remoteLink);
        $source = ['remote_link_id' => $remoteLink->id]; // だれの受付か（照合ログ・出席の記録に残す）
        $client = $request->clientInfo($remoteLink->id);  // 照合ログに残す、送ってきた端末の情報

        // 0. 学籍番号とキーワードが合った生徒（セッションが切れた・別の出席URLの画面から送った ときは、最初からやり直してもらう）
        $studentId = $request->session()->get(self::SESSION_KEY.$remoteLink->id);
        $student = is_int($studentId)
            ? Student::query()->whereKey($studentId)->where('is_active', true)->first()
            : null;
        if ($student === null) {
            return $this->rejected($request, $remoteLink, null, 'restart', CheckinReply::of(
                CheckinResult::Restart,
                '最初から、学籍番号とキーワードを入れ直してください。',
            ));
        }

        // 1. 判定に使う時刻
        //    送り直し（同じ request_id の最初の送信が、この出席URLから届いていた）なら、最初の送信が届いた時刻
        //    最初の送信は、受付時間・授業・受講者を確かめてから照合しているので、ここでは確かめ直さない
        //    （返事だけが回線で失われて、送り直しが受付時間を過ぎて届いたときに「受付は終わりました」と出さないように）
        //    中身が最初の送信と同じか（特徴量・使い捨ての値・同じ生徒）は、MatchFace の手順 0 が確かめる（違えば 409）
        $captured = $this->checkinTime->resolve(null, $receivedAt);
        $first = $matchFace->firstLog($request->requestId(), $source);
        $occurred = $this->checkinTime->resent($captured, $first);

        if ($first === null) {
            // 2. 受付時間か・授業があるか・受講者か（学籍番号を入れたあとで、時間が過ぎた・授業変更が入ったとき）
            if (! $remoteLink->window()->isOpenAt($occurred->at)) {
                return $this->rejected($request, $remoteLink, $student->id, 'closed', CheckinReply::of(CheckinResult::Closed, $this->closedMessage($remoteLink, $receivedAt)));
            }
            if (! $this->lessonGate->hasRemoteLesson($subject, $date, $remoteLink->period)) {
                return $this->rejected($request, $remoteLink, $student->id, 'no_lesson', $this->noLessonReply($remoteLink));
            }
            if (! $this->lessonGate->takesRemoteLesson($student, $subject, $date, $remoteLink->period)) {
                return $this->rejected($request, $remoteLink, $student->id, 'not_enrolled', LessonGate::notEnrolledReply());
            }
        }

        // 3. 使い捨ての値 → なりすまし対策 → 照合 → 使い回しの検知 → 照合ログ（MatchFace）
        //    学籍番号の生徒を「入校証の持ち主」として渡す（その生徒の写真と、比べる相手の写真を比べる verify）
        //    比べる相手は、この授業の受講者と、そのそっくりさん（先生の受付の、入校証ありのときと同じ）
        $candidates = array_values(array_diff(
            $this->lookalikes->withLookalikes($this->lessonGate->rosterIds($subject, $date)),
            [$student->id],
        ));
        $match = $matchFace->handle(
            $request->faceSubmission(),
            $student,
            $candidates,
            $source,
            $first === null ? $occurred : $captured, // 送り直しの期限は、この送信が届いた時刻で確かめる（MatchFace::firstLog()）
            $client,
        );
        if ($match->status !== FaceMatchStatus::Matched || $match->student === null) {
            $this->audit->remoteRejected($match->status->value, $remoteLink->id, $student->id, $request->ip(), $client['user_agent']);

            return CheckinResource::reply($this->faceRejected($match));
        }

        // 4. 記録（方法は URL。受付時間の中は出席。再送は「記録しました」、先に記録済みなら「記録済み」）
        $outcome = $record->handle(
            $student,
            [new LessonSlot($subject, $remoteLink->period, $remoteLink->window())],
            AttendanceMethod::Url,
            $occurred,
            $request->requestId(),
            $source,
            $match->log?->id,
        );

        // 5. 受け付けている間に、先生がこの出席URLを別のコマに変えていたら、つながりを外す
        // 6. 同じ端末から、この出席URLでほかの生徒も記録していたら「要確認」を付ける（生徒への返事には出さない）
        // 7. 同じ接続元で、キーワードの間違いが続いている間に、はじめてのブラウザで記録したら「要確認」を付ける（WrongKeywords）
        // 8. このブラウザの整理券を、出席できたブラウザのものに替える（次からは、nginx の接続元ごとの合計では数えない。RemoteTicket）
        if ($outcome->recorded !== []) {
            if (! $this->detachIfMoved($remoteLink, $outcome)) {
                $this->flagSharedDevice($remoteLink, $client['device_hash']);
            }
            if (! ($this->tickets->read($request)['known'] ?? false) && $this->wrongKeywords->tooMany($remoteLink, $request->ip())) {
                Attendance::query()
                    ->whereKey(array_map(static fn (array $row): int => $row['attendance']->id, $outcome->recorded))
                    ->update(['needs_review' => true]);
            }

            return CheckinResource::reply(CheckinResponse::from($outcome))->withCookie($this->tickets->issue(known: true));
        }

        return CheckinResource::reply(CheckinResponse::from($outcome));
    }

    /**
     * 受け付けている間に、先生がこの出席URLを別のコマ（授業・日付・時限）に変えていたら、いま作った記録から出席URLを外す。外したら true
     *   記録そのものは、生徒が受け付けたコマの出席として正しいので残す。出席URLだけが、別のコマのものになっている
     *   （外さないと、変えたあとのコマの出席URLの一覧に、別のコマの記録が出てしまう。どの出席URLで照合したかは、照合ログに残る）
     *   記録を作ったあとで確かめる：記録があれば、先生はもうコマを変えられない（Teacher\RemoteLinkController::update()）ので、
     *   ここで変わっていなければ、このあとで変わることもない
     */
    private function detachIfMoved(RemoteLink $link, CheckinOutcome $outcome): bool
    {
        $current = RemoteLink::query()->find($link->id);
        if ($current === null || $current->isForLesson($link->subject_id, $link->date, $link->period)) {
            return false; // 変わっていない（授業ごと消えたときは、外部キーが外している）
        }

        Attendance::query()
            ->whereKey(array_map(static fn (array $row): int => $row['attendance']->id, $outcome->recorded))
            ->where('remote_link_id', $link->id)
            ->update(['remote_link_id' => null]);

        return true;
    }

    /**
     * 同じ出席URLで、同じ端末（端末の目印 device_hash が同じ）から2人以上の生徒が記録していたら、その全員の出席に「要確認」を付ける
     *   「友達のスマホで代わりに記録する」を、先生が出席一覧の「要確認」で確かめられるようにする
     *   どちらが代わりに記録したかはわからないので、どちらにも付ける。先生が「確認済みにする」で外せる（ConfirmReviews）
     *   先生が表から変えた記録（方法が手動になったもの）と、もう確認済みにした記録には付けない
     *     （送り直しや、同じ端末からの3人目の記録のたびに、確認済みの記録まで「要確認」に戻さないように）
     *   IP アドレスは目印にしない（教室で使うと、全員が学校の同じ IP アドレスになるため）
     *   記録を作ったあとで数えるので、同じ端末から同時に2人が送っても、あとに数えた方が2人とも見つける
     */
    private function flagSharedDevice(RemoteLink $link, ?string $deviceHash): void
    {
        if ($deviceHash === null) {
            return;
        }

        $ids = Attendance::query()
            ->join('match_logs', 'match_logs.id', '=', 'attendances.match_log_id')
            ->where('attendances.remote_link_id', $link->id)
            ->where('attendances.method', AttendanceMethod::Url)
            ->where('match_logs.device_hash', $deviceHash)
            ->get(['attendances.id', 'attendances.student_id']);
        if ($ids->pluck('student_id')->unique()->count() < 2) {
            return;
        }

        // 先に付ける記録を読んでから、主キーで付ける（1つの UPDATE … NOT EXISTS にしない）
        //   UPDATE の中で attendance_changes を調べると、その索引の隙間までロックする。先生が同時に「確認済みにする」・表から変えると、
        //   先生の側は 出席の行 → attendance_changes の順にロックするので、お互いに待ち合ってデッドロックになる
        //   読んでから付けるまでの間に先生が確認した記録には、もう一度「要確認」が付くことがある（もう一度確認すればよい。出欠は変わらない）
        $targets = Attendance::query()
            ->whereKey($ids->pluck('id')->all())
            ->where('needs_review', false)
            ->whereNotExists(static fn (QueryBuilder $reviewed): QueryBuilder => $reviewed
                ->selectRaw('1')
                ->from('attendance_changes')
                ->whereColumn('attendance_changes.student_id', 'attendances.student_id')
                ->whereColumn('attendance_changes.subject_id', 'attendances.subject_id')
                ->whereColumn('attendance_changes.date', 'attendances.date')
                ->whereColumn('attendance_changes.period', 'attendances.period')
                ->where('attendance_changes.action', AttendanceChange::ACTION_REVIEW)
                // 記録を消して取り直したときは、前の記録の確認を引き継がない
                ->whereColumn('attendance_changes.created_at', '>=', 'attendances.created_at'))
            ->orderBy('id')
            ->pluck('id')
            ->all();
        if ($targets !== []) {
            Attendance::query()->whereKey($targets)->where('needs_review', false)->update(['needs_review' => true]);
        }
    }

    // 学籍番号かキーワードが違う・受講者でないときの返事（どれかは教えない）
    private static function invalidReply(): CheckinReply
    {
        return CheckinReply::of(CheckinResult::Invalid, '学籍番号かキーワードが違うか、この授業の受講者ではありません。');
    }

    // 顔認証で記録まで進まなかったときの返事（生徒の名前は返さない。学籍番号を入れただけの人に、名前がわからないように）
    private function faceRejected(FaceMatchOutcome $match): CheckinReply
    {
        $message = match ($match->status) {
            FaceMatchStatus::Spoof => '写真や画面ではなく、本人がカメラに顔を向けてください。',
            FaceMatchStatus::Mismatch, FaceMatchStatus::Unknown => '顔が一致しませんでした。学籍番号を確かめて、もう一度お願いします。',
            FaceMatchStatus::Replay => '本人を確認できませんでした。もう一度お願いします。',
            FaceMatchStatus::ChallengeFailed => $match->challengeFailure?->message() ?? '確認できませんでした。もう一度お願いします。',
            FaceMatchStatus::Matched => throw new \LogicException('一致したときは faceRejected() を使わない'),
        };

        return CheckinReply::of($match->status->toCheckinResult(), $message);
    }

    // 断ったときの返事（受付の監査ログにも残す）
    private function rejected(Request $request, RemoteLink $link, ?int $studentId, string $reason, CheckinReply $reply): JsonResponse
    {
        $userAgent = $request->userAgent();
        $this->audit->remoteRejected($reason, $link->id, $studentId, $request->ip(), $userAgent === null ? null : mb_substr($userAgent, 0, 255));

        return CheckinResource::reply($reply);
    }

    private function closedMessage(RemoteLink $link, CarbonImmutable $now): string
    {
        // 受付時間の外のときだけ呼ぶので、始まっていれば終わっている（前の日の出席URLも、終わっている）
        $when = "{$link->lessonLabel()} {$link->timeLabel()}";

        return $link->window()->hasOpened($now)
            ? "受付は終わりました（{$when}）。出席は先生に伝えてください。"
            : "受付は {$when} からです。";
    }

    private function noLessonReply(RemoteLink $link): CheckinReply
    {
        return LessonGate::noLessonReply($link->lessonLabel(), '先生に確かめてください。');
    }

    private function lessonDate(RemoteLink $link): CarbonImmutable
    {
        return CarbonImmutable::parse($link->date, config()->string('app.timezone'))->startOfDay();
    }

    // 出席URLの授業（授業を消すと出席URLも消えるので、ないことはない）
    private function subjectOf(RemoteLink $link): Subject
    {
        return $link->subject ?? abort(404);
    }
}
