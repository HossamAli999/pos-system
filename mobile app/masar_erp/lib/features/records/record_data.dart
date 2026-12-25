import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/theme.dart';
import '../pos/pos_screen.dart' show plain;

/// The general screens: the server describes a module (its rows, the detail
/// page's sections, the form's fields and the buttons), the app draws it.
typedef Json = Map<String, dynamic>;

/// Counts the changes made in this session, so open lists and detail pages
/// load again after something was saved.
class RecordsRevision extends Notifier<int> {
  @override
  int build() => 0;
  void changed() => state++;
}

final recordsRevisionProvider = NotifierProvider<RecordsRevision, int>(RecordsRevision.new);

final recordProvider = FutureProvider.autoDispose.family<Json, (String, int)>((ref, key) async {
  ref.watch(recordsRevisionProvider);
  return (await ref.watch(apiProvider).get('/records/${key.$1}/${key.$2}'))['data'] as Json;
});

List<Json> rowsOf(dynamic list) => ((list as List?) ?? const []).map((e) => (e as Map).cast<String, dynamic>()).toList();

/// A value as the server typed it: money, quantity, date or plain text.
String showValue(Fmt fmt, dynamic value, String? type) => switch (type) {
      'money' => fmt.money(toDouble(value)),
      'number' => fmt.qty(toDouble(value)),
      'percent' => '${plain(toDouble(value))}%',
      'date' => fmt.date(Fmt.parse(value)),
      'datetime' => fmt.dateTime(Fmt.parse(value)),
      _ => bidi('$value'),
    };

IconData recordIcon(String? name) => _icons[name] ?? Icons.article_outlined;

const _icons = <String, IconData>{
  'transfer': Icons.swap_horiz,
  'adjustment': Icons.remove_circle_outline,
  'expense': Icons.receipt_long_outlined,
  'brand': Icons.verified_outlined,
  'unit': Icons.straighten,
  'category': Icons.folder_outlined,
  'warranty': Icons.shield_outlined,
  'variation': Icons.tune,
  'price': Icons.sell_outlined,
  'people': Icons.people_outline,
  'person': Icons.person_outline,
  'tax': Icons.percent,
  'discount': Icons.local_offer_outlined,
  'service': Icons.room_service_outlined,
  'table': Icons.table_restaurant_outlined,
  'payment': Icons.add_card,
  'status': Icons.sync_alt,
  'return': Icons.undo,
  'order': Icons.assignment_outlined,
  'shipping': Icons.local_shipping_outlined,
  'department': Icons.account_tree_outlined,
  'badge': Icons.badge_outlined,
  'calendar': Icons.event_outlined,
  'clock': Icons.schedule,
  'leave': Icons.beach_access_outlined,
  'payroll': Icons.payments_outlined,
  'component': Icons.extension_outlined,
  'asset': Icons.domain_outlined,
  'factory': Icons.factory_outlined,
  'recipe': Icons.list_alt,
  'van': Icons.airport_shuttle_outlined,
  'route': Icons.route_outlined,
  'lead': Icons.campaign_outlined,
  'pipeline': Icons.view_kanban_outlined,
  'currency': Icons.currency_exchange,
  'journal': Icons.menu_book_outlined,
  'account': Icons.account_balance_outlined,
  'budget': Icons.savings_outlined,
  'kitchen': Icons.soup_kitchen_outlined,
  'document': Icons.description_outlined,
  'history': Icons.history,
  'approve': Icons.check_circle_outline,
  'reject': Icons.highlight_off,
  'print': Icons.print_outlined,
  'pdf': Icons.picture_as_pdf_outlined,
  'play': Icons.play_circle_outline,
  'done': Icons.task_alt,
  'add': Icons.add,
  'edit': Icons.edit_outlined,
  'delete': Icons.delete_outline,
  'open': Icons.open_in_new,
  'location': Icons.place_outlined,
  'report': Icons.insights_outlined,
  'subscription': Icons.autorenew,
};

Color toneColor(BuildContext context, String? tone) => switch (tone) {
      'success' => Brand.success,
      'danger' => Brand.danger,
      'warning' => Brand.warning,
      'info' => const Color(0xFF2F6FB0),
      _ => Theme.of(context).colorScheme.onSurfaceVariant,
    };

/// The status label a row or a detail page carries.
class ToneChip extends StatelessWidget {
  const ToneChip(this.status, {super.key});
  final Map status;

  @override
  Widget build(BuildContext context) {
    final color = toneColor(context, status['tone'] as String?);
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
      decoration: BoxDecoration(color: color.withValues(alpha: 0.12), borderRadius: BorderRadius.circular(20)),
      child: Text('${status['label']}', style: TextStyle(color: Brand.tone(context, color), fontSize: 12, fontWeight: FontWeight.w600)),
    );
  }
}
