{{-- The date and time and, where they are on, the next prayer: filled in and
     kept going by public/js/prayer.js. --}}
@php
    $day_business = session('business');
    $day = app(\App\Utils\PrayerTimesUtil::class)->forBusiness($day_business);
@endphp
<div class="day-clock dropdown {{ $class ?? '' }}" id="day_clock" data-day="{{ json_encode($day + [
        'locale' => app()->getLocale(),
        'hour12' => session('business.time_format') == 12,
        'tone' => asset('audio/adhan-tone.wav?v=' . $asset_v),
        'refresh' => route('prayer-times'),
        'text' => ['in' => __('prayer.in_time'), 'now' => __('prayer.time_now')],
    ]) }}">
    <{{ $day['enabled'] ? 'button type=button data-toggle=dropdown aria-haspopup=true aria-expanded=false' : 'div' }} class="day-clock__chip">
        <span class="day-clock__now"><i class="fas" aria-hidden="true"></i> @if(empty($no_date))<span>{{ @format_date('now') }}</span>@endif <bdi class="day-clock__time">{{ @format_time('now') }}</bdi></span>
        @if($day['enabled'])
            <span class="day-clock__next"><i class="fas fa-mosque" aria-hidden="true"></i> <span></span></span>
        @endif
    </{{ $day['enabled'] ? 'button' : 'div' }}>
    @if($day['enabled'])
        <div class="dropdown-menu day-clock__menu">
            <div class="day-clock__title">{{ __('prayer.prayer_times') }} @if($day['city'])<span>{{ $day['city'] }}</span>@endif</div>
            <ul class="day-clock__list"></ul>
            <label class="day-clock__alert"><input type="checkbox" id="adhan_alert"> {{ __('prayer.adhan_alert') }}</label>
            <button type="button" class="btn btn-default btn-sm" id="adhan_try"><i class="fas fa-volume-up" aria-hidden="true"></i>&nbsp; {{ __('prayer.try_sound') }}</button>
        </div>
    @endif
</div>
