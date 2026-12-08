<header class="landing-header">
  <div class="landing-header__inner">
    <a class="landing-logo" href="/">
      <img class="landing-logo__img" src="{{ asset('images/brand/masar-mark.webp') }}" alt="" width="34" height="28">
      {{ config('app.name', 'POS') }}
    </a>

    <button type="button" class="landing-nav-toggle" data-toggle="collapse" data-target="#landing-nav" aria-expanded="false" aria-controls="landing-nav">
      <span class="sr-only">@lang('lang_v1.toggle_navigation')</span>
      <i class="fas fa-bars"></i>
    </button>

    <div id="landing-nav" class="landing-nav collapse">
      <ul class="landing-nav__links">
        @if(Auth::check())
            <li><a href="{{ action([\App\Http\Controllers\HomeController::class, 'index']) }}">@lang('home.home')</a></li>
        @endif
      </ul>

      <div class="landing-nav__cta">
        @if (Route::has('login'))
            @if(!Auth::check())
                <a href="{{ route('login') }}" class="landing-nav__login">@lang('lang_v1.login')</a>
                @if(config('constants.allow_registration'))
                    <a href="{{ route('business.getRegister') }}" class="landing-nav__register">@lang('lang_v1.register')</a>
                @endif
            @endif
        @endif
      </div>
    </div>
  </div>
</header>
