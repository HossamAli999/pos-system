<?php

namespace App\Utils;

use Carbon\Carbon;

/**
 * The day of a business: morning or evening, and the prayer times of its
 * city. Calculated from the sun's position, so it works offline. The settings
 * are business.common_settings['prayer']; what is not set follows the
 * business's time zone (config/prayer.php).
 */
class PrayerTimesUtil extends Util
{
    public const PRAYERS = ['fajr', 'dhuhr', 'asr', 'maghrib', 'isha'];

    /** morning, afternoon or evening. */
    public function partOfDay(?Carbon $now = null): string
    {
        $hour = ($now ?? Carbon::now())->hour;

        return $hour >= 4 && $hour < 12 ? 'morning' : ($hour >= 12 && $hour < 17 ? 'afternoon' : 'evening');
    }

    public function greeting(string $name, ?Carbon $now = null): string
    {
        return __('prayer.good_'.$this->partOfDay($now), ['name' => $name]);
    }

    /** What the business chose, completed with what its time zone suggests. */
    public function settings($business): array
    {
        $saved = $business->common_settings['prayer'] ?? [];
        $place = (new \DateTimeZone($this->zone($business)))->getLocation() ?: [];
        $country = $place['country_code'] ?? '';
        $city = config('prayer.cities.'.($saved['city'] ?? ''));

        return [
            'enabled' => isset($saved['enabled']) ? (bool) $saved['enabled'] : config("prayer.countries.$country") !== null,
            'city' => $saved['city'] ?? '',
            'latitude' => (float) ($city[0] ?? $saved['latitude'] ?? $place['latitude'] ?? 0),
            'longitude' => (float) ($city[1] ?? $saved['longitude'] ?? $place['longitude'] ?? 0),
            'method' => $saved['method'] ?? config("prayer.countries.$country", 'mwl'),
            'asr' => $saved['asr'] ?? 'standard',
            'adjust' => collect(self::PRAYERS)->mapWithKeys(fn ($p) => [$p => (int) ($saved['adjust'][$p] ?? 0)])->all(),
            'sound' => $saved['sound'] ?? null,
        ];
    }

    /**
     * The settings form, checked. Throws InvalidArgumentException, which the settings page shows.
     */
    public function cleanSettings(array $in, ?string $sound): array
    {
        $bad = fn ($name) => throw new \InvalidArgumentException(__('lang_v1.error_invalid_setting', ['name' => $name]));
        $out = ['enabled' => empty($in['enabled']) ? 0 : 1];

        $city = (string) ($in['city'] ?? '');
        if ($city !== '' && $city !== 'custom') {
            config("prayer.cities.$city") !== null || $bad(__('prayer.city'));
        }
        if ($city !== '') {
            $out['city'] = $city;
        }
        if ($city === 'custom') {
            foreach (['latitude' => 90, 'longitude' => 180] as $key => $max) {
                $value = $in[$key] ?? '';
                is_numeric($value) && abs($value) <= $max || $bad(__("prayer.$key"));
                $out[$key] = (float) $value;
            }
        }
        if (! empty($in['method'])) {
            config('prayer.methods.'.$in['method']) !== null || $bad(__('prayer.method'));
            $out['method'] = $in['method'];
        }
        $out['asr'] = ($in['asr'] ?? '') === 'hanafi' ? 'hanafi' : 'standard';
        foreach (self::PRAYERS as $prayer) {
            $minutes = (int) ($in['adjust'][$prayer] ?? 0);
            abs($minutes) <= 60 || $bad(__("prayer.$prayer"));
            $out['adjust'][$prayer] = $minutes;
        }
        if ($sound) {
            $out['sound'] = $sound;
        }

        return $out;
    }

    /** What the header, the dashboard and the app show: the coming days' times. */
    public function forBusiness($business, int $days = 2): array
    {
        $settings = $this->settings($business);
        $city = config('prayer.cities.'.$settings['city']);
        $today = Carbon::now($this->zone($business))->startOfDay();

        return [
            'enabled' => $settings['enabled'],
            'time_zone' => $this->zone($business),
            'city' => $city ? $city[app()->getLocale() == 'ar' ? 2 : 3] : null,
            'sound' => $settings['sound'] ? asset('uploads/adhan/'.$settings['sound']) : null,
            'days' => ! $settings['enabled'] ? [] : collect(range(0, $days - 1))->map(function ($i) use ($settings, $today) {
                $date = $today->copy()->addDays($i);

                return [
                    'date' => $date->toDateString(),
                    'times' => collect($this->times($date, $settings))->map(fn ($at, $key) => [
                        'key' => $key,
                        'name' => $key == 'dhuhr' && $date->isFriday() ? __('prayer.jumuah') : __("prayer.$key"),
                        'time' => $at->format('H:i'),
                        'at' => $at->getTimestamp(),
                        'prayer' => $key != 'sunrise',
                    ])->values()->all(),
                ];
            })->all(),
        ];
    }

