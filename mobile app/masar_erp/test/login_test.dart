import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:masar_erp/app.dart';
import 'package:masar_erp/core/auth/session.dart';
import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';

void main() {
  testWidgets('signed out, the app opens the sign-in screen in Arabic, right to left', (tester) async {
    SharedPreferences.setMockInitialValues({'locale': 'ar'});
    final prefs = await SharedPreferences.getInstance();
    await tester.pumpWidget(ProviderScope(
      overrides: [sharedPrefsProvider.overrideWithValue(prefs)],
      child: const MasarApp(),
    ));
    await tester.pumpAndSettle();

    expect(find.text('تسجيل الدخول'), findsWidgets);
    expect(find.text('English'), findsOneWidget);
    final dir = Directionality.of(tester.element(find.byType(TextFormField).first));
    expect(dir, TextDirection.rtl);

    // empty fields are refused before anything is sent
    await tester.tap(find.byType(FilledButton));
    await tester.pumpAndSettle();
    expect(find.text('مطلوب'), findsWidgets);

    // the language switch
    await tester.tap(find.text('English'));
    await tester.pumpAndSettle();
    expect(find.text('Sign in'), findsWidgets);
  });
}
