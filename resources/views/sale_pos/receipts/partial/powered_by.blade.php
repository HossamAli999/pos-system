{{-- Small credit line at the very end of every invoice / receipt.
     Text comes from INVOICE_POWERED_BY in .env; set it empty to hide it. --}}
@if(!empty(config('constants.invoice_powered_by')))
	<div class="invoice-powered-by" style="clear: both; margin-top: 10px; text-align: center; font-size: 10px; color: #8a8a8a; letter-spacing: .02em;" dir="ltr">
		{{ config('constants.invoice_powered_by') }}
	</div>
@endif