    /**
     * The times of one day, to the minute, in the zone of $date. A time the
     * sun does not give (far north in summer) is left out for sunrise and
     * maghrib, and taken as a seventh of the night for fajr and isha.
     *
     * @return array<string, Carbon>
     */
    public function times(Carbon $date, array $settings): array
    {
        $method = config('prayer.methods.'.$settings['method']) ?? config('prayer.methods.mwl');
        $lat = deg2rad($settings['latitude']);
        $midnight = Carbon::create($date->year, $date->month, $date->day, 0, 0, 0, 'UTC');
        // days since noon of 1 January 2000, at the middle of the day there
        $start = $midnight->getTimestamp() / 86400 - 10957.5 - $settings['longitude'] / 360;

        // the sun's declination and the hour (UTC) it crosses the meridian, at a given hour of the day
        $sun = function (float $hour) use ($start, $settings) {
            $d = $start + $hour / 24;
            $g = deg2rad(fmod(357.529 + 0.98560028 * $d, 360));
            $q = fmod(280.459 + 0.98564736 * $d, 360);
            $l = deg2rad($q + 1.915 * sin($g) + 0.020 * sin(2 * $g));
            $e = deg2rad(23.439 - 0.00000036 * $d);
            $ra = fmod(rad2deg(atan2(cos($e) * sin($l), cos($l))) / 15 + 24, 24);
            $equation = fmod($q / 15 - $ra + 36, 24) - 12;

            return [asin(sin($e) * sin($l)), 12 - $equation - $settings['longitude'] / 15];
        };
        // when the sun stands $angle below the horizon ($side -1 before noon, 1 after)
        $at = function (float $angle, int $side, float $guess) use ($sun, $lat, $settings) {
            $hour = null;
            for ($i = 0; $i < 2; $i++) {
                [$declination, $noon] = $sun($guess);
                $cos = (-sin(deg2rad($angle)) - sin($declination) * sin($lat)) / (cos($declination) * cos($lat));
                if (abs($cos) > 1) {
                    return null;
                }
                $hour = $noon + $side * rad2deg(acos($cos)) / 15;
                $guess = $hour + $settings['longitude'] / 15;
            }

            return $hour;
        };

        [, $noon] = $sun(12);
        $times = ['fajr' => $at($method['fajr'], -1, 5), 'sunrise' => $at(0.833, -1, 6), 'dhuhr' => $noon];
        [$declination] = $sun(15);
        $shadow = ($settings['asr'] == 'hanafi' ? 2 : 1) + tan(abs($lat - $declination));
        $times['asr'] = $at(-rad2deg(atan(1 / $shadow)), 1, 15);
        $times['maghrib'] = $at(0.833, 1, 18);
        $times['isha'] = isset($method['isha_minutes'])
            // Umm al-Qura leaves two hours after maghrib in Ramadan
            ? ($times['maghrib'] === null ? null : $times['maghrib'] + ($settings['method'] == 'makkah' && $this->isRamadan($date) ? 120 : $method['isha_minutes']) / 60)
            : $at($method['isha'], 1, 18);

        if ($times['sunrise'] !== null && $times['maghrib'] !== null) {
            $portion = (24 - ($times['maghrib'] - $times['sunrise'])) / 7;
            $times['fajr'] ??= $times['sunrise'] - $portion;
            $times['isha'] ??= $times['maghrib'] + $portion;
        }

        return collect($times)->filter(fn ($hour) => $hour !== null)->map(fn ($hour, $key) => Carbon::createFromTimestamp(
            (int) round($midnight->getTimestamp() / 60 + $hour * 60) * 60, $date->getTimezone()
        )->addMinutes($settings['adjust'][$key] ?? 0))->all();
    }

    private function isRamadan(Carbon $date): bool
    {
        if (! class_exists(\IntlCalendar::class)) {
            return false;
        }
        $calendar = \IntlCalendar::createInstance($date->getTimezone()->getName(), 'en@calendar=islamic-umalqura');
        $calendar->setTime($date->copy()->setTime(12, 0)->getTimestamp() * 1000);

        return $calendar->get(\IntlCalendar::FIELD_MONTH) == 8;
    }

    private function zone($business): string
    {
        return $business->time_zone ?: config('app.timezone');
    }
}
