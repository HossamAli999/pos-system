@extends('layouts.app')
@section('title', __('bank_reconciliation.import_statement'))

@section('content')

<section class="content-header">
    <h1>@lang('bank_reconciliation.import_statement')</h1>
</section>

<section class="content">
    {!! Form::open(['url' => action([\App\Http\Controllers\BankReconciliationController::class, 'store']), 'method' => 'post', 'files' => true]) !!}
    @component('components.widget', ['class' => 'box-primary'])
        <div class="row">
            <div class="col-md-6">
                <div class="form-group">
                    {!! Form::label('account_id', __('bank_reconciliation.account').':*') !!}
                    {!! Form::select('account_id', $accounts, null, ['class' => 'form-control select2', 'style' => 'width:100%', 'required']); !!}
                </div>
            </div>
            <div class="col-md-6">
                <div class="form-group">
                    {!! Form::label('statement_file', __('bank_reconciliation.statement_file').':*') !!}
                    {!! Form::file('statement_file', ['required']); !!}
                    <p class="help-block">@lang('bank_reconciliation.statement_file_help')</p>
                </div>
            </div>
        </div>
    @endcomponent
    <div class="row">
        <div class="col-md-12 text-center">
            <button type="submit" class="btn btn-primary btn-big">@lang('bank_reconciliation.upload')</button>
        </div>
    </div>
    {!! Form::close() !!}
</section>

@stop
