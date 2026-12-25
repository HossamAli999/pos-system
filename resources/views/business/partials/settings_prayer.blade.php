@php
    $prayer_util = app(\App\Utils\PrayerTimesUtil::class);
    $prayer = $prayer_util->settings($business);
    $saved = $business->common_settings['prayer'] ?? [];
    $cities = ['' => __('prayer.city_auto', ['zone' => $business->time_zone])]
        + collect(config('prayer.cities'))->map(fn ($c) => $c[app()->getLocale() == 'ar' ? 2 : 3])->all()
        + ['custom' => __('prayer.city_custom')];
    $methods = ['' => empty($saved['method']) ? __('prayer.method_auto', ['method' => __('prayer.method_'.$prayer['method'])]) : __('prayer.method_auto', ['method' => '…'])]
        + collect(config('prayer.methods'))->map(fn ($m, $key) => __('prayer.method_'.$key))->all();
@endphp
<div class="pos-tab-content">
    <div class="row">
        <div class="col-sm-12">
            <div class="form-group">
                <div class="checkbox">
                    <input type="hidden" name="common_settings[prayer][enabled]" value="0">
                    <label>
                        {!! Form::checkbox('common_settings[prayer][enabled]', 1, $prayer['enabled'], ['class' => 'input-icheck', 'id' => 'prayer_enabled']); !!} {{ __('prayer.show_times') }}
                    </label>
                    <p class="help-block">{{ __('prayer.show_times_help') }}</p>
                </div>
            </div>
        </div>
        <div class="col-sm-4">
            <div class="form-group">
                {!! Form::label('prayer_city', __('prayer.city') . ':') !!}
                {!! Form::select('common_settings[prayer][city]', $cities, $prayer['city'], ['class' => 'form-control select2', 'id' => 'prayer_city', 'style' => 'width: 100%;']); !!}
            </div>
        </div>
        <div class="col-sm-4">
            <div class="form-group">
                {!! Form::label('prayer_method', __('prayer.method') . ':') !!}
                {!! Form::select('common_settings[prayer][method]', $methods, $saved['method'] ?? '', ['class' => 'form-control select2', 'id' => 'prayer_method', 'style' => 'width: 100%;']); !!}
            </div>
        </div>
        <div class="col-sm-4">
            <div class="form-group">
                {!! Form::label('prayer_asr', __('prayer.asr_school') . ':') !!}
                {!! Form::select('common_settings[prayer][asr]', ['standard' => __('prayer.asr_standard'), 'hanafi' => __('prayer.asr_hanafi')], $prayer['asr'], ['class' => 'form-control select2', 'id' => 'prayer_asr', 'style' => 'width: 100%;']); !!}
            </div>
        </div>
        <div class="clearfix"></div>
        @foreach(['latitude', 'longitude'] as $axis)
            <div class="col-sm-4 prayer-place @if($prayer['city'] != 'custom') hide @endif">
                <div class="form-group">
                    {!! Form::label('prayer_'.$axis, __('prayer.'.$axis) . ':') !!}
                    {!! Form::text("common_settings[prayer][$axis]", $prayer[$axis], ['class' => 'form-control', 'id' => 'prayer_'.$axis, 'dir' => 'ltr', 'inputmode' => 'decimal']); !!}
                </div>
            </div>
        @endforeach
        <div class="clearfix"></div>
        <div class="col-sm-12"><strong>{{ __('prayer.adjust') }}</strong><p class="help-block">{{ __('prayer.adjust_help') }}</p></div>
        @foreach(\App\Utils\PrayerTimesUtil::PRAYERS as $key)
            <div class="col-sm-2 col-xs-4">
                <div class="form-group">
                    {!! Form::label('prayer_adjust_'.$key, __('prayer.'.$key) . ':') !!}
                    {!! Form::number("common_settings[prayer][adjust][$key]", $prayer['adjust'][$key], ['class' => 'form-control', 'id' => 'prayer_adjust_'.$key, 'min' => -60, 'max' => 60]); !!}
                </div>
            </div>
        @endforeach
        <div class="clearfix"></div>
        <div class="col-sm-6">
            <div class="form-group">
                {!! Form::label('prayer_adhan', __('prayer.adhan_file') . ':') !!}
                {!! Form::file('prayer_adhan', ['id' => 'prayer_adhan', 'accept' => '.mp3,.wav']); !!}
                <p class="help-block">{{ __('prayer.adhan_file_help') }}</p>
                @if($prayer['sound'])
                    <audio controls preload="none" src="{{ asset('uploads/adhan/'.$prayer['sound']) }}"></audio>
                    <div class="checkbox">
                        <label>{!! Form::checkbox('remove_prayer_adhan', 1, false, ['class' => 'input-icheck']); !!} {{ __('prayer.remove_adhan') }}</label>
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>
