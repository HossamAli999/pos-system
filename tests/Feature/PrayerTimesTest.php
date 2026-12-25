<?php

namespace Tests\Feature;

use App\Business;
use App\Utils\PrayerTimesUtil;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Prayer times: the calculation, the settings tab, and what the pages show.
 */
class PrayerTimesTest extends TestCase
{
    use UsesDemoBusiness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function times(string $zone, string $date, array $prayer): array
    {
        $business = new Business;
        $business->time_zone = $zone;
        $business->common_settings = ['prayer' => $prayer];
        $util = new PrayerTimesUtil;

        return array_map(fn ($t) => $t->format('H:i'), $util->times(Carbon::parse($date, $zone), $util->settings($business)));
    }

    private function save(array $prayer, array $extra = [])
    {
        $b = DB::table('business')->find($this->business_id);

        return $this->post('/business/update', array_merge([
            'name' => $b->name, 'currency_id' => $b->currency_id, 'time_zone' => 'Africa/Cairo', 'date_format' => $b->date_format,
            'time_format' => $b->time_format, 'accounting_method' => $b->accounting_method, 'fy_start_month' => $b->fy_start_month,
            'sell_price_tax' => $b->sell_price_tax, 'default_profit_percent' => 25, 'transaction_edit_days' => 30,
            'currency_precision' => 2, 'quantity_precision' => 2, 'custom_labels' => [], 'pos_settings' => [],
            'common_settings' => ['prayer' => $prayer],
        ], $extra))->assertRedirect();
    }

    /** A real file, so its type is read from what it holds. */
    private function upload(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'adhan');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function saved(): array
    {
        return Business::find($this->business_id)->common_settings['prayer'] ?? [];
    }

    public function test_the_times_of_known_days()
    {
        // summer time in Egypt from April to October
        $this->assertSame(['fajr' => '05:16', 'sunrise' => '06:49', 'dhuhr' => '11:55', 'asr' => '14:43', 'maghrib' => '17:02', 'isha' => '18:25'],
            $this->times('Africa/Cairo', '2026-12-25', ['city' => 'cairo']));
        $this->assertSame(['fajr' => '04:08', 'sunrise' => '05:54', 'dhuhr' => '12:57', 'asr' => '16:32', 'maghrib' => '19:59', 'isha' => '21:33'],
            $this->times('Africa/Cairo', '2026-06-21', ['city' => 'cairo']));

        // Umm al-Qura: isha 90 minutes after maghrib, 120 in Ramadan
        foreach (['2026-03-01' => 120, '2026-05-01' => 90] as $date => $minutes) {
            $t = $this->times('Asia/Riyadh', $date, ['city' => 'makkah']);
            $this->assertEquals($minutes, Carbon::parse($t['maghrib'])->diffInMinutes(Carbon::parse($t['isha'])));
        }

        // Hanafi asr is later, and the business's own adjustment is added
        $t = $this->times('Africa/Cairo', '2026-12-25', ['city' => 'cairo', 'asr' => 'hanafi', 'adjust' => ['fajr' => 3, 'isha' => -2]]);
        $this->assertGreaterThan('15:15', $t['asr']);
        $this->assertSame(['05:19', '18:23'], [$t['fajr'], $t['isha']]);

        // no true night: the times are still there and in order
        $t = $this->times('Europe/London', '2026-06-21', []);
        $this->assertCount(6, $t);
        $this->assertLessThan($t['sunrise'], $t['fajr']);
    }

    public function test_the_part_of_the_day()
    {
        $util = new PrayerTimesUtil;
        foreach (['03:59' => 'evening', '04:00' => 'morning', '11:59' => 'morning', '12:00' => 'afternoon', '17:00' => 'evening', '23:30' => 'evening'] as $at => $part) {
            $this->assertSame($part, $util->partOfDay(Carbon::parse($at)), $at);
        }
    }

    public function test_the_settings_tab_is_checked_and_saved()
    {
        foreach ([['city' => 'atlantis'], ['method' => 'guess'], ['city' => 'custom', 'latitude' => 'x', 'longitude' => 1], ['city' => 'custom', 'latitude' => 95, 'longitude' => 1], ['adjust' => ['fajr' => 400]]] as $bad) {
            $this->save($bad + ['enabled' => 1]);
            $this->assertFalse((bool) session('status')['success'], json_encode($bad));
        }
        $this->assertSame([], $this->saved());

        $this->save(['enabled' => 1, 'city' => 'alexandria', 'method' => '', 'asr' => 'hanafi', 'adjust' => ['fajr' => '2']]);
        $this->assertTrue((bool) session('status')['success']);
        $this->assertSame('alexandria', $this->saved()['city']);
        $this->assertSame(2, $this->saved()['adjust']['fajr']);

        $this->get('/home')->assertOk()->assertSee('day-clock__menu', false);
        $this->get('/prayer-times')->assertOk()->assertJsonPath('enabled', true)->assertJsonCount(2, 'days')->assertJsonPath('days.0.times.0.key', 'fajr');

        // off: the clock stays, the times go
        $this->save(['enabled' => 0]);
        $this->get('/home')->assertOk()->assertSee('day_clock', false)->assertDontSee('day-clock__menu', false);
    }

    public function test_an_adhan_recording_is_kept_until_it_is_removed()
    {
        Storage::fake('local');
        $wav = file_get_contents(public_path('audio/adhan-tone.wav'));

        // a page named .mp3 is not a recording
        $this->save(['enabled' => 1], ['prayer_adhan' => $this->upload('adhan.mp3', '<script>alert(1)</script>')]);
        $this->assertFalse((bool) session('status')['success']);

        $this->save(['enabled' => 1], ['prayer_adhan' => $this->upload('adhan.wav', $wav)]);
        $this->assertTrue((bool) session('status')['success'], json_encode(session('status')));
        $sound = $this->saved()['sound'];
        Storage::disk('local')->assertExists("adhan/$sound");

        // another save of the page, and a save without this tab, keep it
        $this->save(['enabled' => 1, 'sound' => '../../.env']);
        $this->assertSame($sound, $this->saved()['sound']);
        $this->get('/prayer-times')->assertJsonPath('sound', asset("uploads/adhan/$sound"));

        $this->save(['enabled' => 1], ['remove_prayer_adhan' => 1]);
        $this->assertArrayNotHasKey('sound', $this->saved());
        Storage::disk('local')->assertMissing("adhan/$sound");
    }
}
