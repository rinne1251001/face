@extends('layouts.app')
@section('title', $room->exists ? '教室の編集' : '教室の追加')
@section('content')

    <main class="main">
        <div class="content-wrapper">
            <div class="page-header">
                <h1>{{ $room->exists ? '教室の編集' : '教室の追加' }}</h1>
            </div>

            <form class="form" method="POST" action="{{ $room->exists ? route('admin.rooms.update', $room) : route('admin.rooms.store') }}">
                @csrf
                @if ($room->exists)
                    @method('PUT')
                @endif
                
                <div class="form-grid">
                    <div>
                        <div class="input">
                            <label for="name">教室名</label>
                            <input id="name" name="name" value="{{ old('name', $room->name) }}" required>
                        </div>
                        @foreach ($errors->get('name') as $message)
                            <p class="input-error">{{ $message }}</p>
                        @endforeach
                    </div>

                    <div>
                        <div class="input">
                            <label for="floor">階</label>
                            <select class="selectbox" id="floor" name="floor" required>
                                {{-- 地下1階〜20階（0階はない）。コントローラーのチェックと同じ範囲 --}}
                                @foreach (range(-1, 9) as $f)
                                    @continue($f === 0)
                                    <option value="{{ $f }}" @selected((int) old('floor', $room->floor ?? 1) === $f)>{{ $f < 0 ? '地下'.abs($f).'階' : $f.'階' }}</option>
                                @endforeach
                            </select>
                        </div>
                        @foreach ($errors->get('floor') as $message)
                            <p class="input-error">{{ $message }}</p>
                        @endforeach
                    </div>
                </div>

                <button class="btn">保存</button>
            </form>
        </div>
    </main>

@endsection