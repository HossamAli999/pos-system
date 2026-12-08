@forelse($products as $product)
	<div class="col-md-3 col-xs-4 product_list no-print">
		<div class="product_box" data-variation_id="{{$product->id}}" title="{{$product->name}} @if($product->type == 'variable')- {{$product->variation}} @endif {{ '(' . $product->sub_sku . ')'}} @if(!empty($show_prices)) @lang('lang_v1.default') - @format_currency($product->selling_price) @foreach($product->group_prices as $group_price) @if(array_key_exists($group_price->price_group_id, $allowed_group_prices)) {{$allowed_group_prices[$group_price->price_group_id]}} - @format_currency($group_price->price_inc_tax) @endif @endforeach @endif">

		@php
			if (count($product->media) > 0) {
				$product_image_url = $product->media->first()->display_url;
			} elseif (\App\Product::hasImageFile($product->product_image)) {
				$product_image_url = asset('/uploads/img/' . rawurlencode($product->product_image));
			} else {
				$product_image_url = null;
			}
			$product_initial = mb_strtoupper(mb_substr(trim($product->name), 0, 1));
		@endphp
		{{-- the lettered tile shows when there is no photo or it fails to load --}}
		<div class="image-container image-container--tile" data-tint="{{ crc32($product->name) % 6 }}">
			<span class="image-container__initial" aria-hidden="true">{{ $product_initial }}</span>
			@if($product_image_url)
				<img src="{{ $product_image_url }}" alt="" loading="lazy" onerror="this.remove()">
			@endif
		</div>

		<div class="text_div">
			<small class="text text-muted">{{$product->name}} 
			@if($product->type == 'variable')
				- {{$product->variation}}
			@endif
			</small>

			<small class="text-muted">
				({{$product->sub_sku}})
			</small>
			@if(!empty($show_prices))
				<span class="product_box__price">@format_currency($product->selling_price)</span>
			@endif
		</div>
			
		</div>
	</div>
@empty
	<input type="hidden" id="no_products_found">
	<div class="col-md-12">
		<h4 class="text-center">
			@lang('lang_v1.no_products_to_display')
		</h4>
	</div>
@endforelse