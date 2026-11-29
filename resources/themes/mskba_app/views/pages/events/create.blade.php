@extends('theme::layouts.app', ['title' => 'Создать мероприятие'])
@section('content')
    @include('components.event-draft-editor', ['event'=>$event])
@endsection
