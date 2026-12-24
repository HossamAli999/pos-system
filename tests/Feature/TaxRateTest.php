<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * A tax rate is a percentage from 0 to 100: a negative one turned tax into a
 * discount on every invoice, and a blank one saved as 0 without a word.
 */
class TaxRateTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    private function create($amount, $name = null): bool
    {
        $name = $name ?? 'Tax '.uniqid();
        $this->post('/tax-rates', ['name' => $name, 'amount' => $amount], $this->ajax);

        return DB::table('tax_rates')->where('business_id', $this->business_id)->where('name', $name)->exists();
    }

    public function test_the_rate_is_a_percentage_from_zero_to_a_hundred()
    {
        $this->assertTrue($this->create('14'));
        $this->assertTrue($this->create('0'), 'zero-rated');
        $this->assertFalse($this->create('-14'), 'negative');
        $this->assertFalse($this->create('140'), 'above 100');
        $this->assertFalse($this->create(''), 'blank');
        $this->assertFalse($this->create('5', ''), 'no name');
    }

    public function test_editing_keeps_to_the_same_rule()
    {
        $this->create('10', 'EditTax');
        $id = DB::table('tax_rates')->where('business_id', $this->business_id)->where('name', 'EditTax')->value('id');
        $this->put('/tax-rates/'.$id, ['name' => 'EditTax', 'amount' => '-10'], $this->ajax)->assertJson(['success' => false]);
        $this->assertEqualsWithDelta(10, (float) DB::table('tax_rates')->find($id)->amount, 0.001);
    }
}
