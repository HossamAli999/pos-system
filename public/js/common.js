//This file contains all common functionality for the application
$(document).on('submit', 'form', function (e) {
    if (!__is_online()) {
        e.preventDefault();
        toastr.error(LANG.not_connected_to_a_network);
        return false;
    }

    var $buttons = $(this).find('button[type="submit"]');
    $buttons.attr('disabled', true);

    // a form that reloads the page keeps its button off (no double posts); one
    // saved over AJAX (its handler prevented the default) gets it back once the
    // request is answered, so a refused save can be corrected and sent again
    setTimeout(function () {
        if (!e.isDefaultPrevented()) {
            return;
        }
        if ($.active > 0) {
            $(document).one('ajaxStop', function () {
                $buttons.attr('disabled', false);
            });
        } else {
            $buttons.attr('disabled', false);
        }
    }, 0);
});
$(document).ready(function () {
    window.addEventListener('online', updateOnlineStatus);
    window.addEventListener('offline', updateOnlineStatus);

    // the session ended (signed out, user or business deactivated, expired):
    // go to the login page instead of leaving a table or form waiting
    $(document).ajaxError(function (event, jqXHR) {
        if ((jqXHR.status === 401 || jqXHR.status === 419) && !window.__session_ended) {
            window.__session_ended = true;
            var msg = jqXHR.responseJSON && jqXHR.responseJSON.msg ? jqXHR.responseJSON.msg : LANG.session_ended;
            if (typeof toastr !== 'undefined' && msg) {
                toastr.error(msg);
            }
            setTimeout(function () {
                window.location.href = base_path + '/login';
            }, 1500);
        }
    });

    // a table that fails to load: no browser alert box in English; a session that
    // ended is left to the handler above, anything else is a plain notice
    if ($.fn.dataTable) {
        $.fn.dataTable.ext.errMode = function (settings, techNote, message) {
            var xhr = settings.jqXHR;
            if (xhr && (xhr.status === 401 || xhr.status === 419)) {
                return;
            }
            console.warn(message);
            if (typeof toastr !== 'undefined') {
                toastr.error(LANG.something_went_wrong || message);
            }
        };
    }

    $.ajaxSetup({
        beforeSend: function (jqXHR, settings) {
            if (!__is_online()) {
                toastr.error(LANG.not_connected_to_a_network);
                return false;
            }
            if (settings.url.indexOf('http') === -1) {
                settings.url = base_path + settings.url;
            }
        },
    });

    update_font_size();
    if ($('#status_span').length) {
        var status = $('#status_span').attr('data-status');
        if (status === '1') {
            toastr.success($('#status_span').attr('data-msg'));
        } else if (status == '' || status === '0') {
            toastr.error($('#status_span').attr('data-msg'));
        }
    }

    //Default setting for select2
    $.fn.select2.defaults.set('minimumResultsForSearch', 6);
    if ($('html').attr('dir') == 'rtl') {
        $.fn.select2.defaults.set('dir', 'rtl');
    }
    $.fn.datepicker.defaults.todayHighlight = true;
    $.fn.datepicker.defaults.autoclose = true;
    $.fn.datepicker.defaults.format = datepicker_date_format;

    //Toastr setting
    toastr.options.preventDuplicates = true;
    toastr.options.timeOut = '3000';

    //Play notification sound on success, error and warning
    toastr.options.onShown = function () {
        if ($(this).hasClass('toast-success')) {
            var audio = $('#success-audio')[0];
            if (audio !== undefined) {
                audio.play();
            }
        } else if ($(this).hasClass('toast-error')) {
            var audio = $('#error-audio')[0];
            if (audio !== undefined) {
                audio.play();
            }
        } else if ($(this).hasClass('toast-warning')) {
            var audio = $('#warning-audio')[0];
            if (audio !== undefined) {
                audio.play();
            }
        }
    };

    //Default setting for jQuey validator
    jQuery.validator.setDefaults({
        errorPlacement: function (error, element) {
            if (element.hasClass('select2') && element.parent().hasClass('input-group')) {
                error.insertAfter(element.parent());
            } else if (element.hasClass('select2')) {
                error.insertAfter(element.next('span.select2-container'));
            } else if (element.parent().hasClass('input-group')) {
                error.insertAfter(element.parent());
            } else if (element.parent().hasClass('multi-input')) {
                error.insertAfter(element.closest('.multi-input'));
            } else if (element.parent().hasClass('input_inline')) {
                error.insertAfter(element.parent());
            } else if (element.hasClass('upload-element')) {
                error.insertAfter(element.closest('.input-group'));
            } else {
                error.insertAfter(element);
            }
        },

        invalidHandler: function () {
            toastr.error(LANG.some_error_in_input_field);
        },
    });

    jQuery.validator.addMethod(
        'max-value',
        function (value, element, param) {
            var is_draft = false;
            if (
                $(element).hasClass('pos_quantity') &&
                $('select#status').length &&
                $('select#status').val() !== 'final'
            ) {
                is_draft = true;
            }
            return is_draft || this.optional(element) || !(param < __number_uf(value));
        },
        function (params, element) {
            return $(element).data('msg-max-value');
        }
    );

    jQuery.validator.addMethod('abs_digit', function (value, element) {
        return this.optional(element) || Number.isInteger(Math.abs(__number_uf(value)));
    });

    //Set global currency to be used in the application
    __currency_symbol = $('input#__symbol').val();
    __currency_thousand_separator = $('input#__thousand').val();
    __currency_decimal_separator = $('input#__decimal').val();
    __currency_symbol_placement = $('input#__symbol_placement').val();
    if ($('input#__precision').length > 0) {
        __currency_precision = $('input#__precision').val();
    } else {
        __currency_precision = 2;
    }

    if ($('input#__quantity_precision').length > 0) {
        __quantity_precision = $('input#__quantity_precision').val();
    } else {
        __quantity_precision = 2;
    }

    //Set page level currency to be used for some pages. (Purchase page)
    if ($('input#p_symbol').length > 0) {
        __p_currency_symbol = $('input#p_symbol').val();
        __p_currency_thousand_separator = $('input#p_thousand').val();
        __p_currency_decimal_separator = $('input#p_decimal').val();
    }

    __currency_convert_recursively($(document), $('input#p_symbol').length);

    // Export formats live in one "Export" menu instead of three buttons in
    // every table toolbar; Print and Columns stay one click away.
    var export_formats = [
        {
            extend: 'csv',
            text: '<i class="fa fa-file-csv" aria-hidden="true"></i> ' + LANG.export_to_csv,
            className: 'btn-sm',
            exportOptions: {
                columns: ':visible',
            },
            footer: true,
        },
        {
            extend: 'excel',
            text: '<i class="fa fa-file-excel" aria-hidden="true"></i> ' + LANG.export_to_excel,
            className: 'btn-sm',
            exportOptions: {
                columns: ':visible',
            },
            footer: true,
        },
    ];
    var pdf_btn = {
        extend: 'pdf',
        text: '<i class="fa fa-file-pdf" aria-hidden="true"></i> ' + LANG.export_to_pdf,
        className: 'btn-sm',
        exportOptions: {
            columns: ':visible',
        },
        footer: true,
        orientation: 'landscape',
        pageSize: 'A4',
        // DataTables' pdf button renders through pdfmake with a plain black-
        // on-white default (no color, hairline borders) — this is the one
        // place this is configured, shared by every list page's Export to
        // PDF button, so restyling it here fixes it app-wide in one place.
        customize: function (doc) {
            doc.defaultStyle.fontSize = 9;
            doc.defaultStyle.color = '#33362f';

            if (doc.styles.title) {
                doc.styles.title.fontSize = 14;
                doc.styles.title.color = '#1f2320';
                doc.styles.title.margin = [0, 0, 0, 10];
            }

            if (doc.styles.tableHeader) {
                doc.styles.tableHeader.fillColor = '#c84b16';
                doc.styles.tableHeader.color = '#ffffff';
                doc.styles.tableHeader.fontSize = 9;
                doc.styles.tableHeader.alignment = 'left';
            }

            doc.pageMargins = [24, 32, 24, 32];

            // Every DataTables-generated table in doc.content gets the same
            // token-based border/row treatment (hairline warm-stone borders
            // instead of pdfmake's default thin black grid, plus a subtle
            // zebra stripe for readability on wide exports).
            doc.content.forEach(function (block) {
                if (block && block.table) {
                    block.layout = {
                        hLineWidth: function () { return 0.5; },
                        vLineWidth: function () { return 0.5; },
                        hLineColor: function () { return '#e4e1d9'; },
                        vLineColor: function () { return '#e4e1d9'; },
                        paddingTop: function () { return 4; },
                        paddingBottom: function () { return 4; },
                        fillColor: function (rowIndex) {
                            return rowIndex > 0 && rowIndex % 2 === 0 ? '#f7f5f1' : null;
                        },
                    };
                }
            });
        },
    };

    if (non_utf8_languages.indexOf(app_locale) == -1) {
        export_formats.push(pdf_btn);
    }

    var buttons = [
        {
            extend: 'collection',
            text: '<i class="fa fa-download" aria-hidden="true"></i> ' + (LANG.export || 'Export'),
            className: 'btn-sm dt-export-menu',
            autoClose: true,
            buttons: export_formats,
        },
        {
            extend: 'print',
            text: '<i class="fa fa-print" aria-hidden="true"></i> ' + LANG.print,
            className: 'btn-sm',
            exportOptions: {
                columns: ':visible',
                stripHtml: true,
            },
            footer: true,
            customize: function (win) {
                if ($('.print_table_part').length > 0) {
                    $($('.print_table_part').html()).insertBefore(
                        $(win.document.body).find('table')
                    );
                }
                if ($(win.document.body).find('table.hide-footer').length) {
                    $(win.document.body).find('table.hide-footer tfoot').remove();
                }
                __currency_convert_recursively($(win.document.body).find('table'));
            },
        },
        {
            extend: 'colvis',
            text: '<i class="fa fa-columns" aria-hidden="true"></i> ' + (LANG.columns || LANG.col_vis),
            className: 'btn-sm',
        },
    ];

    if ($('#view_export_buttons').length < 1) {
        buttons = [];
    }
    //Datables
    jQuery.extend($.fn.dataTable.defaults, {
        //Uncomment below line to enable save state of datatable.
        //stateSave: true,
        fixedHeader: true,
        // search on one side, page size and tools on the other; info and
        // paging share the footer line (styles: .dt-toolbar in _craft.scss)
        dom: '<"dt-toolbar"<"dt-toolbar__search"f><"dt-toolbar__tools"lB>>rt<"dt-footer"ip>',
        buttons: buttons,
        aLengthMenu: [
            [25, 50, 100, 200, 500, 1000, -1],
            [25, 50, 100, 200, 500, 1000, LANG.all],
        ],
        iDisplayLength: __default_datatable_page_entries,
        language: {
            searchPlaceholder: LANG.search + ' ...',
            search: '',
            lengthMenu: LANG.show + ' _MENU_ ' + LANG.entries,
            emptyTable: LANG.table_emptyTable,
            info: LANG.table_info,
            infoEmpty: LANG.table_infoEmpty,
            loadingRecords: LANG.table_loadingRecords,
            processing: LANG.table_processing,
            zeroRecords: LANG.table_zeroRecords,
            paginate: {
                first: LANG.first,
                last: LANG.last,
                next: LANG.next,
                previous: LANG.previous,
            },
        },
    });

    //Skeleton loader for any DataTable with processing:true enabled — one
    //shared handler instead of per-page markup/JS, since DataTables fires
    //processing.dt on every table that has the option turned on regardless
    //of which page it's on.
    $(document).on('processing.dt', function (e, settings, processing) {
        var $wrapper = $(settings.nTableWrapper);
        var $table = $(settings.nTable);
        if (processing) {
            if ($wrapper.find('> .dt-skeleton').length === 0) {
                var $skeleton = $('<div class="dt-skeleton"></div>');
                var cols = $table.find('thead th').length || 5;
                for (var r = 0; r < 6; r++) {
                    var $row = $('<div class="dt-skeleton__row"></div>');
                    for (var c = 0; c < cols; c++) {
                        $row.append('<span class="dt-skeleton__cell"></span>');
                    }
                    $skeleton.append($row);
                }
                $wrapper.css('position', 'relative').append($skeleton);
            }
        } else {
            $wrapper.find('> .dt-skeleton').remove();
        }
    });

    if ($('input#iraqi_selling_price_adjustment').length > 0) {
        iraqi_selling_price_adjustment = true;
    } else {
        iraqi_selling_price_adjustment = false;
    }

    //Input number
    $(document).on(
        'click',
        '.input-number .quantity-up, .input-number .quantity-down',
        function () {
            var input = $(this).closest('.input-number').find('input');
            var qty = __read_number(input);
            var step = 1;
            if (input.data('step')) {
                step = input.data('step');
            }
            var min = parseFloat(input.data('min'));
            var max = parseFloat(input.data('max'));

            if ($(this).hasClass('quantity-up')) {
                //if max reached return false
                if (typeof max != 'undefined' && qty + step > max) {
                    return false;
                }

                __write_number(input, qty + step);
                input.change();
            } else if ($(this).hasClass('quantity-down')) {
                //if max reached return false
                if (typeof min != 'undefined' && qty - step < min) {
                    return false;
                }

                __write_number(input, qty - step);
                input.change();
            }
        }
    );

    $('div.pos-tab-menu>div.list-group>a').click(function (e) {
        e.preventDefault();
        $(this).siblings('a.active').removeClass('active');
        $(this).addClass('active');
        var index = $(this).index();
        $('div.pos-tab>div.pos-tab-content').removeClass('active');
        $('div.pos-tab>div.pos-tab-content').eq(index).addClass('active');
    });

    $('.scroll-top-bottom').each(function () {
        $(this).topScrollbar();
    });

    $('.datetimepicker').datetimepicker({
        format: moment_date_format + ' ' + moment_time_format,
        ignoreReadonly: true,
    });
});

