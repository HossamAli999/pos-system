@extends('layouts.app')
@section('title', __('gl.profit_and_loss'))

@section('content')

<section class="content-header">
    <h1>@lang('gl.profit_and_loss')</h1>
</section>

<section class="content">
    {!! Form::open(['url' => action([\App\Http\Controllers\Accounting\GlReportController::class, 'profitAndLoss']), 'method' => 'get']) !!}
    <div class="row" style="margin-bottom:15px;">
        <div class="col-md-3">
            {!! Form::label('start_date', __('gl.date_range').':') !!}
            {!! Form::text('start_date', $start_date, ['class' => 'form-control', 'id' => 'pl_start_date']); !!}
        </div>
        <div class="col-md-3">
            <label>&nbsp;</label>
            {!! Form::text('end_date', $end_date, ['class' => 'form-control', 'id' => 'pl_end_date']); !!}
        </div>
        @include('accounting.reports.partials.location_filter')
        <div class="col-md-3">
            <label>&nbsp;</label>
            <button type="submit" class="btn btn-primary">@lang('messages.filter')</button>
        </div>
    </div>
    {!! Form::close() !!}

    @component('components.widget', ['class' => 'statement-card', 'title' => __('gl.income')])
        <table class="table statement">
            @forelse($income as $row)
                <tr><td>{{ $row->name }}</td><td class="text-right">@format_currency($row->net_amount)</td></tr>
            @empty
                <tr><td colspan="2" class="statement__empty">{{ __('lang_v1.no_data') }}</td></tr>
            @endforelse
            <tr class="statement__total"><th>@lang('gl.total_income')</th><th class="text-right">@format_currency($total_income)</th></tr>
        </table>
    @endcomponent

    @component('components.widget', ['class' => 'statement-card', 'title' => __('gl.expenses')])
        <table class="table statement">
            @forelse($expense as $row)
                <tr><td>{{ $row->name }}</td><td class="text-right">@format_currency($row->net_amount)</td></tr>
            @empty
                <tr><td colspan="2" class="statement__empty">{{ __('lang_v1.no_data') }}</td></tr>
            @endforelse
            <tr class="statement__total"><th>@lang('gl.total_expenses')</th><th class="text-right">@format_currency($total_expense)</th></tr>
        </table>
    @endcomponent

    <div class="pl-result">
        <div class="pl-result__item pl-result__item--net">
            <span class="pl-result__label">@lang('gl.net_profit')</span>
            <span class="pl-result__value @if($net_profit < 0) pl-result__value--loss @endif">@format_currency($net_profit)</span>
            <small class="pl-result__how">@lang('gl.total_income') - @lang('gl.total_expenses')</small>
        </div>
    </div>
</section>

@stop

@section('javascript')
<script type="text/javascript">
    $(document).ready(function() {
        $('#pl_start_date, #pl_end_date').datepicker({ autoclose: true, format: 'yyyy-mm-dd', todayHighlight: true });
    });
</script>
@endsection
