{{-- A4 packing list for a shipment (SellPosController@downloadPackingListPdf):
     the invoice without prices, totals or payments. --}}
@include('sale_pos.receipts.download_pdf', ['packing_list' => true, 'pdf_heading' => __('lang_v1.packing_slip')])