//Default settings for daterangePicker
var ranges = {};
ranges[LANG.today] = [moment(), moment()];
ranges[LANG.yesterday] = [moment().subtract(1, 'days'), moment().subtract(1, 'days')];
ranges[LANG.last_7_days] = [moment().subtract(6, 'days'), moment()];
ranges[LANG.last_30_days] = [moment().subtract(29, 'days'), moment()];
ranges[LANG.this_month] = [moment().startOf('month'), moment().endOf('month')];
ranges[LANG.last_month] = [
    moment().subtract(1, 'month').startOf('month'),
    moment().subtract(1, 'month').endOf('month'),
];
ranges[LANG.this_month_last_year] = [
    moment().subtract(1, 'year').startOf('month'),
    moment().subtract(1, 'year').endOf('month'),
];
ranges[LANG.this_year] = [moment().startOf('year'), moment().endOf('year')];
ranges[LANG.last_year] = [
    moment().startOf('year').subtract(1, 'year'),
    moment().endOf('year').subtract(1, 'year'),
];
ranges[LANG.this_financial_year] = [financial_year.start, financial_year.end];
ranges[LANG.last_financial_year] = [
    moment(financial_year.start._i).subtract(1, 'year'),
    moment(financial_year.end._i).subtract(1, 'year'),
];

