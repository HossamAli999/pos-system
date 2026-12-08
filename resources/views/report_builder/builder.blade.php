@extends('layouts.app')
@section('title', empty($report) ? __('report_builder.new_report') : __('report_builder.edit_report'))

@section('content')
<section class="content-header">
    <h1>{{ empty($report) ? __('report_builder.new_report') : __('report_builder.edit_report') }}</h1>
</section>

<section class="content">
    @if(empty($entities))
        <div class="alert alert-warning">@lang('report_builder.no_entities')</div>
    @else
    @if($errors->any())
        <div class="alert alert-danger">
            @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
        </div>
    @endif
    {!! Form::open([
        'url' => empty($report) ? action([\App\Http\Controllers\ReportBuilderController::class, 'store']) : action([\App\Http\Controllers\ReportBuilderController::class, 'update'], [$report->id]),
        'method' => empty($report) ? 'post' : 'put',
        'id' => 'rb_form',
    ]) !!}
    {!! Form::hidden('definition', null, ['id' => 'rb_definition']) !!}

    @component('components.widget', ['class' => 'box-primary'])
        <div class="row">
            <div class="col-md-4">
                <div class="form-group">
                    {!! Form::label('name', __('report_builder.name').':*') !!}
                    {!! Form::text('name', $report->name ?? null, ['class' => 'form-control', 'required', 'maxlength' => 191]); !!}
                </div>
            </div>
            <div class="col-md-4">
                <div class="form-group">
                    {!! Form::label('rb_entity', __('report_builder.data_source').':*') !!}
                    <select id="rb_entity" class="form-control">
                        @foreach($entities as $key => $entity)
                            <option value="{{ $key }}" @if(!empty($report) && $report->entity == $key) selected @endif>{{ $entity['label'] }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="col-md-4">
                <div class="form-group">
                    {!! Form::label('description', __('report_builder.description').':') !!}
                    {!! Form::text('description', $report->description ?? null, ['class' => 'form-control', 'maxlength' => 1000]); !!}
                </div>
            </div>
            <div class="col-md-12">
                <div class="checkbox">
                    <label>{!! Form::checkbox('is_shared', 1, $report->is_shared ?? false); !!} @lang('report_builder.is_shared')</label>
                </div>
            </div>
        </div>
    @endcomponent

    <div class="row">
        <div class="col-md-6">
            @component('components.widget', ['class' => 'box-solid', 'title' => __('report_builder.group_by')])
                <p class="help-block">@lang('report_builder.group_by_help')</p>
                <div id="rb_group_by"></div>
                <div id="rb_metrics_section" style="display:none;">
                    <hr>
                    <h4>@lang('report_builder.metrics')</h4>
                    <div id="rb_metrics"></div>
                    <button type="button" class="btn btn-xs btn-default" id="rb_add_metric"><i class="fa fa-plus"></i> @lang('report_builder.add_metric')</button>
                </div>
            @endcomponent
        </div>
        <div class="col-md-6" id="rb_columns_section">
            @component('components.widget', ['class' => 'box-solid', 'title' => __('report_builder.columns')])
                <p class="help-block">@lang('report_builder.columns_help')</p>
                <div id="rb_columns"></div>
            @endcomponent
        </div>
    </div>

    @component('components.widget', ['class' => 'box-solid', 'title' => __('report_builder.filters')])
        <div id="rb_filters"></div>
        <button type="button" class="btn btn-xs btn-default" id="rb_add_filter"><i class="fa fa-plus"></i> @lang('report_builder.add_filter')</button>
        <hr>
        <div class="row">
            <div class="col-md-3">
                <div class="form-group">
                    {!! Form::label('rb_sort_field', __('report_builder.sort_by').':') !!}
                    <select id="rb_sort_field" class="form-control"></select>
                </div>
            </div>
            <div class="col-md-2">
                <div class="form-group">
                    <label>&nbsp;</label>
                    <select id="rb_sort_dir" class="form-control">
                        <option value="asc">@lang('report_builder.ascending')</option>
                        <option value="desc">@lang('report_builder.descending')</option>
                    </select>
                </div>
            </div>
            <div class="col-md-2">
                <div class="form-group">
                    {!! Form::label('rb_limit', __('report_builder.row_limit').':') !!}
                    <input type="number" id="rb_limit" class="form-control" min="1" max="{{ $limits['max'] }}" value="{{ $limits['default'] }}">
                </div>
            </div>
            <div class="col-md-2">
                <div class="form-group">
                    {!! Form::label('rb_chart_type', __('report_builder.chart').':') !!}
                    <select id="rb_chart_type" class="form-control">
                        @foreach(['none', 'bar', 'line', 'pie'] as $chart)
                            <option value="{{ $chart }}">@lang('report_builder.chart_'.$chart)</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="col-md-3">
                <p class="help-block">@lang('report_builder.chart_help')</p>
            </div>
        </div>
    @endcomponent

    @component('components.widget', ['class' => 'box-primary', 'title' => __('report_builder.results')])
        <div class="row">
            <div class="col-md-3 rb_date_inputs">
                <div class="form-group">
                    {!! Form::label('rb_start_date', __('business.start_date').':') !!}
                    <input type="date" id="rb_start_date" class="form-control">
                </div>
            </div>
            <div class="col-md-3 rb_date_inputs">
                <div class="form-group">
                    {!! Form::label('rb_end_date', __('report_builder.end_date').':') !!}
                    <input type="date" id="rb_end_date" class="form-control">
                </div>
            </div>
            <div class="col-md-6">
                <label>&nbsp;</label><br>
                <button type="button" class="btn btn-default" id="rb_run"><i class="fa fa-play"></i> @lang('report_builder.run')</button>
                <button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> @lang('report_builder.save')</button>
            </div>
        </div>
        <div id="rb_chart" style="display:none; height: 360px; margin-bottom: 15px;"></div>
        <div id="rb_results"></div>
    @endcomponent
    {!! Form::close() !!}
    @endif
</section>
@stop

@section('javascript')
@if(!empty($entities))
@include('report_builder.partials.results_js')
<script type="text/javascript">
    $(document).ready(function() {
        var entities = @json($entities);
        var saved = @json(!empty($report) ? $report->definition : null);
        var L = {
            agg: { count: @json(__('report_builder.agg_count')), sum: @json(__('report_builder.agg_sum')), avg: @json(__('report_builder.agg_avg')), min: @json(__('report_builder.agg_min')), max: @json(__('report_builder.agg_max')) },
            op: { eq: @json(__('report_builder.op_eq')), neq: @json(__('report_builder.op_neq')), contains: @json(__('report_builder.op_contains')), gt: '>', gte: '>=', lt: '<', lte: '<=' },
        };

        function fields() { return entities[$('#rb_entity').val()].fields; }
        function esc(v) { return rb_escape(v); }

        function options(list, selected) {
            var html = '';
            $.each(list, function(value, label) {
                html += '<option value="' + esc(value) + '"' + (value == selected ? ' selected' : '') + '>' + esc(label) + '</option>';
            });
            return html;
        }

        function checkboxList(container, name, predicate, checked) {
            var html = '';
            $.each(fields(), function(key, f) {
                if (!predicate(f)) return;
                html += '<label style="display:inline-block; min-width: 200px; font-weight: normal;"><input type="checkbox" class="' + name + '" value="' + esc(key) + '"'
                    + (checked.indexOf(key) >= 0 ? ' checked' : '') + '> ' + esc(f.label) + '</label> ';
            });
            $(container).html(html);
        }

        function aggregatableFields() {
            var out = {};
            $.each(fields(), function(key, f) { if (f.aggregatable) out[key] = f.label; });
            return out;
        }

        function addMetric(metric) {
            metric = metric || { agg: 'sum', field: null };
            var row = $('<div class="form-inline rb_metric" style="margin-bottom:5px;">'
                + '<select class="form-control input-sm rb_metric_agg">' + options(L.agg, metric.agg) + '</select> '
                + '<select class="form-control input-sm rb_metric_field">' + options(aggregatableFields(), metric.field) + '</select> '
                + '<button type="button" class="btn btn-xs btn-danger rb_remove"><i class="fa fa-times"></i></button></div>');
            $('#rb_metrics').append(row);
            toggleMetricField(row);
        }

        function toggleMetricField(row) {
            row.find('.rb_metric_field').toggle(row.find('.rb_metric_agg').val() != 'count');
        }

        function addFilter(filter) {
            var list = {};
            $.each(fields(), function(key, f) { list[key] = f.label; });
            filter = filter || { field: Object.keys(list)[0], op: null, value: '' };
            var row = $('<div class="form-inline rb_filter" style="margin-bottom:5px;">'
                + '<select class="form-control input-sm rb_filter_field">' + options(list, filter.field) + '</select> '
                + '<select class="form-control input-sm rb_filter_op"></select> '
                + '<span class="rb_filter_value_wrap"></span> '
                + '<button type="button" class="btn btn-xs btn-danger rb_remove"><i class="fa fa-times"></i></button></div>');
            $('#rb_filters').append(row);
            refreshFilterRow(row, filter.op, filter.value);
        }

        function refreshFilterRow(row, op, value) {
            var f = fields()[row.find('.rb_filter_field').val()];
            var ops = {};
            f.operators.forEach(function(o) { ops[o] = L.op[o]; });
            row.find('.rb_filter_op').html(options(ops, op));
            var input;
            if (f.type == 'enum') {
                input = '<select class="form-control input-sm rb_filter_value">' + options(f.options, value) + '</select>';
            } else {
                var type = f.type == 'date' ? 'date' : ((f.type == 'number' || f.type == 'money') ? 'number' : 'text');
                input = '<input type="' + type + '" step="any" class="form-control input-sm rb_filter_value" value="' + esc(value || '') + '">';
            }
            row.find('.rb_filter_value_wrap').html(input);
        }

        function checkedValues(cls) {
            return $('.' + cls + ':checked').map(function() { return this.value; }).get();
        }

        function buildDefinition() {
            var def = {
                entity: $('#rb_entity').val(),
                group_by: checkedValues('rb_group'),
                columns: checkedValues('rb_column'),
                metrics: $('.rb_metric').map(function() {
                    return { agg: $(this).find('.rb_metric_agg').val(), field: $(this).find('.rb_metric_field').val() };
                }).get(),
                filters: $('.rb_filter').map(function() {
                    return { field: $(this).find('.rb_filter_field').val(), op: $(this).find('.rb_filter_op').val(), value: $(this).find('.rb_filter_value').val() };
                }).get(),
                limit: $('#rb_limit').val(),
                chart: $('#rb_chart_type').val(),
            };
            if ($('#rb_sort_field').val()) {
                def.sort = { field: $('#rb_sort_field').val(), dir: $('#rb_sort_dir').val() };
            }
            return def;
        }

        // Sort choices mirror the output columns: groups + totals, or the chosen columns.
        function refreshSort(selected) {
            var f = fields(), list = { '': '-' };
            var groups = checkedValues('rb_group');
            if (groups.length) {
                groups.forEach(function(k) { list[k] = f[k].label; });
                $('.rb_metric').each(function() {
                    var agg = $(this).find('.rb_metric_agg').val(), field = $(this).find('.rb_metric_field').val();
                    if (agg == 'count') list['count'] = L.agg.count;
                    else if (field) list[agg + '__' + field] = L.agg[agg] + ': ' + f[field].label;
                });
            } else {
                checkedValues('rb_column').forEach(function(k) { list[k] = f[k].label; });
            }
            var current = selected !== undefined ? selected : $('#rb_sort_field').val();
            $('#rb_sort_field').html(options(list, current));
        }

        function refreshMode() {
            var grouped = checkedValues('rb_group').length > 0;
            $('#rb_metrics_section').toggle(grouped);
            $('#rb_columns_section').toggle(!grouped);
            if (grouped && $('.rb_metric').length == 0) {
                addMetric({ agg: 'count' });
            }
            refreshSort();
        }

        function loadEntity(def) {
            def = def || {};
            var entity = entities[$('#rb_entity').val()];
            checkboxList('#rb_group_by', 'rb_group', function(f) { return f.groupable; }, def.group_by || []);
            checkboxList('#rb_columns', 'rb_column', function() { return true; }, def.columns || Object.keys(entity.fields).slice(0, 5));
            $('#rb_metrics').empty();
            (def.metrics || []).forEach(addMetric);
            $('#rb_filters').empty();
            (def.filters || []).forEach(addFilter);
            $('.rb_date_inputs').toggle(entity.has_date);
            refreshMode();
            refreshSort(def.sort ? def.sort.field : '');
            if (def.sort) $('#rb_sort_dir').val(def.sort.dir);
            $('#rb_results').empty();
            $('#rb_chart').hide().empty();
        }

        $('#rb_entity').on('change', function() { loadEntity(); });
        $(document).on('change', '.rb_group', refreshMode);
        $(document).on('change', '.rb_column, .rb_metric_field', function() { refreshSort(); });
        $(document).on('change', '.rb_metric_agg', function() { toggleMetricField($(this).closest('.rb_metric')); refreshSort(); });
        $(document).on('change', '.rb_filter_field', function() { refreshFilterRow($(this).closest('.rb_filter')); });
        $(document).on('click', '.rb_remove', function() { $(this).parent().remove(); refreshSort(); });
        $('#rb_add_metric').on('click', function() { addMetric(); refreshSort(); });
        $('#rb_add_filter').on('click', function() { addFilter(); });

        $('#rb_run').on('click', function() {
            $('#rb_results').html('<div class="text-center"><i class="fa fa-spinner fa-spin fa-2x"></i></div>');
            $.ajax({
                method: 'POST',
                url: @json(route('report-builder.run')),
                data: { definition: JSON.stringify(buildDefinition()), start_date: $('#rb_start_date').val(), end_date: $('#rb_end_date').val() },
                dataType: 'json',
                success: rb_render_result,
                error: function(xhr) {
                    $('#rb_results').empty();
                    toastr.error((xhr.responseJSON && xhr.responseJSON.message) || LANG.something_went_wrong);
                },
            });
        });

        $('#rb_form').on('submit', function() {
            $('#rb_definition').val(JSON.stringify(buildDefinition()));
        });

        if (saved) {
            $('#rb_limit').val(saved.limit);
            $('#rb_chart_type').val(saved.chart);
        }
        loadEntity(saved);
    });
</script>
@endif
@endsection
