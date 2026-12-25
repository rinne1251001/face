{{-- 通信が止まっている教室のカメラ（管理者のどの画面でも、上に出す。layouts/app.blade.php）
     いま授業がある教室のカメラと、未送信の受付が残っているカメラだけ（App\Services\Checkin\SilentCameras）
     調べられなくても、画面はふだんどおり出す（rescue） --}}
@inject('silentCameras', 'App\Services\Checkin\SilentCameras')
@php($cameras = rescue(fn (): array => $silentCameras->find(), []))
@if ($cameras !== [])
    <div class="checkin-pending" role="status">
        <p>
            <strong>通信が止まっているカメラが{{ count($cameras) }}台あります。</strong>
            {{ collect($cameras)->take(5)->map(fn ($camera) => $camera->classroom->name.'（'.$camera->lastSeenLabel().($camera->pending_count > 0 ? "・未送信{$camera->pending_count}件" : '').'）')->implode('、') }}{{ count($cameras) > 5 ? ' ほか' : '' }}
            <br>パソコンの電源と、回線を確かめてください。未送信の受付は、今日のうちに通信がつながらないと記録できません。
        </p>
        <a class="btn" href="{{ route('admin.cameras.index', ['sort' => 'last_seen']) }}">カメラ一覧</a>
    </div>
@endif
