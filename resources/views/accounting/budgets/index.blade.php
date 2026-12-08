@extends('layouts.app')
@section('title', __('budget.budgets'))

@section('content')

<section class="content-header">
    <h1>@lang('budget.budgets')</h1>
</section>

<section class="content">
    @component('components.widget', ['class' => 'box-primary'])
        @can('budget.manage')
            @slot('tool')
                <div class="box-tools">
                    <a href="{{action([\App\Http\Controllers\Accounting\BudgetController::class, 'create'])}}" class="btn btn-primary"><i class="fa fa-plus"></i> @lang('budget.add_budget')</a>
                </div>
            @endslot
        @endcan

        <table class="table table-bordered table-striped" id="budget_table" style="width:100%;">
            <thead>
                <tr>
                    <th>@lang('budget.name')</th>
                    <th>@lang('budget.fiscal_year')</th>
                    <th>@lang('budget.no_of_lines')</th>
                    <th>@lang('budget.is_active')</th>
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
        var budget_table = $('#budget_table').DataTable({
            processing: true,
            serverSide: true,
            ajax: '{{action([\App\Http\Controllers\Accounting\BudgetController::class, "index"])}}',
            columns: [
                { data: 'name', name: 'name' },
                { data: 'fiscal_year', name: 'fiscal_year' },
                { data: 'lines_count', name: 'lines_count', searchable: false },
                { data: 'is_active', name: 'is_active' },
                { data: 'action', name: 'action', orderable: false, searchable: false },
            ],
        });

        $(document).on('click', 'button.delete_budget_button', function() {
            swal({
                title: LANG.sure,
                text: "{{__('budget.confirm_delete_budget')}}",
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
                                budget_table.ajax.reload();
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
