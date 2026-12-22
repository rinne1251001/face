<?php

declare(strict_types=1);

namespace App\Services\Checkin;

// 受付の結果（画面に返す result の値）。先生の受付・教室のカメラの受付・出席URLで、返事の result はすべてこの値のどれか
//   face-checkin.js の RESULT_VIEW / RESULT_NOTICE / addLog() のキーと同じにする（出席URLだけの値は remote-checkin.js）
enum CheckinResult: string
{
    // 記録まで進んだとき
    case Recorded = 'recorded';        // 今回の受付で記録した（同じ request_id の再送も含む）
    case Already = 'already';          // 先に別の受付や手動で記録済みだった
    case Closed = 'closed';            // どの授業も受付時間の外だった（端末の時刻でも、サーバーに届いた時刻でも）
    case Expired = 'expired';          // 届いたのが遅すぎた（max_delayed_seconds を超えた・別の日の打刻）。いまの時限には記録しない
    case Revised = 'revised';          // この受付の記録を、先生が手動で変えた・消していた（端末にたまっていた送り直し。記録し直さない）

    // 入校証をかざしたあと、顔認証へ進む
    case Ready = 'ready';

    // 受け付けなかったとき（カメラの状態）
    case Paused = 'paused';            // 一時停止中
    case ModeChanged = 'mode_changed'; // 画面の受付の方法が、サーバーの状態と違う

    // 受け付けなかったとき（入校証）
    case UnknownCard = 'unknown_card'; // 登録されていない（または使えない）入校証
    case CardInactive = 'card_inactive'; // 使用停止中の入校証・停止中の生徒

    // 受け付けなかったとき（生徒は分かった）
    case NotEnrolled = 'not_enrolled'; // いまの授業の受講者ではない

    // 顔認証で断ったとき（App\Actions\Checkin\FaceMatchStatus から変わる）
    case Mismatch = 'mismatch';        // 入校証の持ち主の顔と一致しなかった
    case Unknown = 'unknown';          // 登録済みの生徒と一致しなかった
    case Spoof = 'spoof';              // なりすまし対策で断った
    case Replay = 'replay';            // 前に送られた特徴量の使い回し
    case ChallengeFailed = 'challenge_failed'; // サーバーが発行した使い捨ての値・動作の確認が合わなかった
    // 出席URL（RemoteCheckinController）だけで使う。画面は remote-checkin.js
    case Invalid = 'invalid';          // 学籍番号かキーワードが違う、またはこの授業の受講者ではない（どれかは教えない）
    case NoFace = 'no_face';           // 顔写真が登録されていない（顔認証に進めない）
    case Restart = 'restart';          // 学籍番号とキーワードから、やり直してもらう（セッションが切れた など）
    case Busy = 'busy';                // 使い捨ての値を出せない（まだ使っていない値が多すぎる）。少し待って、やり直してもらう

    // 教室のカメラ・先生の受付で、出席を記録しないで断った結果か（受付の監査ログに残す。CheckinAudit::refused()）
    //   顔認証で断った結果（mismatch・unknown・spoof・replay）は照合ログに、challenge_failed は別の監査ログに残るので、ここには入れない
    public function isRefused(): bool
    {
        return match ($this) {
            self::Closed, self::Expired, self::Revised, self::Paused, self::ModeChanged,
            self::UnknownCard, self::CardInactive, self::NotEnrolled => true,
            default => false,
        };
    }
}
