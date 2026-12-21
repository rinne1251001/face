@extends('layouts.app')
@section('title', $card->exists ? '入校証の編集' : '入校証の追加')
@section('content')

    <main class="main">
        <div class="content-wrapper">
            <div class="page-header">
                <h1>{{ $card->exists ? '入校証の編集' : '入校証の追加' }}</h1>
            </div>

            <form class="form" method="POST" action="{{ $card->exists ? route('admin.cards.update', $card) : route('admin.cards.store') }}">
                @csrf
                @if ($card->exists)
                    @method('PUT')
                @endif
                <div class="form-grid">
                    <div>
                        <div class="input">
                            <label for="student_id">生徒の名前</label>
                            {{-- 選べるのは、停止中でない生徒だけ（卒業・退学した生徒は出さない。StudentCardController::selectableStudents()）
                                 編集のときは、今の持ち主が停止中でも出す（「（停止中）」と付ける。持ち主のままなら保存できる） --}}
                            <select class="selectbox" id="student_id" name="student_id" required>
                                @foreach ($students as $student)
                                    <option value="{{ $student->id }}" @selected((int) old('student_id', $card->student_id) === $student->id)>{{ $student->name }}{{ $student->is_active ? '' : '（停止中）' }}</option>
                                @endforeach
                            </select>
                        </div>
                        @error('student_id')
                            <p class="input-error">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <div class="input">
                            <label for="idm">IDm</label>
                            <input id="idm" name="idm" value="{{ old('idm', $card->idm) }}" required>
                        </div>
                        @error('idm')
                            <p class="input-error">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label class="checkbox">
                            <input type="checkbox" id="is_active" name="is_active" value="1" @checked(session()->hasOldInput() ? old('is_active') : $card->is_active)>
                            <svg><use href="#check" /></svg>
                            有効かどうか
                        </label>
                    </div>
                </div>

                <button class="btn">保存</button>
            </form>
        </div>
    </main>

@endsection