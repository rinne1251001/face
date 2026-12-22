// 顔認証のときに求める動作（首を左右に向ける・うなずく）の確かめ方
//   先生の受付・教室のカメラ（face-checkin.js）と、出席URL（remote-checkin.js）で同じ基準を使う
//   キーはサーバーの config/school.php の checkin.challenge.actions と同じ
//   角度は analyze() の quality（face-quality.js が求めた yaw・pitch）

export const ACTION_TIMEOUT = 7000; // 求めた動作を待つ時間（ミリ秒）
const ACTION_YAW = 18;              // 左右に向けたとみなす角度（度。正面の判定 face-quality.js の maxYaw 20° と同じくらい）
const ACTION_PITCH = 12;            // うなずいたとみなす角度（度）

// 角度の向き：Human の yaw・pitch の符号と、画面の左右（カメラの映像は鏡のように表示している）の対応
//   教室のカメラで1回ためして、案内と逆なら -1 にする
const YAW_SIGN = 1;
const PITCH_SIGN = 1;

export const ACTION_CHECKS = {
    turn_left: { label: '顔をゆっくり左に向けてください', done: (q) => q.yaw * YAW_SIGN <= -ACTION_YAW },
    turn_right: { label: '顔をゆっくり右に向けてください', done: (q) => q.yaw * YAW_SIGN >= ACTION_YAW },
    nod: { label: 'ゆっくりうなずいてください', done: (q) => q.pitch * PITCH_SIGN >= ACTION_PITCH },
};