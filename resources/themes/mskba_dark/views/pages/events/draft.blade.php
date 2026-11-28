@extends('theme::layouts.app', ['title' => 'Черновик мероприятия'])
@section('content')
    @include('components.event-draft-editor', ['event' => $event])
@endsection
