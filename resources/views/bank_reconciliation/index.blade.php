@extends('layouts.app')
@section('title', __('bank_reconciliation.bank_reconciliation'))

@section('content')

<section class="content-header">
    <h1>@lang('bank_reconciliation.imports')</h1>
</section>

<section class="content">
    @component('components.widget', ['class' => 'box-primary'])
        @can('bank_reconciliation.manage')
            @slot('tool')
                <div class="box-tools">
                    <a href="{{action([\App\Http\Controllers\BankReconciliationController::class, 'create'])}}" class="btn btn-primary"><i class="fa fa-plus"></i> @lang('bank_reconciliation.import_statement')</a>
                </div>
            @endslot
        @endcan

        <table class="table table-bordered table-striped" id="bank_statement_import_table" style="width:100%;">
            <thead>
                <tr>
                    <th>@lang('bank_reconciliation.account')</th>
                    <th>@lang('lang_v1.file')</th>
                    <th>@lang('bank_reconciliation.total_lines')</th>
                    <th>@lang('bank_reconciliation.matched_lines')</th>
                    <th>@lang('bank_reconciliation.imported_at')</th>
                    <th>@lang('messages.action')</th>
                </tr>
            </thead>
        </table>
    @endcomponent
</section>

@stop

@section('javascript')
<script type="text/javascript">
    $(document).ready(function() {
        $('#bank_statement_import_table').DataTable({
            processing: true,
            serverSide: true,
            ajax: '{{action([\App\Http\Controllers\BankReconciliationController::class, "index"])}}',
            columns: [
                { data: 'account_name', name: 'account_name' },
                { data: 'original_filename', name: 'original_filename' },
                { data: 'total_lines', name: 'total_lines' },
                { data: 'matched_lines', name: 'matched_lines' },
                { data: 'created_at', name: 'created_at' },
                { data: 'action', name: 'action', orderable: false, searchable: false },
            ],
        });
    });
</script>
@endsection
