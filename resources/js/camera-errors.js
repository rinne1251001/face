// カメラを起動できなかったときの理由を、画面に出す文にする（face-engine.js の startCamera() が使う）
//   ブラウザは、理由を DOMException の name で知らせてくる（navigator.mediaDevices.getUserMedia() が投げる）
//   古い Chrome は、同じ理由に別の名前を使う（TrackStartError など）ので、それも同じ文にする
//   文は、カメラの画面・先生の受付・顔写真の登録・照合テストで、そのまま（または「（…）」の中に入れて）出す

const IN_USE = 'ほかのアプリがカメラを使っているため、カメラを起動できません。'
    + 'Zoom・Teams・カメラアプリなど、カメラを使っているアプリ（ほかのブラウザやタブも）を閉じてから、このページを再読み込みしてください';

const DENIED = 'カメラの使用が許可されていません。'
    + 'アドレスバーの左のアイコンからカメラを「許可」にして、このページを再読み込みしてください';

// パソコンの設定で、ブラウザがカメラを使えないようにしてあるとき（Chrome は NotAllowedError で、message が「Permission denied by system」）
const DENIED_BY_SYSTEM = 'パソコンの設定で、ブラウザがカメラを使えないようになっています。'
    + 'Windows は「設定」→「プライバシーとセキュリティ」→「カメラ」、Mac は「システム設定」→「プライバシーとセキュリティ」→「カメラ」で、'
    + 'ブラウザを許可してから、ブラウザを開き直してください';

const NOT_FOUND = 'カメラが見つかりません。カメラがつながっているか確かめてから、このページを再読み込みしてください';

const MESSAGES = {
    // ほかのアプリが使っている（カメラの故障・ドライバーの不具合でも、この名前になる）
    NotReadableError: IN_USE,
    TrackStartError: IN_USE,
    // このサイトにカメラを許可していない（許可を求める画面で「ブロック」を押した）
    NotAllowedError: DENIED,
    PermissionDeniedError: DENIED,
    SecurityError: DENIED,
    // カメラがない
    NotFoundError: NOT_FOUND,
    DevicesNotFoundError: NOT_FOUND,
    // 求めた映像の大きさ・向きに合うカメラがない
    OverconstrainedError: 'このカメラでは、顔認証に使う映像を取り出せません。別のカメラをつないでから、このページを再読み込みしてください',
    ConstraintNotSatisfiedError: 'このカメラでは、顔認証に使う映像を取り出せません。別のカメラをつないでから、このページを再読み込みしてください',
    // 起動の途中で止まった
    AbortError: 'カメラの起動が途中で止まりました。このページを再読み込みしてください',
};

export function cameraErrorMessage(error) {
    const name = error?.name ?? '';
    if (name === 'NotAllowedError' && /system/i.test(error?.message ?? '')) {
        return DENIED_BY_SYSTEM;
    }

    return MESSAGES[name] ?? `カメラを起動できませんでした（${name || error?.message || '理由が分かりません'}）。このページを再読み込みしてください`;
}