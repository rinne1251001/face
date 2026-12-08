@extends('layouts.app')
@section('title', $card->exists ? '入校証の編集' : '入校証の追加')
@section('content')

    <main class="main">
        <div class="content-wrapper">
            <form method="POST" action="{{ $card->exists ? route('admin.cards.update', $card) : route('admin.cards.store') }}">
                @csrf
                @if ($card->exists)
                    @method('PUT')
                @endif
                <div>
                    <label for="student_id">生徒の名前</label>
                    <select id="student_id" name="student_id" required>
                        @foreach ($students as $student)
                            <option value="{{ $student->id }}" @selected((int) old('student_id', $card->student_id) === $student->id)>{{ $student->name }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label for="idm">IDm</label>
                    <input id="idm" name="idm" value="{{ old('idm', $card->idm) }}" required>
                </div>

                <div>
                    <label class="checkbox">
                        <input type="checkbox" id="is_active" name="is_active" value="1" @checked(session()->hasOldInput() ? old('is_active') : $card->is_active)>
                        <svg><use href="#check" /></svg>
                        有効かどうか
                    </label>
                </div>
                

                @if ($errors->any())
                    <ul>
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                @endif

                <button>保存</button>
            </form>
        </div>
    </main>

@endsection