var dateRangeSettings = {
    ranges: ranges,
    startDate: financial_year.start,
    endDate: financial_year.end,
    locale: {
        cancelLabel: LANG.clear,
        applyLabel: LANG.apply,
        customRangeLabel: LANG.custom_range,
        format: moment_date_format,
        toLabel: '~',
    },
};

//Check for number string in input field, if data-decimal is 0 then don't allow decimal symbol
$(document).on('keypress', 'input.input_number', function (event) {
    var is_decimal = $(this).data('decimal');

    if (is_decimal == 0) {
        if (__currency_decimal_separator == '.') {
            var regex = new RegExp(/^[0-9,-]+$/);
        } else {
            var regex = new RegExp(/^[0-9.-]+$/);
        }
    } else {
        var regex = new RegExp(/^[0-9.,-]+$/);
    }

    var key = String.fromCharCode(!event.charCode ? event.which : event.charCode);
    if (!regex.test(key)) {
        event.preventDefault();
        return false;
    }
});

//Select all input values on click
$(document).on('click', 'input', function (event) {
    $(this).select();
});


$(document).on('click', '.sidebar-toggle', function () {
    var sidebar_collapse = localStorage.getItem('upos_sidebar_collapse');
    if ($('body').hasClass('sidebar-collapse')) {
        localStorage.setItem('upos_sidebar_collapse', 'false');
    } else {
        localStorage.setItem('upos_sidebar_collapse', 'true');
    }
});

