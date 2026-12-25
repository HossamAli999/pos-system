import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:integration_test/integration_test.dart';
import 'package:masar_erp/core/widgets/common.dart';
import 'package:masar_erp/features/prayer/adhan_alerts.dart';
import 'package:masar_erp/features/prayer/prayer_times.dart';
import 'package:masar_erp/features/shell/app_shell.dart';
import 'package:masar_erp/main.dart' as app;
import 'package:material_ui/material_ui.dart';
import 'package:webview_flutter/webview_flutter.dart';

/// The app on a device against a real server with the demo business:
/// `flutter test integration_test --dart-define=API_BASE_URL=http://10.0.2.2:8765`.
void main() {
  IntegrationTestWidgetsFlutterBinding.ensureInitialized();

  testWidgets('signs in and opens the daily screens and a portal page', (tester) async {
    // some screens keep moving, so nothing here waits for the app to settle
    Future<void> until(Finder what, {int seconds = 60}) async {
      for (var i = 0; i < seconds * 5; i++) {
        await tester.pump(const Duration(milliseconds: 200));
        if (what.evaluate().isNotEmpty) return;
      }
      fail('did not appear: $what');
    }

    Future<void> hold(int seconds) async {
      for (var i = 0; i < seconds * 5; i++) {
        await tester.pump(const Duration(milliseconds: 200));
      }
    }

    void noError(String path) {
      expect(tester.takeException(), isNull, reason: path);
      expect([for (final e in tester.widgetList<ErrorView>(find.byType(ErrorView))) '${e.error}'], isEmpty, reason: path);
    }

    app.main();
    await until(find.byType(TextFormField));
    await tester.enterText(find.byType(TextFormField).at(0), 'admin');
    await tester.enterText(find.byType(TextFormField).at(1), '123456');
    await tester.tap(find.byType(FilledButton));
    await until(find.byType(AppShell));
    await hold(4);

    final router = GoRouter.of(tester.element(find.byType(AppShell)));
    for (final path in ['/pos', '/sales', '/menu', '/products', '/purchases', '/records/employees', '/records/expenses', '/report/tax', '/reports', '/accounts']) {
      router.go(path);
      await hold(4);
      noError(path);
    }

    // a page with no screen of its own: the portal's, signed in through a one-time link
    router.go('/portal?path=${Uri.encodeQueryComponent('/business/settings')}');
    await until(find.byType(WebViewWidget));
    await hold(12);
    noError('portal');
    final page = tester.widget<WebViewWidget>(find.byType(WebViewWidget)).platform.params.controller;
    final url = '${await page.currentUrl()}';
    expect(url, contains('/business/settings'));
  }, timeout: const Timeout(Duration(minutes: 8)));

  testWidgets('the phone takes the adhan alerts, with their icon and sound', (tester) async {
    final at = DateTime.now().add(const Duration(hours: 1));
    final times = PrayerTimes(enabled: true, city: 'القاهرة', days: [
      [for (final (i, key) in ['fajr', 'dhuhr', 'asr'].indexed) PrayerTime(key: key, name: key, time: '05:16', at: at.add(Duration(hours: i)), isPrayer: true)],
    ]);
    expect(await scheduleAdhan(times, const Locale('ar'), exact: false), 3);
    await cancelAdhanAlerts();
  });
}
