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
        $sees_cost = auth()->user()->can('view_purchase_price') || auth()->user()->can('purchase.create');

        $data = [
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
            'variations' => $product->variations->map(function ($v) use ($with_stock, $permitted_locations, $sees_cost) {
                $row = [
                    'id' => $v->id,
                    'name' => trim(($v->product_variation->name ?? '').' '.$v->name),
                    'sub_sku' => $v->sub_sku,
                    'sell_price_exc_tax' => (float) $v->default_sell_price,
                    'sell_price_inc_tax' => (float) $v->sell_price_inc_tax,
                ];
                if ($with_stock && $sees_cost) {
                    $row['purchase_price'] = (float) $v->default_purchase_price;
                }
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
        if ($with_stock) {
            // for the edit form
            $data += [
                'unit_id' => $product->unit_id, 'category_id' => $product->category_id, 'brand_id' => $product->brand_id,
                'tax_id' => $product->tax, 'tax_type' => $product->tax_type, 'not_for_selling' => (bool) $product->not_for_selling,
                'locations' => $product->product_locations()->pluck('business_locations.id'),
            ];
        }

        return $data;
    }

    /**
     * A single product from the app, through the portal's product form:
     * name, unit, category, brand, tax, prices and the locations it is sold at.
     */
    public function store(Request $request)
    {
        $this->requireAny(['product.create']);
        $data = $this->validateProduct($request);
        $before = (int) \App\Product::max('id');
        $form = $this->productForm($data, null);
        $result = $this->portal($request, '/products', $form, fn ($sub) => app(\App\Http\Controllers\ProductController::class)->store($sub));
        $id = \App\Product::where('business_id', $this->businessId())->where('id', '>', $before)->where('created_by', auth()->id())->max('id');
        if (! $result['success'] || empty($id)) {
            return $this->refused($result);
        }

        return $this->show($id)->setStatusCode(201);
    }

    /** Changes a single product; whatever the app does not send keeps its value. */
    public function update(Request $request, $id)
    {
        $this->requireAny(['product.update']);
        $product = \App\Product::where('business_id', $this->businessId())->with(['variations', 'product_locations'])->findOrFail($id);
        if ($product->type != 'single') {
            return response()->json(['message' => __('lang_v1.edit_variable_on_portal')], 422);
        }
        $data = $this->validateProduct($request, $product);
        $form = $this->productForm($data, $product);
        $result = $this->portal($request, '/products/'.$id, $form + ['_method' => 'PUT'],
            fn ($sub) => app(\App\Http\Controllers\ProductController::class)->update($sub, $id));
        if (! $result['success']) {
            return $this->refused($result);
        }

        return $this->show($id);
    }

    private function validateProduct(Request $request, $product = null): array
    {
        $req = $product ? 'sometimes' : 'required';
        $data = $request->validate([
            'name' => $req.'|string|max:191',
            'unit_id' => $req.'|integer',
            'category_id' => 'nullable|integer',
            'brand_id' => 'nullable|integer',
            'tax_id' => 'nullable|integer',
            'tax_type' => 'nullable|in:inclusive,exclusive',
            'sku' => 'nullable|string|max:191',
            'alert_quantity' => 'nullable|numeric|min:0',
            'enable_stock' => 'nullable|boolean',
            'not_for_selling' => 'nullable|boolean',
            'purchase_price' => $req.'|numeric|min:0',
            'selling_price' => $req.'|numeric|min:0',
            'locations' => 'nullable|array',
            'locations.*' => 'integer',
        ]);
        app(\App\Utils\Util::class)->assertBelongsToBusiness($this->businessId(), [
            'units' => $data['unit_id'] ?? null,
            'categories' => $data['category_id'] ?? null,
            'brands' => $data['brand_id'] ?? null,
            'tax_rates' => $data['tax_id'] ?? null,
            'business_locations' => $data['locations'] ?? [],
        ]);

        return $data;
    }

    /** The portal form, prices worked out with the product's tax as the form's script does. */
    private function productForm(array $d, $product): array
    {
        $v = $product?->variations->first();
        $pick = fn ($key, $current) => array_key_exists($key, $d) ? $d[$key] : $current;
        $tax_id = $pick('tax_id', $product->tax ?? null);
        $rate = $tax_id ? (float) \App\TaxRate::where('business_id', $this->businessId())->where('id', $tax_id)->value('amount') : 0;
        $tax_type = $pick('tax_type', $product->tax_type ?? 'exclusive');
        $dpp = (float) $pick('purchase_price', $v->default_purchase_price ?? 0);
        $selling = (float) $pick('selling_price', $tax_type == 'inclusive' ? ($v->sell_price_inc_tax ?? 0) : ($v->default_sell_price ?? 0));
        // the app sends the price as shown on the price tag for inclusive products
        $dsp = $tax_type == 'inclusive' && $rate ? $selling / (1 + $rate / 100) : $selling;
        $dsp_inc = $tax_type == 'inclusive' ? $selling : $selling * (1 + $rate / 100);
        $profit = $dpp > 0 ? ($dsp - $dpp) / $dpp * 100 : 0;
        $locations = $d['locations'] ?? ($product ? $product->product_locations->pluck('id')->all()
            : array_keys(\App\BusinessLocation::forDropdown($this->businessId())->toArray()));

        $alert = $pick('alert_quantity', $product->alert_quantity ?? null);
        $form = [
            'name' => $pick('name', $product->name ?? ''), 'type' => 'single',
            'unit_id' => $pick('unit_id', $product->unit_id ?? null),
            'category_id' => $pick('category_id', $product->category_id ?? null),
            'sub_category_id' => $product->sub_category_id ?? null,
            'brand_id' => $pick('brand_id', $product->brand_id ?? null),
            'tax' => $tax_id ?: '', 'tax_type' => $tax_type,
            'barcode_type' => $product->barcode_type ?? 'C128',
            'sku' => $pick('sku', $product->sku ?? '') ?? '',
            'alert_quantity' => $alert === null ? null : (float) $alert,
            'enable_stock' => (int) $pick('enable_stock', $product->enable_stock ?? 1),
            'not_for_selling' => (int) $pick('not_for_selling', $product->not_for_selling ?? 0),
            'product_locations' => $locations,
            'single_dpp' => $dpp, 'single_dpp_inc_tax' => $dpp * (1 + $rate / 100),
            'profit_percent' => round($profit, 4), 'single_dsp' => $dsp, 'single_dsp_inc_tax' => $dsp_inc,
            'submit_type' => 'submit',
        ];
        if ($product) {
            // the rest stays as it is: the portal's update replaces every field it is sent
            $form += [
                'single_variation_id' => $v->id,
                'weight' => $product->weight, 'product_description' => $product->product_description,
                'sub_unit_ids' => $product->sub_unit_ids, 'preparation_time_in_minutes' => $product->preparation_time_in_minutes,
                'warranty_id' => $product->warranty_id, 'secondary_unit_id' => $product->secondary_unit_id,
                'expiry_period_type' => $product->expiry_period_type, 'expiry_period' => $product->expiry_period,
                'enable_sr_no' => $product->enable_sr_no,
            ];
            for ($i = 1; $i <= 20; $i++) {
                $form['product_custom_field'.$i] = $product->{'product_custom_field'.$i};
            }
        }

        return $form;
    }
}
