{{-- ledger reports by location; with a location, business-wide entries (no location) are left out --}}
<div class="col-md-3">
    <div class="form-group">
        {!! Form::label('location_id', __('purchase.business_location').':') !!}
        {!! Form::select('location_id', $business_locations, $location_id, ['class' => 'form-control select2', 'style' => 'width:100%', 'id' => 'gl_location_id']); !!}
        @if(!empty($by_location))
            <p class="help-block">@lang('gl.location_filter_note')</p>
        @endif
    </div>
</div>
