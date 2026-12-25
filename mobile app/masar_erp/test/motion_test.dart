import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:lottie/lottie.dart';
import 'package:masar_erp/core/widgets/motion_art.dart';
import 'package:material_ui/material_ui.dart';

void main() {
  // the reader reports what it cannot draw as a warning, not an error
  for (final name in ['splash', 'success', 'empty', 'offline']) {
    test('$name.json is read in full', () async {
      final c = await LottieComposition.fromBytes(File('assets/motion/$name.json').readAsBytesSync());
      expect(c.warnings, isEmpty);
      expect(c.duration, lessThan(const Duration(milliseconds: 1200)));
    });
  }

  testWidgets('the register and cart show their icons where Rive cannot start', (tester) async {
    // flutter test has no Rive engine unless it was downloaded, which is the case under test
    await tester.runAsync(() async {
      await tester.pumpWidget(const MaterialApp(home: Column(children: [TillArt(open: true), BasketArt(count: 2)])));
      await Future<void>.delayed(const Duration(milliseconds: 500));
    });
    await tester.pump();
    expect(tester.takeException(), isNull);
    expect(find.byIcon(Icons.point_of_sale), findsOneWidget);
    expect(find.byIcon(Icons.shopping_basket), findsOneWidget);
  });
}
