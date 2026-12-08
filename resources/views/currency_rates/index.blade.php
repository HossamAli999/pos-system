@extends('layouts.app')
@section('title', __('currency.exchange_rates'))

@section('content')

<section class="content-header">
    <h1>@lang('currency.exchange_rates')
        @if(!empty($base_currency))
            <small>{{ $base_currency->currency }} ({{ $base_currency->code }})</small>
        @endif
    </h1>
</section>

<section class="content">
    @component('components.widget', ['class' => 'box-primary', 'title' => __('currency.add_rate')])
        {!! Form::open(['url' => action([\App\Http\Controllers\CurrencyExchangeRateController::class, 'store']), 'method' => 'post', 'id' => 'currency_rate_form']) !!}
        <div class="row">
            <div class="col-md-5">
                <div class="form-group">
                    {!! Form::label('currency_id', __('currency.currency').':*') !!}
                    {!! Form::select('currency_id', $currencies, null, ['class' => 'form-control select2', 'style' => 'width:100%', 'placeholder' => __('messages.please_select'), 'required']); !!}
                </div>
            </div>
            <div class="col-md-3">
                <div class="form-group">
                    {!! Form::label('rate', __('currency.rate').':*') !!}
                    {!! Form::text('rate', null, ['class' => 'form-control input_number', 'required']); !!}
                    <p class="help-block">@lang('currency.rate_help', ['base' => $base_currency->code ?? ''])</p>
                </div>
            </div>
            <div class="col-md-2">
                <div class="form-group">
                    {!! Form::label('effective_date', __('currency.effective_date').':*') !!}
                    {!! Form::text('effective_date', \Carbon::now()->toDateString(), ['class' => 'form-control', 'id' => 'rate_effective_date', 'required']); !!}
                </div>
            </div>
            <div class="col-md-2">
                <button type="submit" class="btn btn-primary" style="margin-top:25px;">@lang('messages.save')</button>
            </div>
        </div>
        <p class="help-block">@lang('currency.defaults_note')</p>
        {!! Form::close() !!}
    @endcomponent

    @component('components.widget', ['class' => 'box-primary'])
        <table class="table table-bordered table-striped" id="currency_rate_table" style="width:100%;">
            <thead>
                <tr>
                    <th>@lang('currency.currency')</th>
                    <th>@lang('currency.code')</th>
                    <th>@lang('currency.rate')</th>
                    <th>@lang('currency.effective_date')</th>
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
        $('#rate_effective_date').datepicker({ autoclose: true, format: 'yyyy-mm-dd', todayHighlight: true });

        var currency_rate_table = $('#currency_rate_table').DataTable({
            processing: true,
            serverSide: true,
            ajax: '{{action([\App\Http\Controllers\CurrencyExchangeRateController::class, "index"])}}',
            order: [[3, 'desc']],
            columns: [
                { data: 'currency_name', name: 'currency_name' },
                { data: 'currency_code', name: 'currency_code' },
                { data: 'rate', name: 'currency_exchange_rates.rate' },
                { data: 'effective_date', name: 'currency_exchange_rates.effective_date' },
                { data: 'action', name: 'action', orderable: false, searchable: false },
            ],
        });

        $('form#currency_rate_form').on('submit', function(e) {
            e.preventDefault();
            $.ajax({
                method: 'POST',
                url: $(this).attr('action'),
                dataType: 'json',
                data: $(this).serialize(),
                success: function(result) {
                    if (result.success === true) {
                        toastr.success(result.msg);
                        $('form#currency_rate_form input[name="rate"]').val('');
                        currency_rate_table.ajax.reload();
                    } else {
                        toastr.error(result.msg);
                    }
                },
            });
        });

        $(document).on('click', 'button.delete_rate_button', function() {
            swal({
                title: LANG.sure,
                text: "{{__('currency.confirm_delete_rate')}}",
                icon: 'warning',
                buttons: true,
                dangerMode: true,
            }).then((willDelete) => {
                if (willDelete) {
                    $.ajax({
                        method: 'DELETE',
                        url: $(this).data('href'),
                        dataType: 'json',
                        success: function(result) {
                            if (result.success == true) {
                                toastr.success(result.msg);
                                currency_rate_table.ajax.reload();
                            } else {
                                toastr.error(result.msg);
                            }
                        },
                    });
                }
            });
        });
    });
</script>
@endsection
