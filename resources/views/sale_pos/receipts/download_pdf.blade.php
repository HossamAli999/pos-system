{{--
    A4 invoice rendered by mPDF: SellPosController@downloadPdf and the
    "attach PDF" option when emailing an invoice
    (TransactionUtil::getEmailAttachmentForGivenTransaction).
    Also the base of download_quotation_pdf and download_packing_list_pdf:
      $pdf_heading  replaces the heading from the invoice layout
      $packing_list hides prices, totals and payments
    Quotations and drafts show the preferred payment method/account
    chosen on the sale form.
    mPDF supports only a subset of CSS: plain tables, inline-ish styles,
    no flexbox or grid, no custom properties.
--}}
@php
    $is_rtl = in_array(app()->getLocale(), config('constants.langs_rtl', ['ar']));
    $start = $is_rtl ? 'right' : 'left';
    $end = $is_rtl ? 'left' : 'right';
    $ink = '#121a2c';
    $muted = '#6f7b92';
    $rule = '#dde2eb';
    $accent = '#c84b16';
    $packing_list = !empty($packing_list);
    $hide_price = $packing_list || !empty($receipt_details->hide_price);
@endphp
<html dir="{{ $is_rtl ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8">
<style>
    body { font-family: sans-serif; font-size: 10pt; color: {{ $ink }}; }
    table { border-collapse: collapse; width: 100%; }
    td, th { vertical-align: top; }
    .muted { color: {{ $muted }}; }
    .items th {
        background: #f4f6fa;
        color: {{ $muted }};
        font-weight: bold;
        font-size: 9pt;
        padding: 7px 8px;
        border-bottom: 1px solid {{ $rule }};
        text-align: {{ $start }};
    }
    .items td { padding: 8px; border-bottom: 1px solid {{ $rule }}; }
    .num { text-align: {{ $end }} !important; white-space: nowrap; }
    .totals td { padding: 4px 8px; }
    .totals .grand td { font-size: 12pt; font-weight: bold; border-top: 1.5px solid {{ $ink }}; padding-top: 8px; }
</style>
</head>
<body>

{{-- header: business on the start side, invoice heading on the end side --}}
<table>
    <tr>
        <td style="width: 60%; text-align: {{ $start }};">
            @if(!empty($receipt_details->letter_head))
                <img src="{{ $receipt_details->letter_head }}" style="width: 100%;">
            @else
                @if(!empty($receipt_details->logo))
                    <img src="{{ $receipt_details->logo }}" style="max-height: 60px; margin-bottom: 6px;"><br>
                @endif
                @if(!empty($receipt_details->display_name))
                    <div style="font-size: 15pt; font-weight: bold;">{{ $receipt_details->display_name }}</div>
                @endif
                <div class="muted" style="font-size: 9pt; line-height: 1.5;">
                    @if(!empty($receipt_details->address)){!! $receipt_details->address !!}<br>@endif
                    @if(!empty($receipt_details->contact)){!! $receipt_details->contact !!}<br>@endif
                    @if(!empty($receipt_details->website)){{ $receipt_details->website }}<br>@endif
                    @if(!empty($receipt_details->tax_info1)){{ $receipt_details->tax_label1 }} {{ $receipt_details->tax_info1 }}<br>@endif
                    @if(!empty($receipt_details->tax_info2)){{ $receipt_details->tax_label2 }} {{ $receipt_details->tax_info2 }}@endif
                </div>
            @endif
        </td>
        <td style="width: 40%; text-align: {{ $end }};">
            <div style="font-size: 18pt; font-weight: bold; color: {{ $accent }};">
                {{ ($pdf_heading ?? null) ?: ($receipt_details->invoice_heading ?: __('lang_v1.invoice')) }}
            </div>
            <table style="margin-top: 8px;">
                <tr>
                    <td class="muted" style="text-align: {{ $end }};">{!! $receipt_details->invoice_no_prefix !!}</td>
                    <td style="text-align: {{ $end }}; font-weight: bold; width: 45%;">{{ $receipt_details->invoice_no }}</td>
                </tr>
                <tr>
                    <td class="muted" style="text-align: {{ $end }};">{{ $receipt_details->date_label }}</td>
                    <td style="text-align: {{ $end }};">{{ $receipt_details->invoice_date }}</td>
                </tr>
                @if(!empty($receipt_details->due_date))
                    <tr>
                        <td class="muted" style="text-align: {{ $end }};">{{ $receipt_details->due_date_label }}</td>
                        <td style="text-align: {{ $end }};">{{ $receipt_details->due_date }}</td>
                    </tr>
                @endif
            </table>
        </td>
    </tr>
