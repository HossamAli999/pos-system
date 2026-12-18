@extends('layouts.app')
@section('title', $asset->name)

@section('content')

<section class="content-header">
    <h1>{{ $asset->name }}
        <span class="label {{ $asset->status == 'active' ? 'bg-green' : 'bg-gray' }}">{{ __('fixed_asset.status_'.$asset->status) }}</span>
    </h1>
</section>

<section class="content">
    @component('components.widget', ['class' => 'box-primary'])
        @can('fixed_asset.manage')
            @slot('tool')
                <div class="box-tools">
                    <a href="{{action([\App\Http\Controllers\FixedAssets\FixedAssetController::class, 'edit'], [$asset->id])}}" class="btn btn-xs btn-primary"><i class="fa fa-edit"></i> @lang('messages.edit')</a>
                    @if($asset->status == 'active')
                        <button type="button" class="btn btn-xs btn-danger" data-toggle="modal" data-target=".dispose_asset_modal"><i class="fa fa-times"></i> @lang('fixed_asset.dispose_asset')</button>
                    @endif
                </div>
            @endslot
        @endcan

        <table class="table">
            <tr><th>@lang('fixed_asset.code')</th><td>{{ $asset->code }}</td></tr>
            <tr><th>@lang('fixed_asset.category')</th><td>{{ $asset->category->name ?? '--' }}</td></tr>
            <tr><th>@lang('fixed_asset.location')</th><td>{{ $asset->location->name ?? '--' }}</td></tr>
            <tr><th>@lang('fixed_asset.purchase_date')</th><td>{{ $asset->purchase_date->format('Y-m-d') }}</td></tr>
            <tr><th>@lang('fixed_asset.purchase_cost')</th><td>@format_currency($asset->purchase_cost)</td></tr>
            <tr><th>@lang('fixed_asset.salvage_value')</th><td>@format_currency($asset->salvage_value)</td></tr>
            <tr><th>@lang('fixed_asset.useful_life_months')</th><td>{{ $asset->useful_life_months }}</td></tr>
            <tr><th>@lang('fixed_asset.accumulated_depreciation')</th><td>@format_currency($asset->accumulated_depreciation)</td></tr>
            <tr><th>@lang('fixed_asset.net_book_value')</th><td><strong>@format_currency($asset->net_book_value)</strong></td></tr>
            @if($asset->status == 'disposed')
                <tr><th>@lang('fixed_asset.disposed_date')</th><td>{{ !empty($asset->disposed_date) ? $asset->disposed_date->format('Y-m-d') : '' }}</td></tr>
                <tr><th>@lang('fixed_asset.disposed_amount')</th><td>@format_currency($asset->disposed_amount)</td></tr>
                @if(!empty($asset->disposal_account))
                    <tr><th>@lang('fixed_asset.disposal_account')</th><td>{{ trim($asset->disposal_account->code.' - '.$asset->disposal_account->name, ' -') }}</td></tr>
                @endif
                @if(!empty($asset->disposal_journal_entry_id))
                    @can('journal_entry.view')
                        <tr><th>@lang('fixed_asset.disposal_entry')</th><td><a href="{{ action([\App\Http\Controllers\Accounting\JournalEntryController::class, 'show'], [$asset->disposal_journal_entry_id]) }}">#{{ $asset->disposal_journal_entry_id }}</a></td></tr>
                    @endcan
                @endif
            @endif
        </table>
    @endcomponent

    @component('components.widget', ['class' => 'box-primary', 'title' => __('fixed_asset.depreciation_history')])
        <table class="table table-bordered">
            <thead><tr><th>@lang('fixed_asset.depreciation_date')</th><th>@lang('fixed_asset.amount')</th></tr></thead>
            <tbody>
            @forelse($asset->depreciation_entries as $entry)
                <tr>
                    <td>{{ $entry->depreciation_date->format('Y-m-d') }}</td>
                    <td>@format_currency($entry->amount)</td>
                </tr>
            @empty
                <tr><td colspan="2" class="text-center text-muted">{{ __('fixed_asset.no_depreciation_yet') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    @endcomponent
</section>

<div class="modal fade dispose_asset_modal" tabindex="-1" role="dialog">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            {!! Form::open(['url' => action([\App\Http\Controllers\FixedAssets\FixedAssetController::class, 'dispose'], [$asset->id]), 'method' => 'post']) !!}
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal">&times;</button>
                <h4 class="modal-title">@lang('fixed_asset.dispose_asset')</h4>
            </div>
            <div class="modal-body">
                <div class="form-group">
                    {!! Form::label('disposed_date', __('fixed_asset.disposed_date').':*') !!}
                    {!! Form::text('disposed_date', \Carbon::now()->toDateString(), ['class' => 'form-control', 'id' => 'fa_disposed_date', 'required']); !!}
                </div>
                <div class="form-group">
                    {!! Form::label('disposed_amount', __('fixed_asset.disposed_amount').':') !!}
                    {!! Form::text('disposed_amount', 0, ['class' => 'form-control input_number']); !!}
                </div>
                @if($gl_enabled)
                    <div class="form-group">
                        {!! Form::label('disposal_account_id', __('fixed_asset.disposal_account').':') !!}
                        {!! Form::select('disposal_account_id', $disposal_accounts, null, ['class' => 'form-control select2', 'style' => 'width:100%', 'placeholder' => __('gl.select_account')]); !!}
                    </div>
                    <p class="help-block">@lang('fixed_asset.disposal_gl_help')</p>
                @endif
            </div>
            <div class="modal-footer">
                <button type="submit" class="btn btn-primary">@lang('messages.save')</button>
                <button type="button" class="btn btn-default" data-dismiss="modal">@lang('messages.close')</button>
            </div>
            {!! Form::close() !!}
        </div>
    </div>
</div>

@stop

@section('javascript')
<script type="text/javascript">
    $(document).ready(function() {
        $('#fa_disposed_date').datepicker({ autoclose: true, format: 'yyyy-mm-dd', todayHighlight: true });
    });
</script>
@endsection
