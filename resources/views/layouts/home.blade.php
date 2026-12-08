<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ in_array(app()->getLocale(), config('constants.langs_rtl', [])) ? 'rtl' : 'ltr' }}">
    <head>
        <meta charset="utf-8">
        <meta http-equiv="X-UA-Compatible" content="IE=edge">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        <!-- CSRF Token -->
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">

        <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('images/brand/favicon-32.png') }}">

        <link rel="icon" type="image/png" sizes="192x192" href="{{ asset('images/brand/icon-192.png') }}">

        <link rel="apple-touch-icon" href="{{ asset('images/brand/apple-touch-icon.png') }}">

        <meta name="theme-color" content="#E56828">

        <title>@yield('title')</title>

        <link rel="stylesheet" href="{{ asset('css/vendor.css?v=' . $asset_v) }}">
        <link rel="stylesheet" href="{{ asset('css/app.css?v=' . $asset_v) }}">

        @yield('css')
    </head>

    <body class="landing-body">
        @include('layouts.partials.home_header')
        @yield('content')
        @include('layouts.partials.javascripts')

        <!-- Scripts -->
        <script src="{{ asset('js/login.js?v=' . $asset_v) }}"></script>
        @yield('javascript')
    </body>
</html>