//Ask for confirmation for links
$(document).on('click', 'a.link_confirmation', function (e) {
    e.preventDefault();
    swal({
        title: LANG.sure,
        icon: 'warning',
        buttons: true,
        dangerMode: true,
    }).then((confirmed) => {
        if (!confirmed) {
            return;
        }
        // data-method="post": destructive actions are sent as a POST with the
        // CSRF token instead of a plain link anyone could trigger
        if (($(this).data('method') || '').toLowerCase() === 'post') {
            $('<form method="POST"></form>')
                .attr('action', $(this).attr('href'))
                .append($('<input type="hidden" name="_token">').val($('meta[name="csrf-token"]').attr('content')))
                .appendTo('body')
                .submit();
        } else {
            window.location.href = $(this).attr('href');
        }
    });
});

//Change max quantity rule if lot number changes
$('table#stock_adjustment_product_table tbody').on('change', 'select.lot_number', function () {
    var tr = $(this).closest('tr');
    var qty_element = tr.find('input.product_quantity');
    var qty_available_el = tr.find('.qty_available_text');

    var multiplier = 1;
    var unit_name = '';
    var sub_unit_length = tr.find('select.sub_unit').length;
    if (sub_unit_length > 0) {
        var select = tr.find('select.sub_unit');
        multiplier = parseFloat(select.find(':selected').data('multiplier'));
        unit_name = select.find(':selected').data('unit_name');
    }

    if ($(this).val()) {
        var lot_qty = $('option:selected', $(this)).data('qty_available');
        var max_err_msg = $('option:selected', $(this)).data('msg-max');

        if (sub_unit_length > 0) {
            lot_qty = lot_qty / multiplier;
            var lot_qty_formated = __number_f(lot_qty, false);
            max_err_msg = __translate('lot_max_qty_error', {
                max_val: lot_qty_formated,
                unit_name: unit_name,
            });
        }

        qty_element.attr('data-rule-max-value', lot_qty);
        qty_element.attr('data-msg-max-value', max_err_msg);

        qty_element.rules('add', {
            'max-value': lot_qty,
            messages: {
                'max-value': max_err_msg,
            },
        });
        if (qty_available_el.length) {
            qty_available_el.text(__currency_trans_from_en(lot_qty, false));
        }
    } else {
        var default_qty = qty_element.data('qty_available');
        var default_err_msg = qty_element.data('msg_max_default');

        if (sub_unit_length > 0) {
            default_qty = default_qty / multiplier;
            var lot_qty_formated = __number_f(default_qty, false);
            default_err_msg = __translate('pos_max_qty_error', {
                max_val: lot_qty_formated,
                unit_name: unit_name,
            });
        }

        qty_element.attr('data-rule-max-value', default_qty);
        qty_element.attr('data-msg-max-value', default_err_msg);

        qty_element.rules('add', {
            'max-value': default_qty,
            messages: {
                'max-value': default_err_msg,
            },
        });

        if (qty_available_el.length) {
            qty_available_el.text(__currency_trans_from_en(default_qty, false));
        }
    }
    qty_element.trigger('change');
});
$('button#btnCalculator, button#return_sale').hover(function () {
    $(this).tooltip('show');
});
$('button#return_sale').click(function () {
    $(this).popover('toggle');
});
$(document).on('mouseleave', 'button#btnCalculator, button#return_sale', function (e) {
    $(this).tooltip('hide');
});

