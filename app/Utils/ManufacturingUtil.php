<?php

namespace App\Utils;

use App\BillOfMaterial;
use App\BomItem;
use App\Business;
use App\BusinessLocation;
use App\PurchaseLine;
use App\Transaction;
use App\TransactionSellLine;
use App\Variation;
use App\Events\WorkOrderCompleted;
use App\WorkOrder;
use App\WorkOrderMaterialConsumption;
use DB;

class ManufacturingUtil extends Util
{
    protected $productUtil;

    protected $transactionUtil;

    public function __construct(ProductUtil $productUtil, TransactionUtil $transactionUtil)
    {
        $this->productUtil = $productUtil;
        $this->transactionUtil = $transactionUtil;
    }

    /**
     * A BOM before it is saved: the finished product and every raw material
     * are this business's (a variation of that product), the output and each
     * quantity are above zero, wastage is 0-100 % and the product is not its
     * own raw material.
     */
    protected function checkBom($business_id, $product_id, $variation_id, $output_quantity, array $items): void
    {
        $owned = fn ($p, $v) => Variation::join('products as p', 'p.id', '=', 'variations.product_id')
            ->where('p.business_id', $business_id)->where('variations.id', $v)->where('variations.product_id', $p)->exists();

        if (! $owned($product_id, $variation_id)) {
            throw new \InvalidArgumentException(__('manufacturing.error_bom_product'));
        }
        if ($this->num_uf($output_quantity) <= 0) {
            throw new \InvalidArgumentException(__('manufacturing.error_bom_quantity'));
        }
        $lines = array_filter($items, fn ($i) => ! empty($i['raw_material_product_id']) && ! empty($i['raw_material_variation_id']));
        if (empty($lines)) {
            throw new \InvalidArgumentException(__('manufacturing.error_bom_no_items'));
        }
        foreach ($lines as $item) {
            if (! $owned($item['raw_material_product_id'], $item['raw_material_variation_id'])) {
                throw new \InvalidArgumentException(__('manufacturing.error_bom_product'));
            }
            if ($item['raw_material_variation_id'] == $variation_id) {
                throw new \InvalidArgumentException(__('manufacturing.error_bom_self'));
            }
            $wastage = (float) ($item['wastage_percent'] ?? 0);
            if ((float) ($item['quantity_required'] ?? 0) <= 0 || $wastage < 0 || $wastage > 100) {
                throw new \InvalidArgumentException(__('manufacturing.error_bom_quantity'));
            }
        }
    }

    /**
     * Creates a bill of materials with its raw-material lines.
     */
    public function createBom(array $input, $business_id, $user_id)
    {
        $this->checkBom($business_id, $input['product_id'] ?? null, $input['variation_id'] ?? null, $input['output_quantity'] ?? 1, $input['items'] ?? []);

        DB::beginTransaction();
        try {
            $bom = BillOfMaterial::create([
                'business_id' => $business_id,
                'product_id' => $input['product_id'],
                'variation_id' => $input['variation_id'],
                'output_quantity' => $input['output_quantity'] ?? 1,
                'unit_id' => $input['unit_id'] ?? null,
                'version' => 1,
                'is_active' => 1,
                'created_by' => $user_id,
            ]);

            $this->saveBomItems($bom, $input['items'] ?? []);

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }

        return $bom->fresh('items');
    }

    /**
     * Updates a BOM's header and replaces its raw-material lines wholesale.
     * Safe to do (unlike CRM pipeline stages) because work_orders reference
     * bill_of_material_id directly, never an individual bom_item row.
     */
    public function updateBom($bom_id, array $input, $business_id)
    {
        DB::beginTransaction();
        try {
            $bom = BillOfMaterial::where('business_id', $business_id)->findOrFail($bom_id);
            $this->checkBom($business_id, $bom->product_id, $bom->variation_id, $input['output_quantity'] ?? $bom->output_quantity, $input['items'] ?? []);

            $bom->output_quantity = $input['output_quantity'] ?? $bom->output_quantity;
            $bom->unit_id = $input['unit_id'] ?? $bom->unit_id;
            $bom->is_active = ! empty($input['is_active']) ? 1 : 0;
            $bom->version += 1;
            $bom->save();

            $bom->items()->delete();
            $this->saveBomItems($bom, $input['items'] ?? []);

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }

        return $bom->fresh('items');
    }

