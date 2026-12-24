<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Settings that point at other records only point at this business's own:
 * a location's invoice layout/scheme, price group and payment accounts,
 * its receipt printer, and a unit's base unit.
 */
class SettingsReferencesTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    private int $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
        $this->other = (int) DB::table('business')->where('id', '!=', $this->business_id)->value('id');
    }

    private function foreign(string $table): int
    {
        $id = (int) DB::table($table)->where('business_id', $this->other)->value('id');
        $this->assertGreaterThan(0, $id, "a $table row of another business");

        return $id;
    }

    public function test_all_locations_means_this_business_locations()
    {
        $foreign = $this->foreign('business_locations');
        $this->assertFalse(\App\User::can_access_this_location($foreign, $this->business_id));
        $this->assertTrue(\App\User::can_access_this_location($this->location_id, $this->business_id));
    }

    public function test_a_location_takes_only_this_business_invoice_settings()
    {
        $loc = DB::table('business_locations')->find($this->location_id);
        $form = ['name' => $loc->name, 'city' => 'X', 'state' => 'X', 'country' => 'X', 'zip_code' => '1', 'location_id' => $loc->location_id,
            'invoice_scheme_id' => $loc->invoice_scheme_id, 'invoice_layout_id' => $loc->invoice_layout_id,
            'sale_invoice_layout_id' => $loc->sale_invoice_layout_id ?: $loc->invoice_layout_id, 'sale_invoice_scheme_id' => $loc->sale_invoice_scheme_id ?: $loc->invoice_scheme_id];

        $this->put('/business-location/'.$loc->id, ['invoice_layout_id' => $this->foreign('invoice_layouts')] + $form, $this->ajax)->assertJson(['success' => false]);
        $this->put('/business-location/'.$loc->id, ['invoice_scheme_id' => $this->foreign('invoice_schemes')] + $form, $this->ajax)->assertJson(['success' => false]);
        $this->assertEquals($loc->invoice_layout_id, DB::table('business_locations')->find($loc->id)->invoice_layout_id);
        $this->assertEquals($loc->invoice_scheme_id, DB::table('business_locations')->find($loc->id)->invoice_scheme_id);

        $this->put('/business-location/'.$loc->id, $form, $this->ajax)->assertJson(['success' => true]);
    }

    public function test_receipt_settings_take_only_this_business_layout()
    {
        $before = DB::table('business_locations')->find($this->location_id)->invoice_layout_id;
        $this->post('/business-location/'.$this->location_id.'/settings', ['print_receipt_on_invoice' => 1, 'receipt_printer_type' => 'browser',
            'invoice_layout_id' => $this->foreign('invoice_layouts'), 'invoice_scheme_id' => DB::table('business_locations')->find($this->location_id)->invoice_scheme_id], $this->ajax);
        $this->assertEquals($before, DB::table('business_locations')->find($this->location_id)->invoice_layout_id);

        $layout = (array) DB::table('invoice_layouts')->find($before);
        unset($layout['id']);
        $own = DB::table('invoice_layouts')->insertGetId(['name' => 'Second layout', 'is_default' => 0] + $layout);
        $this->post('/business-location/'.$this->location_id.'/settings', ['print_receipt_on_invoice' => 1, 'receipt_printer_type' => 'browser',
            'invoice_layout_id' => $own, 'invoice_scheme_id' => DB::table('business_locations')->find($this->location_id)->invoice_scheme_id], $this->ajax);
        $this->assertEquals($own, DB::table('business_locations')->find($this->location_id)->invoice_layout_id);
    }

    public function test_a_sub_unit_counts_in_a_base_unit_of_this_business()
    {
        $foreign = $this->foreign('units');
        $own = (int) DB::table('units')->where('business_id', $this->business_id)->whereNull('base_unit_id')->value('id');
        $make = fn ($base, $mult) => $this->post('/units', ['actual_name' => $n = 'Sub '.uniqid(), 'short_name' => 's', 'allow_decimal' => 0,
            'define_base_unit' => 1, 'base_unit_id' => $base, 'base_unit_multiplier' => $mult], $this->ajax) && DB::table('units')->where('actual_name', $n)->exists();

        $this->assertFalse($make($foreign, 12), 'another business base unit');
        $this->assertFalse($make($own, -3), 'a negative multiplier');
        $this->assertTrue($make($own, 12));
    }
}
