import 'package:flutter/foundation.dart';
import 'package:flutter/widgets.dart' show Locale;
import 'package:flutter_local_notifications/flutter_local_notifications.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:timezone/timezone.dart' as tz;

import '../../core/auth/session.dart';
import '../../core/l10n/strings.dart';
import 'prayer_times.dart';

/// Notifications at prayer times exist on phones only, not in the web preview.
bool get adhanAlertsSupported => !kIsWeb && (defaultTargetPlatform == TargetPlatform.android || defaultTargetPlatform == TargetPlatform.iOS);

final _plugin = FlutterLocalNotificationsPlugin();
Future<void>? _ready;

Future<void> _init() => _ready ??= _plugin
    .initialize(
      settings: const InitializationSettings(
        android: AndroidInitializationSettings('ic_adhan'),
        iOS: DarwinInitializationSettings(requestAlertPermission: false, requestSoundPermission: false, requestBadgePermission: false),
      ),
    )
    .then((_) {});

AndroidFlutterLocalNotificationsPlugin? get _android =>
    _plugin.resolvePlatformSpecificImplementation<AndroidFlutterLocalNotificationsPlugin>();
IOSFlutterLocalNotificationsPlugin? get _ios => _plugin.resolvePlatformSpecificImplementation<IOSFlutterLocalNotificationsPlugin>();

/// Whether this user wants the adhan on this phone. On until switched off.
class AdhanAlerts extends Notifier<bool> {
  @override
  bool build() => ref.watch(sharedPrefsProvider).getBool('adhan_alerts') ?? true;

  void set(bool on) {
    ref.read(sharedPrefsProvider).setBool('adhan_alerts', on);
    state = on;
  }
}

final adhanAlertsProvider = NotifierProvider<AdhanAlerts, bool>(AdhanAlerts.new);

/// How the alerts stand on this phone.
enum AdhanState {
  off,

  /// The phone does not let the app show notifications.
  blocked,

  /// Android may hold them back by some minutes to save the battery.
  late,
  onTime,
}

/// Schedules the coming days' prayers with the phone, so they come with the
/// app closed and without a connection. Runs again whenever the times, the
/// switch or the language change, which is at least each time the app opens;
/// a phone that does not open the app for ten days stops being called.
final adhanScheduleProvider = FutureProvider<AdhanState>((ref) async {
  final wanted = ref.watch(adhanAlertsProvider);
  final locale = ref.watch(settingsProvider.select((s) => s.locale));
  final times = await ref.watch(prayerTimesProvider.future);
  if (!adhanAlertsSupported) return AdhanState.off;
  try {
    await _init();
    await _plugin.cancelAll();
    if (!wanted || !times.enabled) return AdhanState.off;

    final allowed = await _android?.requestNotificationsPermission() ?? await _ios?.requestPermissions(alert: true, sound: true) ?? false;
    if (!allowed) return AdhanState.blocked;
    final exact = await _android?.canScheduleExactNotifications() ?? true;
    await scheduleAdhan(times, locale, exact: exact);
    return exact ? AdhanState.onTime : AdhanState.late;
  } catch (e) {
    // the rest of the app does not depend on the alerts
    debugPrint('adhan alerts: $e');
    return AdhanState.blocked;
  }
});

/// Hands the coming prayers to the phone. Returns how many it now holds.
@visibleForTesting
Future<int> scheduleAdhan(PrayerTimes times, Locale locale, {required bool exact}) async {
  await _init();
  final now = DateTime.now();
  final strings = S(locale);
  final details = NotificationDetails(
    android: AndroidNotificationDetails(
      'adhan',
      strings.t('prayer_times'),
      importance: Importance.max,
      priority: Priority.high,
      category: AndroidNotificationCategory.reminder,
      sound: const RawResourceAndroidNotificationSound('adhan_tone'),
      // an adhan of an hour ago is of no use
      timeoutAfter: const Duration(minutes: 30).inMilliseconds,
    ),
    iOS: const DarwinNotificationDetails(sound: 'adhan_tone.wav', presentAlert: true, presentSound: true),
  );
  var id = 0;
  for (final p in times.prayers.where((p) => p.at.isAfter(now)).take(50)) {
    await _plugin.zonedSchedule(
      id: id++,
      title: strings.t('adhan_now', {'prayer': p.name}),
      body: [p.time, ?times.city].join(' · '),
      scheduledDate: tz.TZDateTime.fromMillisecondsSinceEpoch(tz.UTC, p.at.millisecondsSinceEpoch),
      notificationDetails: details,
      androidScheduleMode: exact ? AndroidScheduleMode.exactAllowWhileIdle : AndroidScheduleMode.inexactAllowWhileIdle,
    );
  }
  return (await _plugin.pendingNotificationRequests()).length;
}

/// Android asks for this on a settings page of its own.
Future<void> allowExactAdhan() async => _android?.requestExactAlarmsPermission();

/// Signing out: the next user of the phone may not want them.
Future<void> cancelAdhanAlerts() async {
  if (!adhanAlertsSupported) return;
  try {
    await _init();
    await _plugin.cancelAll();
  } catch (_) {}
}
