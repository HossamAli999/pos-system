@extends('errors.layout')

@section('code', '402')
@section('title', __('errors.402_title'))
@section('message', __('errors.402_message'))

@section('icon')
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <rect x="2" y="5" width="20" height="14" rx="2"/>
        <path d="M2 10h20"/>
    </svg>
@endsection
