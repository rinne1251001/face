<?php

declare(strict_types=1);

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * 受付のキー（request_id）が、別の受付ですでに使われている（409）
 *   照合ログ（MatchFace）とタッチの記録（ResolveCardTouch）で同じ文にする
 *   端末は 409 を送り直さず、「記録されなかった受付」の一覧に残す（face-checkin.js）
 */
final class RequestIdConflict extends ConflictHttpException
{
    public function __construct()
    {
        parent::__construct('この受付のキー（request_id）は、別の受付で使われています。ページを再読み込みしてください。');
    }
}
