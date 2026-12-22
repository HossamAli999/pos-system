@extends('layouts.app')
@section('title', __('gl.balance_sheet'))

@section('content')

<section class="content-header">
    <h1>@lang('gl.balance_sheet')</h1>
</section>

<section class="content">
    {!! Form::open(['url' => action([\App\Http\Controllers\Accounting\GlReportController::class, 'balanceSheet']), 'method' => 'get']) !!}
    <div class="row" style="margin-bottom:15px;">
        <div class="col-md-3">
            {!! Form::label('as_of_date', __('gl.as_of_date').':') !!}
            {!! Form::text('as_of_date', $as_of_date, ['class' => 'form-control', 'id' => 'bs_as_of_date']); !!}
        </div>
        @include('accounting.reports.partials.location_filter')
        <div class="col-md-3">
            <label>&nbsp;</label>
            <button type="submit" class="btn btn-primary">@lang('messages.filter')</button>
        </div>
    </div>
    {!! Form::close() !!}

    <div class="row">
        <div class="col-md-6">
            @component('components.widget', ['class' => 'statement-card', 'title' => __('gl.assets')])
                <table class="table statement">
                    @forelse($assets as $row)
                        <tr><td>{{ $row->name }}</td><td class="text-right">@format_currency($row->net_amount)</td></tr>
                    @empty
                        <tr><td colspan="2" class="statement__empty">{{ __('lang_v1.no_data') }}</td></tr>
                    @endforelse
                    <tr class="statement__total"><th>@lang('gl.total_assets')</th><th class="text-right">@format_currency($total_assets)</th></tr>
                </table>
            @endcomponent
        </div>
        <div class="col-md-6">
            @component('components.widget', ['class' => 'statement-card', 'title' => __('gl.liabilities')])
                <table class="table statement">
                    @forelse($liabilities as $row)
                        <tr><td>{{ $row->name }}</td><td class="text-right">@format_currency($row->net_amount)</td></tr>
                    @empty
                        <tr><td colspan="2" class="statement__empty">{{ __('lang_v1.no_data') }}</td></tr>
                    @endforelse
                    <tr class="statement__total"><th>@lang('gl.total_liabilities')</th><th class="text-right">@format_currency($total_liabilities)</th></tr>
                </table>
            @endcomponent

            @component('components.widget', ['class' => 'statement-card', 'title' => __('gl.equity')])
                <table class="table statement">
                    @forelse($equity as $row)
                        <tr><td>{{ $row->name }}</td><td class="text-right">@format_currency($row->net_amount)</td></tr>
                    @empty
                        <tr><td colspan="2" class="statement__empty">{{ __('lang_v1.no_data') }}</td></tr>
                    @endforelse
                    <tr><td>{{ __('gl.retained_earnings_plug') }}</td><td class="text-right">@format_currency($retained_earnings_plug)</td></tr>
                    <tr class="statement__total"><th>@lang('gl.total_equity')</th><th class="text-right">@format_currency($total_equity + $retained_earnings_plug)</th></tr>
                </table>
            @endcomponent
        </div>
    </div>
</section>

@stop

@section('javascript')
<script type="text/javascript">
    $(document).ready(function() {
        $('#bs_as_of_date').datepicker({ autoclose: true, format: 'yyyy-mm-dd', todayHighlight: true });
    });
</script>
@endsection
