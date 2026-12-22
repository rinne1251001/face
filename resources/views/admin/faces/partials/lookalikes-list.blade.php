{{-- そっくり一覧の表の部分。並び替え・ページ送りのときは、ここだけを Ajax で入れ替える --}}
<div>
    @if ($similarity === 'high')
        <span class="small">①との類似度は {{ $threshold }} 以上なのに、①と②の類似度の差（margin）が {{ $margin }} より小さく、本人と認められなかった照合</span>
    @elseif ($similarity === 'low')
        <span class="small">いちばん近かった生徒（①）との類似度も {{ $threshold }} より低く、本人と認められなかった照合（margin に関係なく、すべて）</span>
    @else
        <span class="small">本人と認められなかった照合すべて（類似度が {{ $threshold }} 以上で margin が {{ $margin }} より小さかった照合と、類似度が {{ $threshold }} より低かった照合）</span>
    @endif
</div>

<p class="table-cnt">全{{ $logs->total() }}件（計{{ $filteredCounts['students'] }}人）</p>
<div class="table-container">
    <table>
        <thead>
            <tr>
                {{-- key はコントローラーの applySort() に渡している列のキー（名前はフリガナの順） --}}
                @include('partials.sort-header', ['key' => 'student', 'label' => '名前①'])
                @include('partials.sort-header', ['key' => 'second', 'label' => '名前②'])
                <th>顔写真</th>
                @include('partials.sort-header', ['key' => 'margin', 'label' => 'margin'])
                {{-- この2人の組み合わせの何回目か --}}
                @include('partials.sort-header', ['key' => 'nth', 'label' => '回数'])
                @include('partials.sort-header', ['key' => 'created', 'label' => '照合日時'])
            </tr>
        </thead>
        <tbody>
            @forelse ($logs as $log)
                <tr>
                    <td>
                        {{-- いちばん近かった生徒 --}}
                        <a href="{{ route('admin.students.show', $log->student) }}">{{ $log->student->name }}</a>
                        <br><span class="small">{{ $log->student->student_number }}</span>
                    </td>
                    <td>
                        {{-- 2番目に近かった生徒（①と間違われた生徒） --}}
                        @if ($log->secondStudent)
                            <a href="{{ route('admin.students.show', $log->secondStudent) }}">{{ $log->secondStudent->name }}</a>
                            <br><span class="small">{{ $log->secondStudent->student_number }}</span>
                        @else
                            －<br><span class="small">記録なし</span>
                        @endif
                    </td>
                    <td>
                        {{-- ①と②の写真を並べる（押すと、その生徒の写真の追加・削除の画面へ） --}}
                        <div class="sample-container">
                            @foreach (['①' => $log->student, '②' => $log->secondStudent] as $mark => $student)
                                @continue($student === null)
                                @php($sample = $student->faceSamples->first())
                                <figure>
                                    <a href="{{ route('admin.faces.create', $student) }}" title="{{ $student->name }}の顔写真の追加・削除（登録 {{ $student->faceSamples->count() }}枚）">
                                        @if ($sample)
                                            <img src="{{ route('admin.faces.image', $sample) }}" alt="{{ $student->name }}の顔写真" loading="lazy">
                                        @else
                                            <span class="small">写真なし</span>
                                        @endif
                                    </a>
                                    <figcaption class="small">{{ $mark }}</figcaption>
                                </figure>
                            @endforeach
                        </div>
                    </td>
                    <td>
                        {{-- 2位がいない照合（顔の登録が1人だけ）は、margin がない --}}
                        {{ $log->margin === null ? '－' : number_format($log->margin, 3) }}
                        <br><span class="small">類似度 {{ number_format($log->similarity, 3) }}</span>
                    </td>
                    <td>
                        {{-- この2人の組み合わせが、何回目か（①と②が入れ替わっても同じ組み合わせ） --}}
                        {{-- 組み合わせ（pair_key）が入っていない照合は数えられないので「－」（画面全体をエラーにしない） --}}
                        @isset($nth[$log->id])
                            {{ $nth[$log->id] }}回目
                        @else
                            －
                        @endisset
                    </td>
                    <td>
                        @include('admin.partials.captured-time', ['log' => $log, 'format' => 'Y/n/j H:i'])
                        {{-- だれの照合か（先生の受付・教室のカメラ・管理者の照合テスト） --}}
                        <br><span class="small">{{ $log->sourceLabel() }}</span>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="6">
                        @if ($filtering)
                            条件に当てはまる照合はありません。
                        @else
                            @if ($similarity === 'high')
                                margin が {{ $margin }} より小さかった照合はありません。
                            @elseif ($similarity === 'low')
                                類似度が {{ $threshold }} より低かった照合はありません。
                            @else
                                本人と認められなかった照合はありません。
                            @endif
                        @endif
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>

{{-- ページ送り --}}
@include('partials.pagination', ['paginator' => $logs])