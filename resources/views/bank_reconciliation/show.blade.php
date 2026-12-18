@extends('layouts.app')
@section('title', __('bank_reconciliation.bank_reconciliation'))

@section('content')

<section class="content-header">
    <h1>{{ $import->account->name ?? '' }}
        <small>{{ $import->original_filename }}</small>
    </h1>
</section>

<section class="content">
    @component('components.widget', ['class' => 'box-primary'])
        @can('bank_reconciliation.manage')
            @slot('tool')
                <div class="box-tools">
                    <button type="button" id="auto_match_button" data-href="{{action([\App\Http\Controllers\BankReconciliationController::class, 'autoMatch'], [$import->id])}}" class="btn btn-primary btn-xs">
                        <i class="fa fa-magic"></i> @lang('bank_reconciliation.auto_match')
                    </button>
                </div>
            @endslot
        @endcan

        <table class="table table-bordered table-striped" style="width:100%;">
            <thead>
                <tr>
                    <th>@lang('bank_reconciliation.transaction_date')</th>
                    <th>@lang('bank_reconciliation.description')</th>
                    <th>@lang('bank_reconciliation.reference_number')</th>
                    <th class="text-right">@lang('bank_reconciliation.debit')</th>
                    <th class="text-right">@lang('bank_reconciliation.credit')</th>
                    <th>@lang('bank_reconciliation.match_status')</th>
                    <th>@lang('bank_reconciliation.matched_transaction')</th>
                    @can('bank_reconciliation.manage')
                        <th>@lang('messages.action')</th>
                    @endcan
                </tr>
            </thead>
            <tbody>
            @forelse($import->lines as $line)
                <tr>
                    <td>{{ $line->transaction_date->format('Y-m-d') }}</td>
                    <td>{{ $line->description }}</td>
                    <td>{{ $line->reference_number }}</td>
                    <td class="text-right">@format_currency($line->debit)</td>
                    <td class="text-right">@format_currency($line->credit)</td>
                    <td>
                        @if($line->match_status == 'unmatched')
                            <span class="label bg-yellow">@lang('bank_reconciliation.unmatched')</span>
                        @elseif($line->match_status == 'auto_matched')
                            <span class="label bg-green">@lang('bank_reconciliation.auto_matched')</span>
                        @elseif($line->match_status == 'manual_matched')
                            <span class="label bg-blue">@lang('bank_reconciliation.manual_matched')</span>
                        @else
                            <span class="label bg-gray">@lang('bank_reconciliation.ignored')</span>
                        @endif
                    </td>
                    <td>
                        @if(!empty($line->matched_account_transaction))
                            {{ $line->matched_account_transaction->note }} (@format_currency($line->matched_account_transaction->amount))
                        @else
                            --
                        @endif
                    </td>
                    @can('bank_reconciliation.manage')
                        <td>
                            @if($line->match_status == 'unmatched')
                                <div class="input-group input-group-sm">
                                    <select class="form-control select2 manual-match-select" style="width:150px;">
                                        <option value="">@lang('bank_reconciliation.select_transaction')</option>
                                        @foreach($candidate_transactions as $txn)
                                            <option value="{{$txn->id}}">{{ \Carbon::parse($txn->operation_date)->format('Y-m-d') }}@if(!empty($txn->note)) - {{ $txn->note }}@endif (@format_currency($txn->amount))</option>
                                        @endforeach
                                    </select>
                                    <span class="input-group-btn">
                                        <button type="button" class="btn btn-primary manual-match-button" data-href="{{action([\App\Http\Controllers\BankReconciliationController::class, 'manualMatch'], [$line->id])}}"><i class="fa fa-link"></i></button>
                                    </span>
                                </div>
                                <button type="button" class="btn btn-xs btn-default ignore-line-button" data-href="{{action([\App\Http\Controllers\BankReconciliationController::class, 'ignoreLine'], [$line->id])}}">@lang('bank_reconciliation.ignore')</button>
                            @endif
                        </td>
                    @endcan
                </tr>
            @empty
                <tr><td colspan="8" class="text-center text-muted">{{ __('bank_reconciliation.no_lines') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    @endcomponent
</section>

@stop

@section('javascript')
<script type="text/javascript">
    $(document).ready(function() {
        $('.select2').select2({ width: '100%' });

        $('#auto_match_button').on('click', function() {
            $.ajax({
                method: 'POST',
                url: $(this).data('href'),
                dataType: 'json',
                success: function(result) {
                    if (result.success == true) {
                        toastr.success(result.msg);
                        setTimeout(function() { location.reload(); }, 1000);
                    } else {
                        toastr.error(result.msg);
                    }
                },
            });
        });

        $(document).on('click', '.manual-match-button', function() {
            var account_transaction_id = $(this).closest('.input-group').find('.manual-match-select').val();
            if (!account_transaction_id) {
                toastr.error("{{__('bank_reconciliation.select_transaction')}}");
                return;
            }
            $.ajax({
                method: 'POST',
                url: $(this).data('href'),
                dataType: 'json',
                data: { account_transaction_id: account_transaction_id },
                success: function(result) {
                    if (result.success == true) {
                        toastr.success(result.msg);
                        setTimeout(function() { location.reload(); }, 1000);
                    } else {
                        toastr.error(result.msg);
                    }
                },
            });
        });

        $(document).on('click', '.ignore-line-button', function() {
            $.ajax({
                method: 'POST',
                url: $(this).data('href'),
                dataType: 'json',
                success: function(result) {
                    if (result.success == true) {
                        toastr.success(result.msg);
                        setTimeout(function() { location.reload(); }, 1000);
                    } else {
                        toastr.error(result.msg);
                    }
                },
            });
        });
    });
</script>
@endsection
