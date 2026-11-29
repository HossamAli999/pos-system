<div class="modal-dialog" role="document">
  <div class="modal-content">
    {!! Form::open(['url' => action([\App\Http\Controllers\FixedAssets\FixedAssetCategoryController::class, 'update'], [$category->id]), 'method' => 'put', 'id' => 'fixed_asset_category_edit_form']) !!}
    <div class="modal-header">
      <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      <h4 class="modal-title">@lang('fixed_asset.edit_category')</h4>
    </div>
    <div class="modal-body">
      <div class="form-group">
        {!! Form::label('name', __('fixed_asset.category_name').':*') !!}
        {!! Form::text('name', $category->name, ['class' => 'form-control', 'required']); !!}
      </div>
      <div class="form-group">
        {!! Form::label('default_asset_account_id', __('fixed_asset.default_asset_account').':') !!}
        {!! Form::select('default_asset_account_id', $accounts, $category->default_asset_account_id, ['class' => 'form-control select2', 'style' => 'width:100%', 'placeholder' => __('lang_v1.none')]); !!}
      </div>
      <div class="form-group">
        {!! Form::label('default_depreciation_account_id', __('fixed_asset.default_depreciation_account').':') !!}
        {!! Form::select('default_depreciation_account_id', $accounts, $category->default_depreciation_account_id, ['class' => 'form-control select2', 'style' => 'width:100%', 'placeholder' => __('lang_v1.none')]); !!}
      </div>
      <div class="form-group">
        {!! Form::label('default_accumulated_depreciation_account_id', __('fixed_asset.default_accumulated_depreciation_account').':') !!}
        {!! Form::select('default_accumulated_depreciation_account_id', $accounts, $category->default_accumulated_depreciation_account_id, ['class' => 'form-control select2', 'style' => 'width:100%', 'placeholder' => __('lang_v1.none')]); !!}
      </div>
    </div>
    <div class="modal-footer">
      <button type="submit" class="btn btn-primary">@lang('messages.save')</button>
      <button type="button" class="btn btn-default" data-dismiss="modal">@lang('messages.close')</button>
    </div>
    {!! Form::close() !!}
  </div>
</div>