jQuery.validator.addMethod(
    'min-value',
    function (value, element, param) {
        return this.optional(element) || !(param > __number_uf(value));
    },
    function (params, element) {
        return $(element).data('min-value');
    }
);

$(document).on('click', '.view_uploaded_document', function (e) {
    e.preventDefault();
    var src = $(this).data('href');
    var html =
        '<div class="modal-dialog" role="document"><div class="modal-content"><div class="modal-header"><button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button></div><div class="modal-body"><img src="' +
        src +
        '" class="img-responsive" alt="Uploaded Document"></div><div class="modal-footer"><button type="button" class="btn btn-default" data-dismiss="modal">Close</button> <a href="' +
        src +
        '" class="btn btn-success" download=""><i class="fa fa-download"></i> Download</a></div></div></div>';
    $('div.view_modal').html(html).modal('show');
});

$(document).on('click', '#accordion .box-header', function (e) {
    if (e.target.tagName == 'A' || e.target.tagName == 'I') {
        return false;
    }
    $(this).find('.box-title a').click();
});

$(document).on('shown.bs.modal', '.contains_select2, .view_modal', function () {
    $(this)
        .find('.select2')
        .each(function () {
            var $p = $(this).parent();
            $(this).select2({ dropdownParent: $p });
        });
});