    protected function saveBomItems(BillOfMaterial $bom, array $items)
    {
        foreach ($items as $item) {
            if (empty($item['raw_material_product_id']) || empty($item['raw_material_variation_id'])) {
                continue;
            }

            BomItem::create([
                'bill_of_material_id' => $bom->id,
                'raw_material_product_id' => $item['raw_material_product_id'],
                'raw_material_variation_id' => $item['raw_material_variation_id'],
                'quantity_required' => $item['quantity_required'] ?? 0,
                'wastage_percent' => $item['wastage_percent'] ?? 0,
            ]);
        }
    }

    public function createWorkOrder(array $input, $business_id, $user_id)
    {
        if (! BusinessLocation::where('business_id', $business_id)->where('id', $input['location_id'] ?? null)->exists()
            || ! BillOfMaterial::where('business_id', $business_id)->where('is_active', 1)->where('id', $input['bill_of_material_id'] ?? null)->exists()) {
            throw new \InvalidArgumentException(__('manufacturing.error_work_order'));
        }
        if ((float) ($input['planned_quantity'] ?? 0) <= 0) {
            throw new \InvalidArgumentException(__('manufacturing.error_bom_quantity'));
        }

        $ref_count = $this->setAndGetReferenceCount('work_order', $business_id);
        $ref_no = $this->generateReferenceNumber('work_order', $ref_count, $business_id, 'WO');

        return WorkOrder::create([
            'business_id' => $business_id,
            'location_id' => $input['location_id'],
            'bill_of_material_id' => $input['bill_of_material_id'],
            'ref_no' => $ref_no,
            'planned_quantity' => $input['planned_quantity'],
            'planned_date' => $input['planned_date'] ?? null,
            'notes' => $input['notes'] ?? null,
            'status' => 'planned',
            'created_by' => $user_id,
        ]);
    }

    public function startWorkOrder($work_order_id, $business_id)
    {
        $work_order = WorkOrder::where('business_id', $business_id)->findOrFail($work_order_id);

        if ($work_order->status != 'planned') {
            throw new \InvalidArgumentException(__('manufacturing.work_order_not_planned'));
        }

        $work_order->status = 'in_progress';
        $work_order->started_at = \Carbon::now();
        $work_order->save();

        return $work_order;
    }

