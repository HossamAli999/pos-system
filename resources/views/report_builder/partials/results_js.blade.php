<script type="text/javascript">
    var report_builder_lang = {
        truncated: @json(__('report_builder.truncated')),
        no_rows: @json(__('report_builder.no_rows')),
    };

    function rb_escape(value) {
        return $('<div>').text(value === null || value === undefined ? '' : String(value)).html();
    }

    function rb_format(value, type) {
        if (value === null || value === undefined) {
            return '';
        }
        if (type == 'money') {
            return __currency_trans_from_en(value, true);
        }
        if (type == 'number') {
            return __number_f(value);
        }
        return rb_escape(value);
    }

    // Renders a run result ({columns, rows, truncated, limit, chart, grouped}) into
    // #rb_results (table) and #rb_chart (Highcharts, grouped reports only).
    function rb_render_result(result) {
        var columns = result.columns;
        var html = '';
        if (result.truncated) {
            html += '<div class="alert alert-warning">' + rb_escape(report_builder_lang.truncated.replace(':limit', result.limit)) + '</div>';
        }
        html += '<div class="table-responsive"><table class="table table-bordered table-striped" id="rb_result_table"><thead><tr>';
        columns.forEach(function(c) {
            html += '<th>' + rb_escape(c.label) + '</th>';
        });
        html += '</tr></thead><tbody>';
        if (result.rows.length == 0) {
            html += '<tr><td colspan="' + columns.length + '" class="text-center text-muted">' + rb_escape(report_builder_lang.no_rows) + '</td></tr>';
        }
        result.rows.forEach(function(row) {
            html += '<tr>';
            columns.forEach(function(c) {
                var cls = (c.type == 'money' || c.type == 'number') ? ' class="text-right"' : '';
                html += '<td' + cls + '>' + rb_format(row[c.key], c.type) + '</td>';
            });
            html += '</tr>';
        });

        // Totals row for summable columns (count/sum metrics and money/number detail columns).
        var totals = {}, has_totals = false;
        columns.forEach(function(c) {
            var summable = (c.type == 'money' || c.type == 'number') && !/^(avg|min|max)__/.test(c.key);
            if (summable && result.rows.length > 0) {
                totals[c.key] = result.rows.reduce(function(s, r) { return s + (parseFloat(r[c.key]) || 0); }, 0);
                has_totals = true;
            }
        });
        if (has_totals) {
            html += '</tbody><tfoot><tr class="bg-gray font-17 footer-total">';
            columns.forEach(function(c, i) {
                if (totals.hasOwnProperty(c.key)) {
                    html += '<td class="text-right"><strong>' + rb_format(totals[c.key], c.type) + '</strong></td>';
                } else {
                    html += '<td>' + (i == 0 ? '<strong>' + rb_escape(LANG.total || 'Total') + '</strong>' : '') + '</td>';
                }
            });
            html += '</tr></tfoot>';
        } else {
            html += '</tbody>';
        }
        html += '</table></div>';
        $('#rb_results').html(html);

        rb_render_chart(result);
    }

    function rb_render_chart(result) {
        var $chart = $('#rb_chart');
        if (!result.grouped || result.chart == 'none' || result.rows.length == 0 || typeof Highcharts == 'undefined') {
            $chart.hide().empty();
            return;
        }

        var group_cols = result.columns.filter(function(c) { return !(c.type == 'money' || c.type == 'number'); });
        var metric_cols = result.columns.filter(function(c) { return c.type == 'money' || c.type == 'number'; });
        var categories = result.rows.map(function(r) {
            return group_cols.map(function(c) { return r[c.key] === null ? '-' : String(r[c.key]); }).join(' / ');
        });

        var series;
        if (result.chart == 'pie') {
            var m = metric_cols[0];
            series = [{
                name: m.label,
                data: result.rows.map(function(r, i) { return { name: categories[i], y: parseFloat(r[m.key]) || 0 }; }),
            }];
        } else {
            series = metric_cols.map(function(m) {
                return { name: m.label, data: result.rows.map(function(r) { return parseFloat(r[m.key]) || 0; }) };
            });
        }

        $chart.show();
        Highcharts.chart('rb_chart', {
            chart: { type: result.chart == 'bar' ? 'column' : result.chart },
            title: { text: null },
            credits: { enabled: false },
            xAxis: result.chart == 'pie' ? undefined : { categories: categories },
            yAxis: { title: { text: null } },
            series: series,
        });
    }
</script>