//common configuration : tinyMCE editor
tinymce.overrideDefaults({
    height: 300,
    theme: 'silver',
    plugins: [
        'advlist autolink link image lists charmap print preview hr anchor pagebreak',
        'searchreplace wordcount visualblocks visualchars code fullscreen insertdatetime media nonbreaking',
        'table template paste help',
    ],
    toolbar:
        'undo redo | styleselect | bold italic | alignleft aligncenter alignright alignjustify |' +
        ' bullist numlist outdent indent | link image | print preview media fullpage | ' +
        'forecolor backcolor',
    menu: {
        favs: { title: 'My Favorites', items: 'code | searchreplace' },
    },
    menubar: 'favs file edit view insert format tools table help',
});

// Prevent Bootstrap dialog from blocking focusin
$(document).on('focusin', function (e) {
    if ($(e.target).closest('.tox-tinymce-aux, .moxman-window, .tam-assetmanager-root').length) {
        e.stopImmediatePropagation();
    }
});

//search parameter in url
function urlSearchParam(param) {
    var results = new RegExp('[?&]' + param + '=([^&#]*)').exec(window.location.href);
    if (results == null) {
        return null;
    } else {
        return results[1];
    }
}

// For dropdown hidden issue
// (function() {
//   var dropdownMenu;
//   $('table').on('show.bs.dropdown', function(e) {
//     dropdownMenu = $(e.target).find('.dropdown-menu');
//     $('body').append(dropdownMenu.detach());
//     var eOffset = $(e.target).offset();
//     if(dropdownMenu.hasClass('dropdown-menu-right')) {
//         dropdownMenu.css({
//             'display': 'block',
//             'top': eOffset.top + $(e.target).outerHeight(),
//             'left': 'auto',
//             'right': 0
//         });
//     } else {
//         dropdownMenu.css({
//             'display': 'block',
//             'top': eOffset.top + $(e.target).outerHeight(),
//             'left': eOffset.left
//         });
//     }
//   });
//   $('table').on('hide.bs.dropdown', function(e) {
//     $(e.target).append(dropdownMenu.detach());
//     dropdownMenu.hide();
//   });
// })();

function updateOnlineStatus() {
    if (!__is_online()) {
        $('#online_indicator').removeClass('text-success');
        $('#online_indicator').addClass('text-danger');
    } else {
        $('#online_indicator').removeClass('text-danger');
        $('#online_indicator').addClass('text-success');
    }
}

$(document).on('change', '.cash_denomination', function () {
    var total = 0;
    var table = $(this).closest('table');
    table.find('tbody tr').each(function () {
        var denomination = parseFloat($(this).find('.cash_denomination').attr('data-denomination'));
        var count = $(this).find('.cash_denomination').val()
            ? parseInt($(this).find('.cash_denomination').val())
            : 0;
        var subtotal = denomination * count;
        total = total + subtotal;
        $(this).find('span.denomination_subtotal').text(__currency_trans_from_en(subtotal, true));
    });

    table.find('span.denomination_total').text(__currency_trans_from_en(total, true));
    table.find('input.denomination_total_amount').val(total);
});

//autofocus select2 search input
let forceFocusFn = function () {
    // Gets the search input of the opened select2
    var searchInput = document.querySelector('.select2-container--open .select2-search__field');
    // If exists
    if (searchInput) searchInput.focus(); // focus
};

// Every time a select2 is opened
$(document).on('select2:open', () => {
    // We use a timeout because when a select2 is already opened and you open a new one, it has to wait to find the appropiate
    setTimeout(() => forceFocusFn(), 200);
});

function copyToClipboard(element_id) {
    var temp = $('<input>');
    $('body').append(temp);
    temp.val($('#' + element_id).text()).select();
    document.execCommand('copy');
    temp.remove();
    toastr.success(LANG.copied_to_clipboard);
}

