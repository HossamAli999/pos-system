@extends('layouts.app')
@section('title', $report->name)

@section('content')
<section class="content-header">
    <h1>{{ $report->name }}
        @if(!empty($report->description))<small>{{ $report->description }}</small>@endif
    </h1>
</section>

<section class="content">
    @component('components.widget', ['class' => 'box-primary'])
        @slot('tool')
            <div class="box-tools">
                <a href="#" class="btn btn-xs btn-default rb_export" data-format="xlsx"><i class="fa fa-file-excel"></i> @lang('report_builder.export_xlsx')</a>
                <a href="#" class="btn btn-xs btn-default rb_export" data-format="csv"><i class="fa fa-file-csv"></i> @lang('report_builder.export_csv')</a>
                @if($can_edit)
                    <a href="{{action([\App\Http\Controllers\ReportBuilderController::class, 'edit'], [$report->id])}}" class="btn btn-xs btn-primary"><i class="fa fa-edit"></i> @lang('messages.edit')</a>
                @endif
            </div>
        @endslot

        <div class="row">
            @if($has_date)
                <div class="col-md-3">
                    <div class="form-group">
                        {!! Form::label('rb_start_date', __('business.start_date').':') !!}
                        <input type="date" id="rb_start_date" class="form-control">
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="form-group">
                        {!! Form::label('rb_end_date', __('report_builder.end_date').':') !!}
                        <input type="date" id="rb_end_date" class="form-control">
                    </div>
                </div>
            @endif
            <div class="col-md-3">
                <label>&nbsp;</label><br>
                <button type="button" class="btn btn-primary" id="rb_run"><i class="fa fa-play"></i> @lang('report_builder.run')</button>
            </div>
        </div>

        <div id="rb_chart" style="display:none; height: 360px; margin-bottom: 15px;"></div>
        <div id="rb_results"></div>
    @endcomponent
</section>
@stop

@section('javascript')
@include('report_builder.partials.results_js')
<script type="text/javascript">
    $(document).ready(function() {
        function rb_dates() {
            return { start_date: $('#rb_start_date').val() || '', end_date: $('#rb_end_date').val() || '' };
        }

        function rb_run() {
            var data = $.extend({ report_id: {{ $report->id }} }, rb_dates());
            $('#rb_results').html('<div class="text-center"><i class="fa fa-spinner fa-spin fa-2x"></i></div>');
            $.ajax({
                method: 'POST',
                url: @json(route('report-builder.run')),
                data: data,
                dataType: 'json',
                success: rb_render_result,
                error: function(xhr) {
                    $('#rb_results').empty();
                    toastr.error((xhr.responseJSON && xhr.responseJSON.message) || LANG.something_went_wrong);
                },
            });
        }

        $('#rb_run').on('click', rb_run);
        $('.rb_export').on('click', function(e) {
            e.preventDefault();
            var params = $.extend({ format: $(this).data('format') }, rb_dates());
            window.location = @json(route('report-builder.export', [$report->id])) + '?' + $.param(params);
        });

        rb_run();
    });
</script>
@endsection
