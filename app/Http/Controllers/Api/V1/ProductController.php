<?php

namespace App\Http\Controllers\Api\V1;

use App\Product;
use Illuminate\Http\Request;

class ProductController extends ApiController
{
    public function index(Request $request)
    {
        $this->requireAny(['product.view']);

        $query = Product::where('business_id', $this->businessId())
            ->with(['variations.product_variation', 'unit', 'category', 'brand'])
            ->orderBy('id', 'desc');

        if (! empty($request->input('search'))) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%");
            });
        }

        if ($request->has('active')) {
            $query->where('is_inactive', $request->boolean('active') ? 0 : 1);
        }

        return $this->paginated($query->paginate($this->perPage()), function ($product) {
            return $this->formatProduct($product, false);
        });
    }

    public function show($id)
    {
        $this->requireAny(['product.view']);

        $product = Product::where('business_id', $this->businessId())
            ->with(['variations.product_variation', 'variations.variation_location_details.location:id,name', 'unit', 'category', 'brand'])
            ->findOrFail($id);

        return response()->json(['data' => $this->formatProduct($product, true)]);
    }

    protected function formatProduct($product, $with_stock)
    {
        $permitted_locations = auth()->user()->permitted_locations();

        return [
            'id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'type' => $product->type,
            'unit' => $product->unit->short_name ?? null,
            'category' => $product->category->name ?? null,
            'brand' => $product->brand->name ?? null,
            'enable_stock' => (bool) $product->enable_stock,
            'is_active' => ! $product->is_inactive,
            'image_url' => ! empty($product->image) ? asset('uploads/img/'.rawurlencode($product->image)) : null,
            'alert_quantity' => $product->alert_quantity !== null ? (float) $product->alert_quantity : null,
            'variations' => $product->variations->map(function ($v) use ($with_stock, $permitted_locations) {
                $row = [
                    'id' => $v->id,
                    'name' => trim(($v->product_variation->name ?? '').' '.$v->name),
                    'sub_sku' => $v->sub_sku,
                    'sell_price_exc_tax' => (float) $v->default_sell_price,
                    'sell_price_inc_tax' => (float) $v->sell_price_inc_tax,
                ];
                if ($with_stock) {
                    $row['stock'] = $v->variation_location_details
                        ->filter(function ($d) use ($permitted_locations) {
                            return $permitted_locations == 'all' || in_array($d->location_id, $permitted_locations);
                        })
                        ->map(function ($d) {
                            return ['location_id' => $d->location_id, 'location_name' => $d->location->name ?? null, 'qty_available' => (float) $d->qty_available];
                        })->values();
                }

                return $row;
            })->values(),
        ];
    }
}
