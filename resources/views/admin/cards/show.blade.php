@extends('layouts.app')
@section('title', $card->idm)
@section('content')

    <main class="main">
        <div class="content-wrapper">

            <p>この入校証の名前は{{ $card->idm }}</p>


        </div>
    <main>

@endsection