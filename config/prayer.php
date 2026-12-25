<?php

/*
| Prayer times (app/Utils/PrayerTimesUtil.php). They are calculated here, no
| outside service is asked.
*/
return [
    // the sun's angle below the horizon at fajr and isha; isha_minutes: after maghrib instead
    'methods' => [
        'egypt' => ['fajr' => 19.5, 'isha' => 17.5],
        'makkah' => ['fajr' => 18.5, 'isha_minutes' => 90],
        'mwl' => ['fajr' => 18, 'isha' => 17],
        'karachi' => ['fajr' => 18, 'isha' => 18],
        'dubai' => ['fajr' => 18.2, 'isha' => 18.2],
        'kuwait' => ['fajr' => 18, 'isha' => 17.5],
        'qatar' => ['fajr' => 18, 'isha_minutes' => 90],
        'morocco' => ['fajr' => 19, 'isha' => 17],
        'isna' => ['fajr' => 15, 'isha' => 15],
    ],

    // the method a business starts with, by the country of its time zone. Businesses
    // in these countries get prayer times without setting anything; elsewhere they are
    // off until someone turns them on.
    'countries' => [
        'EG' => 'egypt', 'SD' => 'egypt', 'LY' => 'egypt', 'SY' => 'egypt', 'LB' => 'egypt', 'IQ' => 'egypt',
        'SA' => 'makkah', 'YE' => 'makkah', 'BH' => 'makkah', 'AE' => 'dubai', 'OM' => 'dubai', 'KW' => 'kuwait', 'QA' => 'qatar',
        'JO' => 'karachi', 'PS' => 'egypt', 'MA' => 'morocco', 'DZ' => 'mwl', 'TN' => 'karachi', 'MR' => 'mwl', 'SO' => 'mwl',
    ],

    // key => [latitude, longitude, Arabic, English]
    'cities' => [
        'cairo' => [30.0444, 31.2357, 'القاهرة', 'Cairo'],
        'giza' => [30.0131, 31.2089, 'الجيزة', 'Giza'],
        'alexandria' => [31.2001, 29.9187, 'الإسكندرية', 'Alexandria'],
        'port_said' => [31.2653, 32.3019, 'بورسعيد', 'Port Said'],
        'suez' => [29.9668, 32.5498, 'السويس', 'Suez'],
        'ismailia' => [30.5965, 32.2715, 'الإسماعيلية', 'Ismailia'],
        'damietta' => [31.4165, 31.8133, 'دمياط', 'Damietta'],
        'mansoura' => [31.0409, 31.3785, 'المنصورة', 'Mansoura'],
        'tanta' => [30.7865, 31.0004, 'طنطا', 'Tanta'],
        'zagazig' => [30.5877, 31.5020, 'الزقازيق', 'Zagazig'],
        'banha' => [30.4660, 31.1848, 'بنها', 'Banha'],
        'shibin' => [30.5526, 31.0090, 'شبين الكوم', 'Shibin El Kom'],
        'kafr_elsheikh' => [31.1107, 30.9388, 'كفر الشيخ', 'Kafr El Sheikh'],
        'damanhour' => [31.0341, 30.4682, 'دمنهور', 'Damanhour'],
        'fayoum' => [29.3084, 30.8428, 'الفيوم', 'Fayoum'],
        'beni_suef' => [29.0661, 31.0994, 'بني سويف', 'Beni Suef'],
        'minya' => [28.1099, 30.7503, 'المنيا', 'Minya'],
        'asyut' => [27.1809, 31.1837, 'أسيوط', 'Asyut'],
        'sohag' => [26.5591, 31.6957, 'سوهاج', 'Sohag'],
        'qena' => [26.1551, 32.7160, 'قنا', 'Qena'],
        'luxor' => [25.6872, 32.6396, 'الأقصر', 'Luxor'],
        'aswan' => [24.0889, 32.8998, 'أسوان', 'Aswan'],
        'hurghada' => [27.2579, 33.8116, 'الغردقة', 'Hurghada'],
        'sharm' => [27.9158, 34.3300, 'شرم الشيخ', 'Sharm El Sheikh'],
        'arish' => [31.1316, 33.7984, 'العريش', 'Arish'],
        'matrouh' => [31.3543, 27.2373, 'مرسى مطروح', 'Marsa Matrouh'],
        'kharga' => [25.4390, 30.5586, 'الخارجة', 'Kharga'],
        'makkah' => [21.3891, 39.8579, 'مكة المكرمة', 'Makkah'],
        'madinah' => [24.5247, 39.5692, 'المدينة المنورة', 'Madinah'],
        'riyadh' => [24.7136, 46.6753, 'الرياض', 'Riyadh'],
        'jeddah' => [21.4858, 39.1925, 'جدة', 'Jeddah'],
        'dammam' => [26.4207, 50.0888, 'الدمام', 'Dammam'],
        'dubai' => [25.2048, 55.2708, 'دبي', 'Dubai'],
        'abu_dhabi' => [24.4539, 54.3773, 'أبوظبي', 'Abu Dhabi'],
        'kuwait' => [29.3759, 47.9774, 'الكويت', 'Kuwait City'],
        'doha' => [25.2854, 51.5310, 'الدوحة', 'Doha'],
        'manama' => [26.2285, 50.5860, 'المنامة', 'Manama'],
        'muscat' => [23.5880, 58.3829, 'مسقط', 'Muscat'],
        'sanaa' => [15.3694, 44.1910, 'صنعاء', 'Sanaa'],
        'amman' => [31.9454, 35.9284, 'عمّان', 'Amman'],
        'jerusalem' => [31.7683, 35.2137, 'القدس', 'Jerusalem'],
        'gaza' => [31.5017, 34.4668, 'غزة', 'Gaza'],
        'beirut' => [33.8938, 35.5018, 'بيروت', 'Beirut'],
        'damascus' => [33.5138, 36.2765, 'دمشق', 'Damascus'],
        'baghdad' => [33.3152, 44.3661, 'بغداد', 'Baghdad'],
        'khartoum' => [15.5007, 32.5599, 'الخرطوم', 'Khartoum'],
        'tripoli' => [32.8872, 13.1913, 'طرابلس', 'Tripoli'],
        'tunis' => [36.8065, 10.1815, 'تونس', 'Tunis'],
        'algiers' => [36.7538, 3.0588, 'الجزائر', 'Algiers'],
        'casablanca' => [33.5731, -7.5898, 'الدار البيضاء', 'Casablanca'],
        'rabat' => [34.0209, -6.8416, 'الرباط', 'Rabat'],
        'istanbul' => [41.0082, 28.9784, 'إسطنبول', 'Istanbul'],
    ],
];