    /**
     * Finishes a work order. The raw materials leave stock as a
     * production_sell (each line drawn from its purchase lines, which is also
     * the stock check) and the finished goods come in as a production_purchase
     * at what those materials cost, so stock value, cost of sales and the
     * stock reports all follow the work. All in one database transaction.
     */
    public function completeProduction($work_order_id, $produced_qty, $user_id, $business_id)
    {
        if ($produced_qty <= 0) {
            throw new \InvalidArgumentException(__('manufacturing.produced_quantity_required'));
        }

        DB::beginTransaction();
        try {
            $work_order = WorkOrder::where('business_id', $business_id)->lockForUpdate()->findOrFail($work_order_id);
            $work_order->load('bill_of_material.items');

            if (! in_array($work_order->status, ['planned', 'in_progress'])) {
                throw new \InvalidArgumentException(__('manufacturing.work_order_not_active'));
            }

            $bom = $work_order->bill_of_material;
            $batches = $produced_qty / max($bom->output_quantity, 0.0001);
            $business = Business::find($business_id);
            $business_data = [
                'id' => $business_id,
                'accounting_method' => $business->accounting_method,
                'location_id' => $work_order->location_id,
                'pos_settings' => $business->pos_settings,
            ];
            $now = \Carbon::now();

            $production_sell = Transaction::create([
                'business_id' => $business_id, 'location_id' => $work_order->location_id,
                'type' => 'production_sell', 'status' => 'final', 'payment_status' => 'paid',
                'ref_no' => $work_order->ref_no, 'transaction_date' => $now, 'created_by' => $user_id,
                'final_total' => 0, 'total_before_tax' => 0,
            ]);

            $cost = 0;
            foreach ($bom->items as $item) {
                $required_qty = $item->requiredQuantityFor($batches);
                if ($required_qty <= 0) {
                    continue;
                }

                $line = TransactionSellLine::create([
                    'transaction_id' => $production_sell->id,
                    'product_id' => $item->raw_material_product_id,
                    'variation_id' => $item->raw_material_variation_id,
                    'quantity' => $required_qty,
                    'unit_price' => 0, 'unit_price_inc_tax' => 0, 'unit_price_before_discount' => 0, 'item_tax' => 0,
                ]);

                $this->productUtil->decreaseProductQuantity(
                    $item->raw_material_product_id,
                    $item->raw_material_variation_id,
                    $work_order->location_id,
                    $required_qty
                );

                // draws the line from its purchase lines; refuses when short
                $this->transactionUtil->mapPurchaseSell($business_data, collect([$line]), 'production_purchase');

                // what the drawn units cost; a product without stock tracking
                // (or an oversold unit) is taken at its default purchase price
                $mapped = DB::table('transaction_sell_lines_purchase_lines as tspl')
                    ->join('purchase_lines as pl', 'pl.id', '=', 'tspl.purchase_line_id')
                    ->where('tspl.sell_line_id', $line->id)
                    ->selectRaw('COALESCE(SUM(tspl.quantity), 0) as qty, COALESCE(SUM(tspl.quantity * pl.purchase_price_inc_tax), 0) as value')
                    ->first();
                $unmapped = max(0, $required_qty - (float) $mapped->qty);
                $default_price = (float) Variation::where('id', $item->raw_material_variation_id)->value('default_purchase_price');
                $line_cost = (float) $mapped->value + $unmapped * $default_price;
                $cost += $line_cost;

                $unit_cost = $line_cost / $required_qty;
                $line->update(['unit_price' => $unit_cost, 'unit_price_inc_tax' => $unit_cost, 'unit_price_before_discount' => $unit_cost]);

                WorkOrderMaterialConsumption::create([
                    'work_order_id' => $work_order->id,
                    'raw_material_product_id' => $item->raw_material_product_id,
                    'raw_material_variation_id' => $item->raw_material_variation_id,
                    'quantity_consumed' => $required_qty,
                ]);
            }
            $production_sell->update(['final_total' => $cost, 'total_before_tax' => $cost]);

            $production_purchase = Transaction::create([
                'business_id' => $business_id, 'location_id' => $work_order->location_id,
                'type' => 'production_purchase', 'status' => 'received', 'payment_status' => 'paid',
                'ref_no' => $work_order->ref_no, 'transaction_date' => $now, 'created_by' => $user_id,
                'final_total' => $cost, 'total_before_tax' => $cost,
            ]);
            $unit_cost = $cost / $produced_qty;
            PurchaseLine::create([
                'transaction_id' => $production_purchase->id,
                'product_id' => $bom->product_id,
                'variation_id' => $bom->variation_id,
                'quantity' => $produced_qty,
                'pp_without_discount' => $unit_cost,
                'purchase_price' => $unit_cost,
                'purchase_price_inc_tax' => $unit_cost,
                'item_tax' => 0,
            ]);

            $this->productUtil->updateProductQuantity(
                $work_order->location_id,
                $bom->product_id,
                $bom->variation_id,
                $produced_qty,
                0,
                null,
                false
            );
            // finished goods sold short before this run now take these units
            $this->productUtil->adjustStockOverSelling($production_purchase);

            $work_order->produced_quantity += $produced_qty;
            $work_order->production_sell_id = $production_sell->id;
            $work_order->production_purchase_id = $production_purchase->id;
            $work_order->production_cost = $cost;
            $work_order->status = 'completed';
            $work_order->completed_at = $now;
            if (empty($work_order->started_at)) {
                $work_order->started_at = $now;
            }
            $work_order->save();

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        event(new WorkOrderCompleted($work_order->fresh(['material_consumptions', 'bill_of_material'])));

        return $work_order;
    }

    public function cancelWorkOrder($work_order_id, $business_id)
    {
        $work_order = WorkOrder::where('business_id', $business_id)->findOrFail($work_order_id);

        if ($work_order->status == 'completed') {
            throw new \InvalidArgumentException(__('manufacturing.cannot_cancel_completed_work_order'));
        }

        $work_order->status = 'cancelled';
        $work_order->save();

        return $work_order;
    }
}
