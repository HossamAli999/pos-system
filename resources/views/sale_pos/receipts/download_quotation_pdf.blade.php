{{-- A4 quotation / proforma invoice (SellPosController@downloadQuotationPdf).
     The heading comes from the invoice layout (quotation or proforma heading),
     with a plain "Quotation" / "Proforma invoice" when the layout leaves it empty. --}}
@include('sale_pos.receipts.download_pdf', [
    'pdf_heading' => $receipt_details->invoice_heading
        ?: (($sub_status ?? '') == 'proforma' ? __('lang_v1.proforma_invoice') : __('lang_v1.quotation')),
])