// Chart theme. The same options are in resources/js/bootstrap.js, but the
// compiled vendor.js is committed and only rebuilt occasionally, so they are
// applied here too: this file loads after vendor.js and before any page's
// chart script.
if (typeof Highcharts !== 'undefined') {
    Highcharts.setOptions({
    colors: ['#e56828', '#1f7fc4', '#12895a', '#a16207', '#8b5cf6', '#ca5333'],
    chart: {
        style: { fontFamily: "'Plus Jakarta Sans', 'IBM Plex Sans Arabic', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif" },
        backgroundColor: 'transparent',
    },
    title: { style: { color: '#1d1e22', fontWeight: '700' } },
    xAxis: {
        lineColor: '#e2e2e4',
        tickColor: '#e2e2e4',
        labels: { style: { color: '#6f717a', fontSize: '12px' } },
        title: { style: { color: '#565861' } },
    },
    yAxis: {
        gridLineColor: '#ebebec',
        labels: { style: { color: '#6f717a', fontSize: '12px' } },
        // Highcharts' default axis title is the English word "Values".
        title: { text: null, style: { color: '#565861' } },
    },
    plotOptions: { series: { lineWidth: 2.5, marker: { radius: 3 } } },
    legend: { itemStyle: { color: '#2b2c31', fontWeight: '600' }, itemHoverStyle: { color: '#c84b16' } },
    credits: { enabled: false },
});
}

// Dark mode toggle in the header. The choice lives in localStorage and is
// applied by an inline script in layouts/app.blade.php before first paint.
$(document).on('click', '#theme_toggle', function() {
    var dark = document.documentElement.getAttribute('data-theme') !== 'dark';
    if (dark) {
        document.documentElement.setAttribute('data-theme', 'dark');
    } else {
        document.documentElement.removeAttribute('data-theme');
    }
    try {
        localStorage.setItem('pos-theme', dark ? 'dark' : 'light');
    } catch (e) {}
    sync_theme_toggle();
});
function sync_theme_toggle() {
    var dark = document.documentElement.getAttribute('data-theme') === 'dark';
    $('#theme_toggle')
        .attr('aria-pressed', dark ? 'true' : 'false')
        .find('i')
        .toggleClass('fa-moon', !dark)
        .toggleClass('fa-sun', dark);
}
$(document).ready(sync_theme_toggle);

// Rich text editors follow dark mode (applies to editors created after page
// load; an open editor keeps its look until the next page load).
if (typeof tinymce !== 'undefined' && document.documentElement.getAttribute('data-theme') === 'dark') {
    tinymce.overrideDefaults({ skin: 'oxide-dark', content_css: 'dark' });
}

// pdfmake (~2MB with its fonts) is no longer in vendor.js: it loads the first
// time a table is exported to PDF. DataTables only shows the PDF button when
// pdfmake is present, so report it as available and load it on click.
(function() {
    if (!$.fn.dataTable || !$.fn.dataTable.ext.buttons.pdfHtml5) {
        return;
    }
    var pdf_button = $.fn.dataTable.ext.buttons.pdfHtml5;
    var export_pdf = pdf_button.action;
    var loading = null;

    function load_pdfmake() {
        if (window.pdfMake && window.pdfMake.vfs) {
            return $.Deferred().resolve().promise();
        }
        if (!loading) {
            var dir = base_path + '/js/pdfmake/';
            loading = $.ajax({ url: dir + 'pdfmake.min.js', dataType: 'script', cache: true })
                .then(function() {
                    return $.ajax({ url: dir + 'vfs_fonts.js', dataType: 'script', cache: true });
                })
                .fail(function() {
                    loading = null; // let the next click try again
                });
        }
        return loading;
    }

    pdf_button.available = function() {
        return window.FileReader !== undefined;
    };
    pdf_button.action = function(e, dt, button, config) {
        var self = this;
        var args = arguments;
        button.addClass('processing');
        load_pdfmake()
            .done(function() {
                export_pdf.apply(self, args);
            })
            .fail(function() {
                toastr.error(LANG.something_went_wrong || 'Could not load the PDF exporter.');
            })
            .always(function() {
                button.removeClass('processing');
            });
    };
})();
