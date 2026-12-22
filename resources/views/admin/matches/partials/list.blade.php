{{-- 照合ログ一覧の表の部分。並び替え・ページ送りのときは、ここだけを Ajax で入れ替える
     照合方法で「入校証」を選んだときは、照合ログ（MatchLog）の代わりに、入校証をタッチした記録（CardRead）が並ぶ --}}
<p class="table-cnt">全{{ $logs->total() }}件</p>

<div class="table-container">
    <table>
        <thead>
            <tr>
                {{-- key はコントローラーの sortColumns() のキー --}}
                @include('partials.sort-header', ['key' => 'created', 'label' => '照合日時'])
                @include('partials.sort-header', ['key' => 'student', 'label' => '生徒'])
                <th>結果</th>
                @include('partials.sort-header', ['key' => 'similarity', 'label' => '類似度'])
                <th>出席記録</th>
                <th>照合者</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($logs as $log)
                {{-- 入校証のタッチの行か（類似度・照合者はない） --}}
                @php $isCard = $log instanceof \App\Models\CardRead; @endphp
                <tr>
                    {{-- 照合日時（かざした・写した時刻。遅れて届いた受付は、届いた時刻も。並び順は、届いた順） --}}
                    <td>@include('admin.partials.captured-time', ['log' => $log, 'format' => 'Y/m/d H:i:s'])</td>

                    {{-- 最も近かった生徒（該当なし・削除済みは null） --}}
                    <td>
                        @if ($log->student)
                            {{ $log->student->name }}
                        @elseif ($log->student_id)
                            削除済み (ID: {{ $log->student_id }})
                        @else
                            該当なし
                        @endif
                    </td>

                    {{-- 結果（なりすましで断った照合は、照合していない。入校証は、登録されている入校証なら成功） --}}
                    @if ($isCard)
                        <td>{{ $log->student_id ? '成功' : '失敗' }}</td>
                    @else
                        <td>{{ $log->spoof ? 'なりすまし疑い' : ($log->accepted ? '成功' : '失敗') }}</td>
                    @endif

                    {{-- 類似度（照合しなかったとき・入校証のタッチは「-」） --}}
                    <td>{{ $isCard || $log->similarity === null ? '-' : number_format($log->similarity * 100, 1).'%' }}</td>

                    {{-- この照合で記録した出席（attendanceリレーション。入校証のタッチは、コントローラーの attachCardAttendances() が付ける） --}}
                    <td>{{ $log->attendance ? '記録あり' : '-' }}</td>

                    {{-- だれの照合か（先生の受付・教室のカメラ・管理者の照合テスト。入校証のタッチは記録していないので「-」） --}}
                    <td>{{ $isCard ? '-' : $log->sourceLabel() }}</td>
                </tr>
            @empty
                <tr>
                    {{-- 絞り込んで0件のときと、まだ1件もないときで、文を変える --}}
                    <td colspan="6">{{ $filtering ? '条件に当てはまる照合ログはありません。' : '照合ログはまだありません。' }}</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>

{{-- ページ送り --}}
@include('partials.pagination', ['paginator' => $logs])