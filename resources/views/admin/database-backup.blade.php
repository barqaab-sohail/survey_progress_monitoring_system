@extends('layouts.app')
@section('title', 'Database Backup')
@section('content')
<div class="page-head"><div><h1>Database Backup</h1><p>Download a fresh SQL backup of the application database.</p></div></div>
<section class="card">
    <h2>Download current database</h2>
    <p>The SQL file includes all database tables, their structure and current data. Uploaded files are stored separately and are not included.</p>
    <p>The download contains sensitive application data. Store it securely.</p>
    <form method="POST" action="{{ route('admin.database-backup.download') }}">
        @csrf
        <button class="btn" type="submit">Download database (.sql)</button>
    </form>
</section>
@endsection
