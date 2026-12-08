@extends('errors.layout')

@section('code', '404')
@section('title', __('errors.404_title'))
@section('message', __('errors.404_message'))

@section('icon')
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <circle cx="11" cy="11" r="7"/>
        <path d="m21 21-4.3-4.3M8.5 11h5"/>
    </svg>
@endsection
