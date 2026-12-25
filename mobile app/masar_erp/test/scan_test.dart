import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:masar_erp/core/widgets/scan.dart';
import 'package:masar_erp/features/pos/pos_screen.dart';
import 'package:material_ui/material_ui.dart';

void main() {
  test('a code in front of the camera counts once until it goes away', () {
    final gate = ScanGate(gap: const Duration(seconds: 1));
    final t = DateTime(2026);
    DateTime at(int ms) => t.add(Duration(milliseconds: ms));
    expect(gate.accept('A', at(0)), isTrue);
    // held there, read again and again
    expect([for (var ms = 250; ms <= 3000; ms += 250) gate.accept('A', at(ms))], everyElement(isFalse));
    expect(gate.accept('B', at(3100)), isTrue);
    expect(gate.accept('A', at(3200)), isTrue);
    // the same product again, after a gap
    expect(gate.accept('A', at(4500)), isTrue);
  });

  test('a number to edit keeps the decimals the server has', () {
    expect([plain(12), plain(12.5), plain(10.3333), plain(100), plain(0), plain(1018.6)], ['12', '12.5', '10.3333', '100', '0', '1018.6']);
  });

  Widget app(Widget home) => MaterialApp(
        locale: const Locale('en'),
        supportedLocales: const [Locale('en'), Locale('ar')],
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
        home: home,
      );

  testWidgets('one scan closes the camera with the code', (tester) async {
    String? got;
    await tester.pumpWidget(app(Builder(
      builder: (context) => TextButton(
        onPressed: () async => got = await Navigator.of(context).push<String>(MaterialPageRoute(
            builder: (_) => ScanScreen(camera: (read) => TextButton(onPressed: () => read(' 6221 '), child: const Text('camera'))))),
        child: const Text('open'),
      ),
    )));
    await tester.tap(find.text('open'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('camera'));
    await tester.pumpAndSettle();
    expect(got, '6221');
    expect(find.text('open'), findsOneWidget);
  });

  testWidgets('scanning many says what each was and stays open', (tester) async {
    tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(SystemChannels.platform, (_) async => null);
    final codes = <String>[];
    var next = '111';
    await tester.pumpWidget(app(ScanScreen(
      camera: (read) => TextButton(onPressed: () => read(next), child: const Text('camera')),
      onCode: (code) async {
        codes.add(code);
        return code == '111' ? 'Tea' : null;
      },
    )));
    await tester.tap(find.text('camera'));
    await tester.pumpAndSettle();
    expect(find.text('Tea'), findsOneWidget);
    next = '999';
    await tester.tap(find.text('camera'));
    await tester.pumpAndSettle();
    expect(find.text('No product here with the code 999.'), findsOneWidget);
    expect(find.text('Done'), findsOneWidget);
    expect(codes, ['111', '999']);
  });
}
