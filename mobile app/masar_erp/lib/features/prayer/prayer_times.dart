import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../core/auth/session.dart';

class PrayerTime {
  const PrayerTime({required this.key, required this.name, required this.time, required this.at, required this.isPrayer});
  final String key;
  final String name;

  /// HH:mm on the business's clock, which may not be this phone's.
  final String time;
  final DateTime at;

  /// Sunrise is shown but not called for.
  final bool isPrayer;

  factory PrayerTime.fromJson(Map<String, dynamic> j) => PrayerTime(
        key: '${j['key']}',
        name: '${j['name']}',
        time: '${j['time']}',
        at: DateTime.fromMillisecondsSinceEpoch((j['at'] as num).toInt() * 1000),
        isPrayer: j['prayer'] == true,
      );
}

/// The coming days' prayer times, as the portal calculated them
/// (GET prayer-times). Off for a business that switched them off.
class PrayerTimes {
  const PrayerTimes({this.enabled = false, this.city, this.days = const []});
  final bool enabled;
  final String? city;
  final List<List<PrayerTime>> days;

  factory PrayerTimes.fromJson(Map<String, dynamic> j) => PrayerTimes(
        enabled: j['enabled'] == true,
        city: j['city'] as String?,
        days: [
          for (final d in (j['days'] as List? ?? const []))
            [for (final t in ((d as Map)['times'] as List)) PrayerTime.fromJson((t as Map).cast<String, dynamic>())],
        ],
      );

  Iterable<PrayerTime> get prayers => days.expand((d) => d).where((t) => t.isPrayer);

  PrayerTime? next(DateTime now) => prayers.where((t) => t.at.isAfter(now)).firstOrNull;

  /// The day to show: today until isha, then tomorrow.
  List<PrayerTime> day(DateTime now) => days.where((d) => d.isNotEmpty && d.last.at.isAfter(now)).firstOrNull ?? const [];
}

/// Kept on the phone too, so the times are there without a connection.
final prayerTimesProvider = FutureProvider<PrayerTimes>((ref) async {
  final api = ref.watch(apiProvider);
  final prefs = ref.read(sharedPrefsProvider);
  final session = ref.read(sessionProvider).value;
  final cacheKey = 'prayer_times:${session?.baseUrl}:${session?.me?.business.id}';
  try {
    final data = ((await api.get('/prayer-times'))['data'] as Map).cast<String, dynamic>();
    await prefs.setString(cacheKey, jsonEncode(data));
    return PrayerTimes.fromJson(data);
  } catch (_) {
    final kept = prefs.getString(cacheKey);
    return kept == null ? const PrayerTimes() : PrayerTimes.fromJson(jsonDecode(kept) as Map<String, dynamic>);
  }
});
