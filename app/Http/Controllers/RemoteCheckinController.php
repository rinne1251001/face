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
use App\Models\RemoteLink;
use App\Models\Student;
use App\Models\Subject;
use App\Services\Checkin\ChallengeIssuer;
use App\Services\Checkin\CheckinAudit;
use App\Services\Checkin\CheckinReply;
use App\Services\Checkin\CheckinResponse;
use App\Services\Checkin\CheckinResult;
use App\Services\Checkin\CheckinTime;
use App\Services\Checkin\LessonSlot;
use App\Services\Checkin\SubjectLessonCache;
use App\Services\Face\FaceLookalikes;
use App\Services\LessonRoster;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

// 出席URL（/remote/{token}。App\Models\RemoteLink）：生徒が自分の端末で出席を記録する。ログインはいらない
//   流れ：画面を開く（show）→ 学籍番号とキーワード（identify）→ 顔認証（store）
//     identify … 受付時間か → 学籍番号とキーワードが合うか → その日のその時限に授業があるか → 受講者か → 記録済みか
//                すべて通れば、生徒をセッションに入れて、使い捨ての値を1つ発行する（このあとの顔認証で使う）
//                生徒の名前は、まだ返さない（キーワードを知っている人が、学籍番号から名前を調べられないように）
//     store    … セッションの生徒の顔とだけ比べる（入校証ありの受付と同じ MatchFace の verify。学籍番号は、入校証の代わり）
//                一致したら、記録の方法を URL（AttendanceMethod::Url）にして記録する。名前を返すのはここ
//   受付時間は、先生が出席URLごとに決めた時間（教室のカメラの受付時間とは別）。受付時間の中は出席（RemoteLink::window()）
//   判定に使う時刻は、サーバーに届いた時刻（生徒の端末の時計は使わない。端末に受付をためておく仕組みもない）
//   監査：照合ログに、送ってきた端末の IP アドレスとブラウザも残す（断った照合も含む）。
//         照合ログに残らない断り（学籍番号・キーワードの間違いなど）は、受付の監査ログに残す（CheckinAudit::remoteRejected()）
//   回数制限は、ルートの throttle:remote-identify（学籍番号ごと・接続元ごと）と throttle:remote-checkin（接続元ごと）
class RemoteCheckinController extends Controller
{
    // セッションに入れる、学籍番号とキーワードが合った生徒（後ろに出席URLの id を付ける）
    private const SESSION_KEY = 'remote_checkin.';

    public function __construct(
        private readonly CheckinTime $checkinTime,
        private readonly SubjectLessonCache $subjectLessons,
        private readonly LessonRoster $roster,
        private readonly FaceLookalikes $lookalikes,
        private readonly CheckinAudit $audit,
    ) {}

