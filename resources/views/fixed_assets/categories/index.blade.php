@extends('layouts.app')
@section('title', __('fixed_asset.categories'))

@section('content')

<section class="content-header">
    <h1>@lang('fixed_asset.categories')</h1>
</section>

<section class="content">
    @component('components.widget', ['class' => 'box-primary'])
        @slot('tool')
            <div class="box-tools">
                <button type="button" class="btn btn-block btn-primary btn-modal"
                    data-href="{{action([\App\Http\Controllers\FixedAssets\FixedAssetCategoryController::class, 'create'])}}"
                    data-container=".fixed_asset_category_modal">
                    <i class="fa fa-plus"></i> @lang('fixed_asset.add_category')
                </button>
            </div>
        @endslot

        <table class="table table-bordered table-striped" id="fixed_asset_category_table">
            <thead>
                <tr>
                    <th>@lang('fixed_asset.category_name')</th>
                    <th>@lang('messages.action')</th>
                </tr>
            </thead>
        </table>
    @endcomponent

    <div class="modal fade fixed_asset_category_modal" tabindex="-1" role="dialog"></div>
</section>

@stop

@section('javascript')
<script type="text/javascript">
    $(document).ready(function() {
        var fixed_asset_category_table = $('#fixed_asset_category_table').DataTable({
            processing: true,
            serverSide: true,
            ajax: '{{action([\App\Http\Controllers\FixedAssets\FixedAssetCategoryController::class, "index"])}}',
            columns: [
                { data: 'name', name: 'name' },
                { data: 'action', name: 'action', orderable: false, searchable: false },
            ],
        });

        $(document).on('submit', 'form#fixed_asset_category_add_form, form#fixed_asset_category_edit_form', function(e) {
            e.preventDefault();
            $.ajax({
                method: 'POST',
                url: $(this).attr('action'),
                dataType: 'json',
                data: $(this).serialize(),
                success: function(result) {
                    if (result.success === true) {
                        $('div.fixed_asset_category_modal').modal('hide');
                        toastr.success(result.msg);
                        fixed_asset_category_table.ajax.reload();
                    } else {
                        toastr.error(result.msg);
                    }
                },
            });
        });

        $(document).on('click', 'button.delete_fixed_asset_category_button', function() {
            swal({
                title: LANG.sure,
                text: "{{__('fixed_asset.confirm_delete_category')}}",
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
                                fixed_asset_category_table.ajax.reload();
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
