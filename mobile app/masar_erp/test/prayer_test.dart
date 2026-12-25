import 'dart:ui' show Locale;

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:masar_erp/core/auth/session.dart';
import 'package:masar_erp/core/l10n/strings.dart';
import 'package:masar_erp/core/models/me.dart';
import 'package:masar_erp/features/home/home_screen.dart';
import 'package:masar_erp/features/prayer/adhan_alerts.dart';
import 'package:masar_erp/features/prayer/prayer_card.dart';
import 'package:masar_erp/features/prayer/prayer_times.dart';
import 'package:material_ui/material_ui.dart' hide Locale;
import 'package:shared_preferences/shared_preferences.dart';

Map<String, dynamic> _time(String key, String name, String time, DateTime at, {bool prayer = true}) =>
    {'key': key, 'name': name, 'time': time, 'at': at.millisecondsSinceEpoch ~/ 1000, 'prayer': prayer};

void main() {
  final now = DateTime.now();
  PrayerTimes sample() => PrayerTimes.fromJson({
        'enabled': true,
        'city': 'القاهرة',
        'days': [
          {
            'times': [
              _time('fajr', 'الفجر', '05:16', now.subtract(const Duration(hours: 9))),
              _time('sunrise', 'الشروق', '06:49', now.add(const Duration(minutes: 5)), prayer: false),
              _time('asr', 'العصر', '14:43', now.add(const Duration(minutes: 79, seconds: 30))),
              _time('isha', 'العشاء', '18:25', now.add(const Duration(hours: 4))),
            ],
          },
          {
            'times': [_time('fajr', 'الفجر', '05:17', now.add(const Duration(hours: 15)))],
          },
        ],
      });

  test('the next prayer is not the sunrise, and after isha it is tomorrow', () {
    final t = sample();
    expect(t.next(now)!.key, 'asr');
    expect(t.day(now).length, 4);
    final night = now.add(const Duration(hours: 5));
    expect(t.next(night)!.time, '05:17');
    expect(t.day(night).length, 1);
    expect(const PrayerTimes().next(now), isNull);
  });

  test('times follow the business clock, greetings the hour', () {
    expect(clock('14:43', twelve: true), '2:43');
    expect(clock('14:43', twelve: false), '14:43');
    expect(greetingKey(DateTime(2026, 1, 1, 4)), 'good_morning');
    expect(greetingKey(DateTime(2026, 1, 1, 12)), 'good_afternoon');
    expect(greetingKey(DateTime(2026, 1, 1, 2)), 'good_evening');
  });

  testWidgets('the card counts down to the next prayer and its bell switches the alerts off', (tester) async {
    SharedPreferences.setMockInitialValues({'locale': 'ar'});
    final prefs = await SharedPreferences.getInstance();
    final me = Me.fromJson({
      'user': {'id': 1, 'username': 'a', 'name': 'A'},
      'business': {'id': 1, 'name': 'B'},
    });
    await tester.pumpWidget(ProviderScope(
      overrides: [
        sharedPrefsProvider.overrideWithValue(prefs),
        meProvider.overrideWithValue(me),
        prayerTimesProvider.overrideWith((ref) async => sample()),
        adhanScheduleProvider.overrideWith((ref) async => AdhanState.onTime),
      ],
      child: MaterialApp(
        locale: const Locale('ar'),
        supportedLocales: const [Locale('ar'), Locale('en')],
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
        home: const Scaffold(body: SizedBox(width: 330, child: PrayerCard())),
      ),
    ));
    await tester.pump();
    await tester.pump();
    expect(find.textContaining('بعد 1:20', findRichText: true), findsOneWidget);
    expect(find.text('القاهرة'), findsOneWidget);
    expect(find.text('الشروق'), findsNothing);

    await tester.tap(find.byTooltip(S(const Locale('ar')).t('adhan_alerts')));
    await tester.pump();
    expect(prefs.getBool('adhan_alerts'), isFalse);
    expect(find.byIcon(Icons.notifications_off_outlined), findsOneWidget);
    await tester.pumpWidget(const SizedBox());
  });
}