    // 受付の画面（検索結果に出ないように、noindex を付ける）
    public function show(RemoteLink $remoteLink): Response
    {
        $now = $this->checkinTime->now();
        $window = $remoteLink->window();

        return response()
            ->view('remote.checkin', [
                'link' => $remoteLink,
                'subject' => $this->subjectOf($remoteLink),
                'open' => $window->isOpenAt($now),      // いま受け付けているか
                'ended' => $window->hasClosed($now),    // 受付が終わったか
            ])
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    // 学籍番号とキーワード（合っていれば、顔認証に進む）
    public function identify(RemoteIdentifyRequest $request, RemoteLink $remoteLink, ChallengeIssuer $issuer): JsonResponse
    {
        $now = $this->checkinTime->now();
        $subject = $this->subjectOf($remoteLink);

        // 1. 受付時間か（学籍番号・キーワードを確かめる前に断る。受付時間の外には、合っているかどうかも教えない）
        if (! $remoteLink->window()->isOpenAt($now)) {
            return $this->rejected($request, $remoteLink, null, 'closed', CheckinResult::Closed->value, $this->closedMessage($remoteLink, $now));
        }

        // 2. 学籍番号とキーワード（どちらが違っていても同じ返事。停止中の生徒は、学籍番号が違うのと同じ扱い）
        $student = Student::query()
            ->where('student_number', $request->studentNumber())
            ->where('is_active', true)
            ->first();
        $keywordOk = $remoteLink->keywordMatches($request->keyword());
        if ($student === null || ! $keywordOk) {
            return $this->rejected($request, $remoteLink, null, 'invalid', 'invalid', '学籍番号かキーワードが違います。');
        }

        // 3. その日のその時限に、この授業があるか（出席URLを発行したあとで、休校・授業変更が入ったとき）
        if (! $this->hasLesson($remoteLink, $subject)) {
            return $this->rejected($request, $remoteLink, $student->id, 'no_lesson', CheckinResult::Closed->value, $this->noLessonMessage($remoteLink));
        }

        // 4. この時限のこの授業の受講者か（受講者でない・休学中・退学済み・クラスの授業変更で受けない）
        if (! $this->takes($student, $subject, $remoteLink)) {
            return $this->rejected($request, $remoteLink, $student->id, 'not_enrolled', CheckinResult::NotEnrolled->value, 'この授業の受講者ではありません。先生に確かめてください。');
        }

        // 5. もう記録があれば、顔認証はしない（教室のカメラ・先生の受付・手動で記録済み、またはこの出席URLで記録済み）
        $existing = Attendance::query()
            ->where('student_id', $student->id)
            ->where('subject_id', $subject->id)
            ->where('date', $remoteLink->date)
            ->where('period', $remoteLink->period)
            ->first();
        if ($existing !== null) {
            return response()->json([
                'result' => CheckinResult::Already->value,
                'message' => "この授業はもう記録されています（{$existing->statusLabel()}）。",
            ]);
        }

        // 6. 顔認証へ：生徒をセッションに入れて、使い捨ての値を1つ発行する
        //    まだ使われていない値は、出席URL・ブラウザのセッションごとに数える（多すぎると 0 個。ChallengeIssuer::issue()）
        $request->session()->put(self::SESSION_KEY.$remoteLink->id, $student->id);
        $challenges = $issuer->issue(['remote_link_id' => $remoteLink->id], $issuer->loginKey($request->session(), 'remote'), $now, 1);
        if ($issuer->enabled() && $challenges === []) {
            return response()->json(['result' => 'retry', 'message' => '混み合っています。少し待ってから、もう一度お願いします。']);
        }

        return response()->json([
            'result' => CheckinResult::Ready->value,
            'message' => 'カメラに顔を向けてください。',
            'challenge' => isset($challenges[0]) ? ['nonce' => $challenges[0]['nonce'], 'action' => $challenges[0]['action']] : null,
        ]);
    }

    // 顔認証（セッションの生徒の顔とだけ比べる）→ 一致したら記録する
    public function store(RemoteCheckinRequest $request, RemoteLink $remoteLink, MatchFace $matchFace, RecordAttendance $record): JsonResponse
    {
        $receivedAt = $this->checkinTime->now(); // このリクエストの「今」は1回だけ取る
        $occurred = $this->checkinTime->resolve(null, $receivedAt); // 判定に使う時刻は、サーバーに届いた時刻
        $subject = $this->subjectOf($remoteLink);
        $source = ['remote_link_id' => $remoteLink->id]; // だれの受付か（照合ログ・出席の記録に残す）

        // 0. 学籍番号とキーワードが合った生徒（セッションが切れた・別の出席URLの画面から送った ときは、最初からやり直してもらう）
        $studentId = $request->session()->get(self::SESSION_KEY.$remoteLink->id);
        $student = is_int($studentId)
            ? Student::query()->whereKey($studentId)->where('is_active', true)->first()
            : null;
        if ($student === null) {
            return $this->rejected($request, $remoteLink, null, 'restart', 'restart', '最初から、学籍番号とキーワードを入れ直してください。');
        }

        // 1. 受付時間か・授業があるか・受講者か（学籍番号を入れたあとで、時間が過ぎた・授業変更が入ったとき）
        if (! $remoteLink->window()->isOpenAt($occurred->at)) {
            return $this->rejected($request, $remoteLink, $student->id, 'closed', CheckinResult::Closed->value, $this->closedMessage($remoteLink, $receivedAt));
        }
        if (! $this->hasLesson($remoteLink, $subject)) {
            return $this->rejected($request, $remoteLink, $student->id, 'no_lesson', CheckinResult::Closed->value, $this->noLessonMessage($remoteLink));
        }
        if (! $this->takes($student, $subject, $remoteLink)) {
            return $this->rejected($request, $remoteLink, $student->id, 'not_enrolled', CheckinResult::NotEnrolled->value, 'この授業の受講者ではありません。先生に確かめてください。');
        }

        // 2. 使い捨ての値 → なりすまし対策 → 照合 → 使い回しの検知 → 照合ログ（MatchFace）
        //    学籍番号の生徒を「入校証の持ち主」として渡す（その生徒の写真と、比べる相手の写真を比べる verify）
        //    比べる相手は、この授業の受講者と、そのそっくりさん（先生の受付の、入校証ありのときと同じ）
        $candidates = array_values(array_diff(
            $this->lookalikes->withLookalikes(array_keys($this->roster->studentsOn($subject, $this->lessonDate($remoteLink)))),
            [$student->id],
        ));
        $match = $matchFace->handle($request->faceSubmission(), $student, $candidates, $source, $occurred, $request->clientInfo());
        if ($match->status !== FaceMatchStatus::Matched || $match->student === null) {
            $this->audit->remoteRejected($match->status->value, $remoteLink->id, $student->id, $request->ip(), $request->clientInfo()['user_agent']);

            return CheckinResource::reply($this->faceRejected($match));
        }

        // 3. 記録（方法は URL。受付時間の中は出席。再送は「記録しました」、先に記録済みなら「記録済み」）
        $outcome = $record->handle(
            $student,
            [new LessonSlot($subject, $remoteLink->period, $remoteLink->window())],
            AttendanceMethod::Url,
            $occurred,
            $request->requestId(),
            $source,
            $match->log?->id,
        );

        return CheckinResource::reply(CheckinResponse::from($outcome));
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
    private function rejected(Request $request, RemoteLink $link, ?int $studentId, string $reason, string $result, string $message): JsonResponse
    {
        $userAgent = $request->userAgent();
        $this->audit->remoteRejected($reason, $link->id, $studentId, $request->ip(), $userAgent === null ? null : mb_substr($userAgent, 0, 255));

        return response()->json(['result' => $result, 'message' => $message]);
    }

    private function closedMessage(RemoteLink $link, CarbonImmutable $now): string
    {
        // 受付時間の外のときだけ呼ぶので、始まっていれば終わっている（前の日の出席URLも、終わっている）
        $when = "{$link->lessonLabel()} {$link->timeLabel()}";

        return $link->window()->hasOpened($now)
            ? "受付は終わりました（{$when}）。出席は先生に伝えてください。"
            : "受付は {$when} からです。";
    }

    private function noLessonMessage(RemoteLink $link): string
    {
        return "{$link->lessonLabel()}に、この授業はありません（休校・授業変更など）。先生に確かめてください。";
    }

    // その日のその時限に、この授業があるか（祝日・休校・授業の期間・全クラスが授業変更でやめた時限なら、ない。出席受付と同じ）
    private function hasLesson(RemoteLink $link, Subject $subject): bool
    {
        return in_array($link->period, $this->subjectLessons->periodsOn($subject, $this->lessonDate($link)), true);
    }

    // この生徒が、その日のその時限にこの授業を受けるか（受講者・休学中か・クラスの授業変更。LessonRoster::takes()）
    private function takes(Student $student, Subject $subject, RemoteLink $link): bool
    {
        return $this->roster->takes($student, $subject, $this->lessonDate($link), $link->period);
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