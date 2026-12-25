import 'package:flutter_test/flutter_test.dart';
import 'package:masar_erp/core/widgets/common.dart';
import 'package:material_ui/material_ui.dart';

void main() {
  testWidgets('an amount over its status fits inside a list tile, large text too', (tester) async {
    for (final scale in [1.0, 1.6]) {
      await tester.pumpWidget(MaterialApp(
        home: MediaQuery(
          data: MediaQueryData(textScaler: TextScaler.linear(scale)),
          child: Scaffold(
            body: ListTile(
              title: const Text('Name'),
              subtitle: const Text('Details'),
              trailing: const TileEnd(children: [Text('1,500.00'), SizedBox(height: 4), StatusChip('paid', label: 'Paid')]),
            ),
          ),
        ),
      ));
      final tile = tester.getRect(find.byType(ListTile)), chip = tester.getRect(find.byType(StatusChip));
      expect(chip.bottom, lessThanOrEqualTo(tile.bottom));
      expect(tester.takeException(), isNull);
    }
  });
}
