<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\UsesClock;
use App\Http\Controllers\Controller;
use App\Models\RemoteLink;
use App\Services\Checkin\CheckinAudit;
use App\Services\Checkin\RemoteLimitRelief;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Psr\Clock\ClockInterface;

// 出席URLの回数制限を、しばらくの間だけ緩める・もとに戻す（管理者のみ。RemoteLimitRelief）
//   だれかがわざと送り続けて、同じ学校の生徒みんなが受け付けられなくなったとき（429）に使う
//   出席URLの発行・編集は、先生の画面（Teacher\RemoteLinkController）。ここでは URL もキーワードも出さない
//   だれが・いつ緩めたかは、受付の監査ログに残す（CheckinAudit::remoteLimitRelief()）
class RemoteLinkController extends Controller
{
    use UsesClock; // now()（いまの時刻は、受付と同じ時計から）

    public function __construct(
        private readonly RemoteLimitRelief $relief,
        private readonly CheckinAudit $audit,
        protected readonly ClockInterface $clock,
    ) {}

    // 今日の出席URL（時限の順）
    public function index(): View
    {
        $now = $this->now();
        $links = RemoteLink::query()
            ->where('date', $now->toDateString())
            ->with(['subject', 'teacher'])
            ->orderBy('period')
            ->orderBy('id')
            ->get();

        return view('admin.remote-links.index', [
            'links' => $links,
            'now' => $now,
            'reliefs' => $links->mapWithKeys(fn (RemoteLink $link): array => [$link->id => $this->relief->until($link->token)])->all(), // 出席URLの ID => いつまで緩めているか（緩めていなければ null）
            'minutes' => $this->relief->minutes(),
            'multiplier' => $this->relief->multiplier(),
        ]);
    }

    public function relieve(Request $request, RemoteLink $remoteLink): RedirectResponse
    {
        $until = $this->relief->start($remoteLink->token);
        $this->recordRelief($request, $remoteLink, $until);

        return redirect()->route('admin.remote-links.index')
            ->with('status', "{$this->nameOf($remoteLink)}の回数制限を、{$until->format('G:i')}まで緩めました。");
    }

    public function restore(Request $request, RemoteLink $remoteLink): RedirectResponse
    {
        $this->relief->stop($remoteLink->token);
        $this->recordRelief($request, $remoteLink, null);

        return redirect()->route('admin.remote-links.index')
            ->with('status', "{$this->nameOf($remoteLink)}の回数制限を、もとに戻しました。");
    }

    private function recordRelief(Request $request, RemoteLink $link, ?CarbonImmutable $until): void
    {
        $adminId = $request->user('admin')?->getAuthIdentifier();
        $this->audit->remoteLimitRelief($link->id, is_int($adminId) ? $adminId : null, $until, $request->ip());
    }

    private function nameOf(RemoteLink $link): string
    {
        return "「{$link->subject?->name}」{$link->period}限の出席URL";
    }
}
