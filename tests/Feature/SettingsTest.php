<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Business settings that every page reads, backup file names, and booking
 * notifications.
 */
class SettingsTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    private function settings(array $change): array
    {
        $b = DB::table('business')->find($this->business_id);

        return array_merge([
            'name' => $b->name, 'currency_id' => $b->currency_id, 'time_zone' => $b->time_zone, 'date_format' => $b->date_format,
            'time_format' => $b->time_format, 'accounting_method' => $b->accounting_method, 'fy_start_month' => $b->fy_start_month,
            'sell_price_tax' => $b->sell_price_tax, 'default_profit_percent' => 25, 'transaction_edit_days' => 30,
            'currency_precision' => 2, 'quantity_precision' => 2, 'custom_labels' => [], 'pos_settings' => [],
        ], $change);
    }

    public function test_settings_that_would_break_every_page_are_refused()
    {
        $zone = DB::table('business')->where('id', $this->business_id)->value('time_zone');

        foreach ([['time_zone' => 'Mars/Olympus'], ['date_format' => 'Q'], ['accounting_method' => 'guess'], ['currency_precision' => 40]] as $bad) {
            $this->post('/business/update', $this->settings($bad))->assertRedirect();
            $this->assertFalse((bool) session('status')['success'], json_encode($bad));
        }
        $this->assertSame($zone, DB::table('business')->where('id', $this->business_id)->value('time_zone'));

        // a sound form still saves
        $this->post('/business/update', $this->settings(['time_zone' => 'Africa/Cairo']))->assertRedirect();
        $this->assertSame('Africa/Cairo', DB::table('business')->where('id', $this->business_id)->value('time_zone'));
    }

    public function test_a_backup_is_named_not_reached_by_path()
    {
        $this->get('/backup/download/'.rawurlencode('../../.env'))->assertNotFound();
        $this->post('/backup/delete/'.rawurlencode('../oauth-private.key'))->assertNotFound();
    }

    public function test_a_booking_notification_is_sent_for_the_booking()
    {
        $contact = DB::table('contacts')->where('business_id', $this->business_id)->where('type', 'customer')->value('id');
        // a booking whose id no sale of the business has
        $id = max((int) DB::table('transactions')->max('id'), (int) DB::table('bookings')->max('id')) + 1000;
        DB::table('bookings')->insert([
            'id' => $id, 'contact_id' => $contact, 'business_id' => $this->business_id, 'location_id' => $this->location_id,
            'booking_start' => '2027-07-01 18:00:00', 'booking_end' => '2027-07-01 20:00:00', 'created_by' => $this->user->id,
            'booking_status' => 'booked', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $send = fn () => $this->post('/notification/send', [
            'transaction_id' => $id, 'template_for' => 'new_booking', 'notification_type' => ['email'],
            'to_email' => 'guest@example.test', 'subject' => 'Your table', 'email_body' => 'See you {contact_name}',
            'sms_body' => '', 'whatsapp_text' => '', 'mobile_number' => '',
        ], $this->ajax);

        // with no sender address anywhere, the user is told where to set it
        config(['mail.from.address' => null]);
        $send()->assertJson(['success' => 0, 'msg' => __('lang_v1.error_no_sender_email')]);

        config(['mail.from.address' => 'shop@example.test']);
        $send()->assertJson(['success' => 1]);
    }
}