</table>

@if(!empty($receipt_details->header_text))
    <div style="margin-top: 10px;">{!! $receipt_details->header_text !!}</div>
@endif

{{-- bill to --}}
@if(!empty($receipt_details->customer_info) || !empty($receipt_details->customer_label))
    <table style="margin-top: 16px;">
        <tr>
            <td style="padding: 10px 12px; background: #f4f6fa; text-align: {{ $start }};">
                <div class="muted" style="font-size: 9pt; margin-bottom: 3px;">{{ $receipt_details->customer_label ?? '' }}</div>
                <div style="line-height: 1.5;">{!! $receipt_details->customer_info ?? '' !!}</div>
                @if(!empty($receipt_details->customer_tax_number))
                    <div class="muted" style="font-size: 9pt;">{{ $receipt_details->customer_tax_label }} {{ $receipt_details->customer_tax_number }}</div>
                @endif
            </td>
        </tr>
    </table>
@endif

{{-- items --}}
<table class="items" style="margin-top: 16px;">
    <thead>
        <tr>
            <th style="width: 4%;">#</th>
            <th>{{ $receipt_details->table_product_label }}</th>
            <th class="num" dir="ltr" style="width: 14%;">{{ $receipt_details->table_qty_label }}</th>
            @if(!$hide_price)
                <th class="num" dir="ltr" style="width: 17%;">{{ $receipt_details->table_unit_price_label }}</th>
                <th class="num" dir="ltr" style="width: 17%;">{{ $receipt_details->table_subtotal_label }}</th>
            @endif
        </tr>
    </thead>
    <tbody>
        @foreach($receipt_details->lines as $line)
            <tr>
                <td class="muted">{{ $loop->iteration }}</td>
                <td style="text-align: {{ $start }};">
                    <strong>{{ $line['name'] }}</strong>
                    @if(!empty($line['product_variation']) || !empty($line['variation']))
                        {{ $line['product_variation'] ?? '' }} {{ $line['variation'] ?? '' }}
                    @endif
                    @if(!empty($line['sub_sku']))<span class="muted">, {{ $line['sub_sku'] }}</span>@endif
                    @if(!empty($line['sell_line_note']))<br><span class="muted" style="font-size: 9pt;">{!! $line['sell_line_note'] !!}</span>@endif
                    @if(!empty($line['lot_number']))<br><span class="muted" style="font-size: 9pt;">{{ $line['lot_number_label'] }}: {{ $line['lot_number'] }}</span>@endif
                </td>
                <td class="num" dir="ltr">{{ $line['quantity'] }} {{ $line['units'] ?? '' }}</td>
                @if(!$hide_price)
                    <td class="num" dir="ltr">{{ $line['unit_price_inc_tax'] }}</td>
                    <td class="num" dir="ltr"><strong>{{ $line['line_total'] }}</strong></td>
                @endif
            </tr>
        @endforeach
    </tbody>
</table>

