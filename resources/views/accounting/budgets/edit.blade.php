@extends('layouts.app')
@section('title', __('budget.edit_budget'))

@section('content')

<section class="content-header">
    <h1>@lang('budget.edit_budget')
        <small>{{ $budget->name }}</small>
    </h1>
</section>

<section class="content">
    {!! Form::open(['url' => action([\App\Http\Controllers\Accounting\BudgetController::class, 'update'], [$budget->id]), 'method' => 'put', 'id' => 'budget_form']) !!}
    @component('components.widget', ['class' => 'box-primary'])
        <div class="row">
            <div class="col-md-5">
                <div class="form-group">
                    {!! Form::label('name', __('budget.name').':*') !!}
                    {!! Form::text('name', $budget->name, ['class' => 'form-control', 'required']); !!}
                </div>
            </div>
            <div class="col-md-4">
                <div class="form-group">
                    {!! Form::label('fiscal_year', __('budget.fiscal_year').':*') !!}
                    {!! Form::number('fiscal_year', $budget->fiscal_year, ['class' => 'form-control', 'required']); !!}
                </div>
            </div>
            <div class="col-md-3">
                <div class="checkbox" style="margin-top:25px;">
                    <label>{!! Form::checkbox('is_active', 1, $budget->is_active, ['class' => 'input-icheck']); !!} @lang('budget.is_active')</label>
                </div>
            </div>
        </div>
    @endcomponent

    @component('components.widget', ['class' => 'box-primary', 'title' => __('budget.lines')])
        @slot('tool')
            <div class="box-tools">
                <button type="button" id="add_budget_line" class="btn btn-block btn-primary btn-xs">
                    <i class="fa fa-plus"></i> @lang('budget.add_line')
                </button>
            </div>
        @endslot
        <div id="budget_lines_container">
            @foreach($budget->lines as $index => $line)
                @include('accounting.budgets.partials.line_row', ['index' => $index, 'line' => $line, 'accounts' => $accounts, 'departments' => $departments])
            @endforeach
        </div>
    @endcomponent

    <div class="row">
        <div class="col-md-12 text-center">
            <button type="submit" class="btn btn-primary btn-big">@lang('messages.update')</button>
        </div>
    </div>
    {!! Form::close() !!}
</section>

{{-- a <template>: table rows survive in it, and its fields are neither shown, submitted nor set up by select2 --}}
<template id="budget_line_row_template">
    @include('accounting.budgets.partials.line_row', ['index' => '__INDEX__', 'line' => null, 'accounts' => $accounts, 'departments' => $departments])
</template>

@stop

@section('javascript')
<script type="text/javascript">
    $(document).ready(function() {
        var budget_line_index = {{ $budget->lines->count() }};

        function initRowSelect2($row) {
            $row.find('select.select2').select2({ width: '100%' });
        }

        $('#budget_lines_container .budget-line-row').each(function() {
            initRowSelect2($(this));
        });

        $('#add_budget_line').on('click', function() {
            var html = $('#budget_line_row_template').html().split('__INDEX__').join(budget_line_index);
            var $row = $(html);
            $('#budget_lines_container').append($row);
            initRowSelect2($row);
            budget_line_index++;
        });

        $(document).on('click', '.remove-budget-line', function() {
            $(this).closest('.budget-line-row').remove();
        });

        $('#budget_form').on('submit', function() {
            if ($('#budget_lines_container .budget-line-row').length == 0) {
                toastr.error("{{__('budget.lines_required')}}");
                return false;
            }
        });
    });
</script>
@endsection
