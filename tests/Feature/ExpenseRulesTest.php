<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * An expense names a category, a tax, a contact and an employee ("expense
 * for") that must be the business's own, and costs more than nothing.
 */
class ExpenseRulesTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    private function form(array $over = []): array
    {
        return array_merge([
            'location_id' => $this->location_id, 'ref_no' => '', 'transaction_date' => $this->formDate(),
            'final_total' => '12', 'additional_notes' => 'rules '.uniqid(),
            'expense_category_id' => DB::table('expense_categories')->where('business_id', $this->business_id)->value('id'),
            'payment' => [['amount' => '12', 'method' => 'cash', 'paid_on' => $this->formDate()]],
        ], $over);
    }

    private function saved(array $form): bool
    {
        return DB::table('transactions')->where('type', 'expense')->where('additional_notes', $form['additional_notes'])->exists();
    }

    public function test_a_valid_expense_is_saved()
    {
        $form = $this->form(['final_total' => '1,250.50', 'payment' => [['amount' => '1,250.50', 'method' => 'cash', 'paid_on' => $this->formDate()]]]);
        $this->post('/expenses', $form, $this->ajax)->assertJson(['success' => 1]);
        $e = DB::table('transactions')->where('type', 'expense')->where('additional_notes', $form['additional_notes'])->first();
        $this->assertEqualsWithDelta(1250.5, (float) $e->final_total, 0.001);
        $this->assertSame('paid', $e->payment_status);
    }

    public function test_an_expense_refuses_another_business_records_and_amounts_of_nothing()
    {
        $other_business = (int) DB::table('business')->where('id', '!=', $this->business_id)->value('id');
        $other_category = DB::table('expense_categories')->insertGetId(['name' => 'Other biz cat', 'business_id' => $other_business, 'created_at' => now(), 'updated_at' => now()]);
        $other_tax = DB::table('tax_rates')->insertGetId(['name' => 'Other biz tax', 'amount' => 50, 'business_id' => $other_business, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]);

        foreach ([
            'zero' => ['final_total' => '0', 'payment' => []],
            'negative' => ['final_total' => '-20', 'payment' => []],
            'paid more than it costs' => ['payment' => [['amount' => '500', 'method' => 'cash', 'paid_on' => $this->formDate()]]],
            'another business category' => ['expense_category_id' => $other_category],
            'another business tax' => ['tax_id' => $other_tax],
            'another business contact' => ['contact_id' => DB::table('contacts')->where('business_id', '!=', $this->business_id)->value('id')],
            'another business employee' => ['expense_for' => DB::table('users')->where('business_id', '!=', $this->business_id)->value('id')],
            'another business location' => ['location_id' => DB::table('business_locations')->where('business_id', '!=', $this->business_id)->value('id')],
        ] as $case => $over) {
            $form = $this->form($over);
            $this->post('/expenses', $form, $this->ajax);
            $this->assertFalse($this->saved($form), $case.' is refused');
        }
    }

    public function test_editing_an_expense_keeps_to_the_same_rules()
    {
        $form = $this->form();
        $this->post('/expenses', $form, $this->ajax)->assertJson(['success' => 1]);
        $e = DB::table('transactions')->where('type', 'expense')->where('additional_notes', $form['additional_notes'])->first();

        $this->put('/expenses/'.$e->id, ['final_total' => '-5'] + $form, $this->ajax);
        $this->assertEqualsWithDelta(12, (float) DB::table('transactions')->find($e->id)->final_total, 0.001);

        $this->put('/expenses/'.$e->id, ['expense_for' => DB::table('users')->where('business_id', '!=', $this->business_id)->value('id')] + $form, $this->ajax);
        $this->assertNull(DB::table('transactions')->find($e->id)->expense_for);
    }
}