{{-- payments on the start side, totals on the end side --}}
<table style="margin-top: 14px;">
    <tr>
        <td style="width: 50%; text-align: {{ $start }};">
            @if(!$packing_list && !empty($receipt_details->payments))
                <table class="totals">
                    @foreach($receipt_details->payments as $payment)
                        <tr>
                            <td class="muted" style="text-align: {{ $start }};">{{ $payment['method'] }} <span style="font-size: 8.5pt;">{{ $payment['date'] ?? '' }}</span></td>
                            <td class="num" dir="ltr">{{ $payment['amount'] }}</td>
                        </tr>
                    @endforeach
                </table>
            @endif
            @if(!empty($receipt_details->total_in_words))
                <div class="muted" style="margin-top: 8px; font-size: 9pt;">{{ $receipt_details->total_in_words }}</div>
            @endif
        </td>
        <td style="width: 50%;">
            @if(!$hide_price)
                <table class="totals">
                    <tr>
                        <td class="muted" style="text-align: {{ $start }};">{!! $receipt_details->subtotal_label !!}</td>
                        <td class="num" dir="ltr">{{ $receipt_details->subtotal }}</td>
                    </tr>
                    @if(!empty($receipt_details->discount))
                        <tr>
                            <td class="muted" style="text-align: {{ $start }};">{!! $receipt_details->discount_label !!}</td>
                            <td class="num" dir="ltr">(-) {{ $receipt_details->discount }}</td>
                        </tr>
                    @endif
                    @if(!empty($receipt_details->tax))
                        <tr>
                            <td class="muted" style="text-align: {{ $start }};">{!! $receipt_details->tax_label !!}</td>
                            <td class="num" dir="ltr">(+) {{ $receipt_details->tax }}</td>
                        </tr>
                    @endif
                    @if(!empty($receipt_details->shipping_charges))
                        <tr>
                            <td class="muted" style="text-align: {{ $start }};">{!! $receipt_details->shipping_charges_label !!}</td>
                            <td class="num" dir="ltr">(+) {{ $receipt_details->shipping_charges }}</td>
                        </tr>
                    @endif
                    @if(!empty($receipt_details->packing_charge))
                        <tr>
                            <td class="muted" style="text-align: {{ $start }};">{!! $receipt_details->packing_charge_label !!}</td>
                            <td class="num" dir="ltr">(+) {{ $receipt_details->packing_charge }}</td>
                        </tr>
                    @endif
                    @if(!empty($receipt_details->round_off_amount))
                        <tr>
                            <td class="muted" style="text-align: {{ $start }};">{!! $receipt_details->round_off_label !!}</td>
                            <td class="num" dir="ltr">{{ $receipt_details->round_off }}</td>
                        </tr>
                    @endif
                    <tr class="grand">
                        <td style="text-align: {{ $start }};">{!! $receipt_details->total_label !!}</td>
                        <td class="num" dir="ltr">{{ $receipt_details->total }}</td>
                    </tr>
                    @if(!empty($receipt_details->total_paid))
                        <tr>
                            <td class="muted" style="text-align: {{ $start }};">{!! $receipt_details->total_paid_label !!}</td>
                            <td class="num" dir="ltr">{{ $receipt_details->total_paid }}</td>
                        </tr>
                    @endif
                    @if(!empty($receipt_details->total_due))
                        <tr>
                            <td style="text-align: {{ $start }}; color: #d63c3c;">{!! $receipt_details->total_due_label !!}</td>
                            <td class="num" dir="ltr" style="color: #d63c3c; font-weight: bold;">{{ $receipt_details->total_due }}</td>
                        </tr>
                    @endif
                </table>
            @endif
        </td>
    </tr>
</table>

@if(!$packing_list && (!empty($receipt_details->preferred_payment_method) || !empty($receipt_details->preferred_account_details)))
    <table style="margin-top: 16px;">
        <tr>
            <td style="padding: 10px 12px; border: 1px solid {{ $rule }}; text-align: {{ $start }};">
                @if(!empty($receipt_details->preferred_payment_method))
                    <div><span class="muted">@lang('lang_v1.prefer_payment_method'):</span> <strong>{{ $receipt_details->preferred_payment_method }}</strong></div>
                @endif
                @if(!empty($receipt_details->preferred_account_details))
                    <div class="muted" style="font-size: 9pt; margin-top: 4px;">@lang('lang_v1.prefer_payment_account'):</div>
                    <table style="width: auto;">
                        @foreach($receipt_details->preferred_account_details as $detail)
                            @if(!empty($detail['label']) || !empty($detail['value']))
                                <tr>
                                    <td class="muted" style="padding: 1px 0; text-align: {{ $start }};">{{ $detail['label'] ?? '' }}</td>
                                    <td style="padding: 1px 10px; text-align: {{ $start }};">{{ $detail['value'] ?? '' }}</td>
                                </tr>
                            @endif
                        @endforeach
                    </table>
                @endif
            </td>
        </tr>
    </table>
@endif

@if(!empty($receipt_details->additional_notes))
    <div style="margin-top: 16px;">
        <div class="muted" style="font-size: 9pt;">@lang('lang_v1.additional_notes')</div>
        {!! nl2br(e($receipt_details->additional_notes)) !!}
    </div>
@endif

@if(!empty($receipt_details->footer_text))
    <div style="margin-top: 22px; padding-top: 10px; border-top: 1px solid {{ $rule }}; font-size: 9pt;" class="muted">
        {!! $receipt_details->footer_text !!}
    </div>
@endif

@include('sale_pos.receipts.partial.powered_by')
</body>
</html>
