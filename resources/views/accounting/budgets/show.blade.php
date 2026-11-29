@extends('layouts.app')
@section('title', $budget->name)

@section('content')

<section class="content-header">
    <h1>{{ $budget->name }}
        <small>{{ $budget->fiscal_year }}</small>
        @if($budget->is_active)
            <span class="label bg-green">@lang('lang_v1.yes')</span>
        @else
            <span class="label bg-red">@lang('lang_v1.no')</span>
        @endif
    </h1>
</section>

<section class="content">
    @component('components.widget', ['class' => 'box-primary', 'title' => __('budget.lines')])
        @can('budget.manage')
            @slot('tool')
                <div class="box-tools">
                    <a href="{{action([\App\Http\Controllers\Accounting\BudgetController::class, 'edit'], [$budget->id])}}" class="btn btn-xs btn-primary"><i class="fa fa-edit"></i> @lang('messages.edit')</a>
                </div>
            @endslot
        @endcan

        <table class="table table-bordered table-striped">
            <thead>
                <tr>
                    <th>@lang('budget.account')</th>
                    <th>@lang('budget.department')</th>
                    <th>@lang('budget.period_month')</th>
                    <th class="text-right">@lang('budget.budgeted_amount')</th>
                    <th class="text-right">@lang('budget.actual_amount')</th>
                    <th class="text-right">@lang('budget.variance')</th>
                </tr>
            </thead>
            <tbody>
            @forelse($comparison as $row)
                <tr>
                    <td>{{ $row['account_name'] }}</td>
                    <td>{{ $row['department'] ?? '--' }}</td>
                    <td>@lang('budget.month_'.$row['period_month'])</td>
                    <td class="text-right">@format_currency($row['budgeted_amount'])</td>
                    <td class="text-right">@format_currency($row['actual_amount'])</td>
                    <td class="text-right {{ $row['variance'] < 0 ? 'text-red' : 'text-green' }}">@format_currency($row['variance'])</td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-center text-muted">--</td></tr>
            @endforelse
            </tbody>
        </table>
    @endcomponent
</section>

@stop
