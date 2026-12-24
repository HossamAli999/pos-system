<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * A discount applies itself at the till, so what it stores must make sense:
 * a percentage up to 100, an amount above zero, an end after the start, and
 * brands, categories, a location and products of the same business.
 */
class DiscountTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    private function date(string $when): string
    {
        $business = DB::table('business')->find($this->business_id);

        return \Carbon::parse($when)->format($business->date_format.' '.($business->time_format == 12 ? 'h:i A' : 'H:i'));
    }

    private function form(array $over = []): array
    {
        return array_merge([
            'name' => 'Disc '.uniqid(), 'location_id' => $this->location_id, 'priority' => '1',
            'discount_type' => 'percentage', 'discount_amount' => '10',
            'starts_at' => $this->date('-1 day'), 'ends_at' => $this->date('+10 days'), 'is_active' => 1,
            'brand_id' => DB::table('brands')->where('business_id', $this->business_id)->value('id'),
        ], $over);
    }

    private function otherBusiness(string $table): int
    {
        return (int) DB::table($table)->where('business_id', '!=', $this->business_id)->value('id');
    }

    public function test_a_valid_discount_is_saved_with_its_numbers_read_as_the_business_writes_them()
    {
        $this->post('/discount', $this->form(['discount_type' => 'fixed', 'discount_amount' => '1,250.50', 'name' => 'Formatted']), $this->ajax)
            ->assertJson(['success' => true]);
        $d = DB::table('discounts')->where('business_id', $this->business_id)->where('name', 'Formatted')->first();
        $this->assertEqualsWithDelta(1250.5, (float) $d->discount_amount, 0.001);
    }

    public function test_discounts_that_make_no_sense_or_point_at_another_business_are_refused()
    {
        $other_variation = (int) DB::table('variations as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('p.business_id', '!=', $this->business_id)->value('v.id');

        foreach ([
            'over 100%' => ['discount_amount' => '150'],
            'negative' => ['discount_amount' => '-5'],
            'zero' => ['discount_amount' => '0'],
            'unknown type' => ['discount_type' => 'magic'],
            'ends before it starts' => ['starts_at' => $this->date('+5 days'), 'ends_at' => $this->date('+1 day')],
            'no dates' => ['starts_at' => '', 'ends_at' => ''],
            'another business location' => ['location_id' => $this->otherBusiness('business_locations')],
            'another business brand' => ['brand_id' => $this->otherBusiness('brands')],
            'another business category' => ['brand_id' => '', 'category_id' => $this->otherBusiness('categories')],
            'another business product' => ['brand_id' => '', 'variation_ids' => [$other_variation]],
        ] as $case => $over) {
            $name = 'Bad '.uniqid();
            $this->post('/discount', $this->form($over + ['name' => $name]), $this->ajax)->assertJson(['success' => false]);
            $this->assertNull(DB::table('discounts')->where('name', $name)->first(), $case.' is refused');
        }
    }

    public function test_editing_keeps_to_the_same_rules()
    {
        $this->post('/discount', $this->form(['name' => 'Editable']), $this->ajax)->assertJson(['success' => true]);
        $d = DB::table('discounts')->where('business_id', $this->business_id)->where('name', 'Editable')->first();

        $this->put('/discount/'.$d->id, $this->form(['name' => 'Editable', 'discount_amount' => '120']), $this->ajax)->assertJson(['success' => false]);
        $this->assertEqualsWithDelta(10, (float) DB::table('discounts')->find($d->id)->discount_amount, 0.001);

        $this->put('/discount/'.$d->id, $this->form(['name' => 'Editable', 'discount_amount' => '25']), $this->ajax)->assertJson(['success' => true]);
        $this->assertEqualsWithDelta(25, (float) DB::table('discounts')->find($d->id)->discount_amount, 0.001);
    }
}
