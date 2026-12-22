@php
    $index = $index ?? '__INDEX__';
    $line = $line ?? null;
@endphp
<div class="budget-line-row" style="border:1px solid #ddd; border-radius:4px; padding:15px 15px 0 15px; margin-bottom:10px; position:relative;">
    <button type="button" class="btn btn-xs btn-danger remove-budget-line" style="position:absolute; top:10px; inset-inline-end:10px;">
        <i class="fa fa-times"></i>
    </button>
    <div class="row">
        <div class="col-md-4">
            <div class="form-group">
                {!! Form::label('', __('budget.account').':*') !!}
                {!! Form::select('lines['.$index.'][chart_of_account_id]', $accounts, $line->chart_of_account_id ?? null, ['class' => 'form-control select2', 'style' => 'width:100%', 'required']); !!}
            </div>
        </div>
        <div class="col-md-3">
            <div class="form-group">
                {!! Form::label('', __('budget.department').':') !!}
                {!! Form::select('lines['.$index.'][department_id]', $departments, $line->department_id ?? null, ['class' => 'form-control select2', 'style' => 'width:100%', 'placeholder' => __('budget.department_none')]); !!}
            </div>
        </div>
        <div class="col-md-2">
            <div class="form-group">
                {!! Form::label('', __('budget.period_month').':*') !!}
                <select name="lines[{{$index}}][period_month]" class="form-control" required>
                    @for ($m = 1; $m <= 12; $m++)
                        <option value="{{$m}}" {{ (!empty($line) && $line->period_month == $m) ? 'selected' : '' }}>@lang('budget.month_'.$m)</option>
                    @endfor
                </select>
            </div>
        </div>
        <div class="col-md-3">
            <div class="form-group">
                {!! Form::label('', __('budget.budgeted_amount').':*') !!}
                {!! Form::text('lines['.$index.'][budgeted_amount]', $line->budgeted_amount ?? null, ['class' => 'form-control input_number', 'required']); !!}
            </div>
        </div>
    </div>
</div>
