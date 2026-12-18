@php $asset = $asset ?? null; @endphp
<div class="row">
    <div class="col-md-4">
        <div class="form-group">
            {!! Form::label('name', __('fixed_asset.name').':*') !!}
            {!! Form::text('name', $asset->name ?? null, ['class' => 'form-control', 'required']); !!}
        </div>
    </div>
    <div class="col-md-4">
        <div class="form-group">
            {!! Form::label('code', __('fixed_asset.code').':') !!}
            {!! Form::text('code', $asset->code ?? null, ['class' => 'form-control']); !!}
        </div>
    </div>
    <div class="col-md-4">
        <div class="form-group">
            {!! Form::label('fixed_asset_category_id', __('fixed_asset.category').':') !!}
            {!! Form::select('fixed_asset_category_id', $categories, $asset->fixed_asset_category_id ?? null, ['class' => 'form-control select2', 'style' => 'width:100%', 'placeholder' => __('lang_v1.none')]); !!}
        </div>
    </div>
</div>
<div class="row">
    <div class="col-md-4">
        <div class="form-group">
            {!! Form::label('location_id', __('fixed_asset.location').':') !!}
            {!! Form::select('location_id', $business_locations, $asset->location_id ?? null, ['class' => 'form-control select2', 'style' => 'width:100%', 'placeholder' => __('lang_v1.none')]); !!}
        </div>
    </div>
    @if(empty($asset))
        <div class="col-md-4">
            <div class="form-group">
                {!! Form::label('purchase_date', __('fixed_asset.purchase_date').':*') !!}
                {!! Form::text('purchase_date', \Carbon::now()->toDateString(), ['class' => 'form-control', 'id' => 'fa_purchase_date', 'required']); !!}
            </div>
        </div>
        <div class="col-md-4">
            <div class="form-group">
                {!! Form::label('purchase_cost', __('fixed_asset.purchase_cost').':*') !!}
                {!! Form::text('purchase_cost', null, ['class' => 'form-control input_number', 'required']); !!}
            </div>
        </div>
    @else
        <div class="col-md-4">
            <label>@lang('fixed_asset.purchase_date')</label>
            <p class="form-control-static">{{ $asset->purchase_date->format('Y-m-d') }}</p>
        </div>
        <div class="col-md-4">
            <label>@lang('fixed_asset.purchase_cost')</label>
            <p class="form-control-static">@format_currency($asset->purchase_cost)</p>
        </div>
    @endif
</div>
<div class="row">
    <div class="col-md-4">
        <div class="form-group">
            {!! Form::label('salvage_value', __('fixed_asset.salvage_value').':') !!}
            {!! Form::text('salvage_value', isset($asset) ? @num_format($asset->salvage_value) : 0, ['class' => 'form-control input_number']); !!}
        </div>
    </div>
    <div class="col-md-4">
        <div class="form-group">
            {!! Form::label('useful_life_months', __('fixed_asset.useful_life_months').':*') !!}
            {!! Form::number('useful_life_months', $asset->useful_life_months ?? 36, ['class' => 'form-control', 'required']); !!}
        </div>
    </div>
</div>
<div class="row">
    <div class="col-md-12"><h4>@lang('gl.account_mappings')</h4></div>
    <div class="col-md-4">
        <div class="form-group">
            {!! Form::label('asset_account_id', __('fixed_asset.asset_account').':') !!}
            {!! Form::select('asset_account_id', $accounts, $asset->asset_account_id ?? null, ['class' => 'form-control select2', 'style' => 'width:100%', 'placeholder' => __('lang_v1.none')]); !!}
        </div>
    </div>
    <div class="col-md-4">
        <div class="form-group">
            {!! Form::label('depreciation_account_id', __('fixed_asset.depreciation_account').':') !!}
            {!! Form::select('depreciation_account_id', $accounts, $asset->depreciation_account_id ?? null, ['class' => 'form-control select2', 'style' => 'width:100%', 'placeholder' => __('lang_v1.none')]); !!}
        </div>
    </div>
    <div class="col-md-4">
        <div class="form-group">
            {!! Form::label('accumulated_depreciation_account_id', __('fixed_asset.accumulated_depreciation_account').':') !!}
            {!! Form::select('accumulated_depreciation_account_id', $accounts, $asset->accumulated_depreciation_account_id ?? null, ['class' => 'form-control select2', 'style' => 'width:100%', 'placeholder' => __('lang_v1.none')]); !!}
        </div>
    </div>
</div>
