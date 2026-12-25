@extends('layouts.app')
@section('title', 'Batch in use')
@section('content')
    <div class="card">
        <h1>Batch in use</h1>
        <p>{{ $exception->getMessage() }}</p>
        <a class="btn btn-primary" href="{{ route('mdb-workflow.index', ['queue' => 'survey_verification']) }}">Return to verification queue</a>
    </div>
@endsection
