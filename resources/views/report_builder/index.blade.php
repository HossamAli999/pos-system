@extends('layouts.app')
@section('title', __('report_builder.report_builder'))

@section('content')
<section class="content-header">
    <h1>@lang('report_builder.report_builder') <small>@lang('report_builder.saved_reports')</small></h1>
</section>

<section class="content">
    @component('components.widget', ['class' => 'box-primary'])
        @can('report_builder.manage')
            @slot('tool')
                <div class="box-tools">
                    <a href="{{action([\App\Http\Controllers\ReportBuilderController::class, 'create'])}}" class="btn btn-primary"><i class="fa fa-plus"></i> @lang('report_builder.new_report')</a>
                </div>
            @endslot
        @endcan

        <table class="table table-bordered table-striped">
            <thead>
                <tr>
                    <th>@lang('report_builder.name')</th>
                    <th>@lang('report_builder.data_source')</th>
                    <th>@lang('report_builder.shared')</th>
                    <th>@lang('report_builder.owner')</th>
                    <th>@lang('messages.action')</th>
                </tr>
            </thead>
            <tbody>
            @forelse($reports as $report)
                @php
                    $can_edit = auth()->user()->can('report_builder.manage') && ($report->created_by == auth()->user()->id || $report->is_shared);
                @endphp
                <tr>
                    <td>
                        <a href="{{action([\App\Http\Controllers\ReportBuilderController::class, 'show'], [$report->id])}}">{{ $report->name }}</a>
                        @if(!empty($report->description))<br><small class="text-muted">{{ $report->description }}</small>@endif
                    </td>
                    <td>{{ $entities[$report->entity] ?? $report->entity }}</td>
                    <td>{!! $report->is_shared ? '<span class="label bg-green">'.__('report_builder.shared').'</span>' : '<span class="label bg-gray">'.__('report_builder.private').'</span>' !!}</td>
                    <td>{{ optional($report->creator)->user_full_name }}</td>
                    <td>
                        <a href="{{action([\App\Http\Controllers\ReportBuilderController::class, 'show'], [$report->id])}}" class="btn btn-xs btn-info"><i class="fa fa-play"></i> @lang('report_builder.run')</a>
                        @if($can_edit)
                            <a href="{{action([\App\Http\Controllers\ReportBuilderController::class, 'edit'], [$report->id])}}" class="btn btn-xs btn-primary"><i class="fa fa-edit"></i> @lang('messages.edit')</a>
                            <button type="button" class="btn btn-xs btn-danger delete_report_button" data-href="{{action([\App\Http\Controllers\ReportBuilderController::class, 'destroy'], [$report->id])}}"><i class="fa fa-trash"></i></button>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-center text-muted">@lang('report_builder.no_reports')</td></tr>
            @endforelse
            </tbody>
        </table>
    @endcomponent
</section>
@stop

@section('javascript')
<script type="text/javascript">
    $(document).ready(function() {
        $(document).on('click', '.delete_report_button', function() {
            var button = this;
            swal({ title: LANG.sure, text: @json(__('report_builder.confirm_delete')), icon: 'warning', buttons: true, dangerMode: true }).then((ok) => {
                if (ok) {
                    $.ajax({
                        method: 'DELETE',
                        url: $(button).data('href'),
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
                }
            });
        });
    });
</script>
@endsection
