<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Http\Requests\Remote\RemoteIdentifyRequest;
use App\Services\Auth\KnownDevices;
use Illuminate\Http\Request;

/**
 * 出席URLで、その学籍番号の出席を記録できたことがあるブラウザを見分ける（回数制限。AppServiceProvider の remote-identify・remote-checkin）
 *   教室では、生徒みんなが学校の同じ接続元（IP）から送るので、だれか1人がわざと送り続けると、
 *   接続元で数える枠（学籍番号＋接続元・出席URL＋接続元）を使い切って、ほかの生徒も受け付けられなくなる
 *   （管理者が緩めても（RemoteLimitRelief）、また使い切られる）
 *   そこで、一度出席できたブラウザは、ログインしたことがある端末と同じく（KnownDevices。暗号化したクッキー）、
 *   接続元の枠では数えずに、学籍番号ごとの枠で数える
 *
 *   ・別の枠で数えるのは、クッキーに入っている学籍番号で送ったときだけ（自分のブラウザから、ほかの人の学籍番号を試す分は、接続元の枠のまま）
 *   ・枠は、ブラウザごとではなく学籍番号ごと：クッキーを消しては出席し直して、ブラウザの数だけ枠を増やすことはできない
 *     ほかの人がこの枠を使い切ることもできない（クッキーは、キーワードと顔認証を通ったブラウザにしか付かない）
 *   ・このクッキーがあっても、キーワードと顔認証は、いつもどおり確かめる
 *   顔認証の手順（store）には学籍番号が送られてこないので、1つ目の手順（identify）が通ったときに、出席URLごとにセッションに入れておく
 */
final readonly class KnownStudentBrowser
{
    private const GUARD = 'remote'; // KnownDevices の種類（教師・管理者・カメラのログインとは混ざらない）

    private const SESSION_KEY = 'remote_checkin_known.'; // 後ろに出席URLの乱数を付ける

    public function __construct(private KnownDevices $devices) {}

    /**
     * 1つ目の手順（学籍番号とキーワード）：この学籍番号で出席したことがあるブラウザなら、数えるときの学籍番号（なければ null）
     *
     * @param  string  $studentNumber  送られてきた学籍番号（入力のチェックの前なので、書き方はそろっていない）
     */
    public function identifying(Request $request, string $studentNumber): ?string
    {
        $number = self::normalize($studentNumber);

        return $number !== '' && $this->devices->find($request, self::GUARD, $number) !== null ? $number : null;
    }

    // 1つ目の手順が通った：顔認証の手順（checkingIn()）で、同じように数えられるようにしておく
    public function identified(Request $request, string $token, string $studentNumber): void
    {
        $number = $this->identifying($request, $studentNumber);
        if ($number === null) {
            $request->session()->forget(self::SESSION_KEY.$token);
        } else {
            $request->session()->put(self::SESSION_KEY.$token, $number);
        }
    }

    // 2つ目の手順（顔認証）：出席したことがあるブラウザなら、数えるときの学籍番号（なければ null）
    public function checkingIn(Request $request, string $token): ?string
    {
        $number = $request->session()->get(self::SESSION_KEY.$token);

        return is_string($number) && $number !== '' ? $number : null;
    }

    // 出席を記録できた：このブラウザに、この学籍番号を覚えさせる（返事にクッキーを付ける）
    public function remember(Request $request, string $studentNumber): void
    {
        $this->devices->remember($request, self::GUARD, self::normalize($studentNumber));
    }

    // 学籍番号のそろえ方（全角・半角と、大文字・小文字を区別しない）
    public static function normalize(string $studentNumber): string
    {
        return mb_strtolower(RemoteIdentifyRequest::normalizeNumber($studentNumber));
    }
}
