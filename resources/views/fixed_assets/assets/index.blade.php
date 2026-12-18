@extends('layouts.app')
@section('title', __('fixed_asset.all_assets'))

@section('content')

<section class="content-header">
    <h1>@lang('fixed_asset.all_assets')</h1>
</section>

<section class="content">
    @component('components.widget', ['class' => 'box-primary'])
        @can('fixed_asset.manage')
            @slot('tool')
                <div class="box-tools">
                    <a href="{{action([\App\Http\Controllers\FixedAssets\FixedAssetController::class, 'create'])}}" class="btn btn-primary"><i class="fa fa-plus"></i> @lang('fixed_asset.add_asset')</a>
                </div>
            @endslot
        @endcan

        <table class="table table-bordered table-striped" id="fixed_asset_table" style="width:100%;">
            <thead>
                <tr>
                    <th>@lang('fixed_asset.code')</th>
                    <th>@lang('fixed_asset.name')</th>
                    <th>@lang('fixed_asset.category')</th>
                    <th>@lang('fixed_asset.purchase_cost')</th>
                    <th>@lang('fixed_asset.accumulated_depreciation')</th>
                    <th>@lang('fixed_asset.net_book_value')</th>
                    <th>@lang('fixed_asset.status')</th>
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
        $('#fixed_asset_table').DataTable({
            processing: true,
            serverSide: true,
            ajax: '{{action([\App\Http\Controllers\FixedAssets\FixedAssetController::class, "index"])}}',
            columns: [
                { data: 'code', name: 'fixed_assets.code' },
                { data: 'name', name: 'fixed_assets.name' },
                { data: 'category_name', name: 'c.name' },
                { data: 'purchase_cost', name: 'fixed_assets.purchase_cost', searchable: false },
                { data: 'accumulated_depreciation', name: 'fixed_assets.accumulated_depreciation', searchable: false },
                { data: 'net_book_value', name: 'net_book_value', orderable: false, searchable: false },
                { data: 'status', name: 'fixed_assets.status', searchable: false },
                { data: 'action', name: 'action', orderable: false, searchable: false },
            ],
        });
    });
</script>
@endsection
