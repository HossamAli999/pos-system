import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/providers.dart';
import '../../core/theme.dart';
import '../../core/widgets/common.dart';
import '../pos/pos_providers.dart';
import '../pos/pos_screen.dart';
import '../records/record_actions.dart';
import '../records/record_data.dart';
import '../records/record_form.dart';

final saleProvider = FutureProvider.autoDispose.family<Map<String, dynamic>, int>((ref, id) async {
  ref.watch(recordsRevisionProvider);
  final res = await ref.watch(apiProvider).get('/sells/$id');
  return res['data'] as Map<String, dynamic>;
});

/// One sale: lines, totals, payments; the invoice to print or share, and a payment.
class SaleScreen extends ConsumerWidget {
  const SaleScreen({super.key, required this.id});
  final int id;

  Future<void> _invoice(BuildContext context, WidgetRef ref) async {
    try {
      final res = await ref.read(apiProvider).get('/sells/$id/invoice');
      final url = Uri.parse('${(res['data'] as Map)['url']}');
      await launchUrl(url, mode: kIsWeb ? LaunchMode.platformDefault : LaunchMode.externalApplication);
    } catch (e) {
      if (context.mounted) showError(context, e);
    }
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final me = ref.watch(meProvider);
    final value = ref.watch(saleProvider(id));
    final manage = (value.value?['manage'] as Map?)?.cast<String, dynamic>() ?? const {};

    return Scaffold(
      appBar: AppBar(
        title: Text(value.value?['invoice_no'] as String? ?? context.tr('invoice')),
        actions: [
          IconButton(icon: const Icon(Icons.print_outlined), tooltip: context.tr('print_invoice'), onPressed: () => _invoice(context, ref)),
          if (manage['can_edit'] == true) IconButton(icon: const Icon(Icons.edit_outlined), tooltip: context.tr('edit'), onPressed: () => openRecordForm(context, 'sells', id: id)),
          if (manage['can_delete'] == true)
            IconButton(
              icon: const Icon(Icons.delete_outline),
              tooltip: context.tr('delete'),
              onPressed: () async {
                if (await deleteRecord(context, ref, 'sells', id) && context.mounted) context.pop();
              },
            ),
        ],
      ),
      body: AsyncBody(
        value: value,
        onRetry: () => ref.invalidate(saleProvider(id)),
        data: (s) {
          final lines = (s['lines'] as List).cast<Map>();
          final payments = (s['payments'] as List).cast<Map>();
          final due = toDouble(s['due']);
          return RefreshIndicator(
            onRefresh: () async => ref.invalidate(saleProvider(id)),
            child: ListView(padding: const EdgeInsets.all(12), children: [
              Section(
                child: Column(children: [
                  Row(children: [
                    Expanded(child: Text('${s['contact_name'] ?? ''}', style: Theme.of(context).textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w700))),
                    if (s['status'] == 'final') StatusChip('${s['payment_status']}') else StatusChip(s['is_quotation'] == true || s['sub_status'] == 'quotation' ? 'quotation' : 'draft'),
                  ]),
                  const SizedBox(height: 6),
                  InfoRow(context.tr('date'), fmt.dateTime(Fmt.parse(s['transaction_date']))),
                  InfoRow(context.tr('location'), '${s['location_name'] ?? ''}'),
                  if ((s['contact_mobile'] ?? '') != '') InfoRow(context.tr('mobile'), bidi('${s['contact_mobile']}')),
                ]),
              ),
              Section(
                title: context.tr('items'),
                child: Column(children: [
                  for (final l in lines)
                    Padding(
                      padding: const EdgeInsets.symmetric(vertical: 6),
                      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                        Expanded(
                          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                            Text('${l['name']}', style: const TextStyle(fontWeight: FontWeight.w600)),
                            Text('${fmt.qty(toDouble(l['quantity']))} × ${fmt.money(toDouble(l['unit_price_inc_tax']))}',
                                style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant)),
                          ]),
                        ),
                        Text(fmt.money(toDouble(l['quantity']) * toDouble(l['unit_price_inc_tax']))),
                      ]),
                    ),
                ]),
              ),
              Section(
                child: Column(children: [
                  InfoRow(context.tr('subtotal'), fmt.money(toDouble(s['total_before_tax']))),
                  if (toDouble(s['tax_amount']) > 0) InfoRow(context.tr('tax'), fmt.money(toDouble(s['tax_amount']))),
                  if (toDouble(s['discount_amount']) > 0)
                    InfoRow(context.tr('discount'), s['discount_type'] == 'percentage' ? '${plain(toDouble(s['discount_amount']))}%' : fmt.money(toDouble(s['discount_amount']))),
                  if (toDouble(s['shipping_charges']) > 0) InfoRow(context.tr('shipping'), fmt.money(toDouble(s['shipping_charges']))),
                  const Divider(),
                  InfoRow(context.tr('total'), fmt.money(toDouble(s['final_total'])), bold: true),
                  if (s['status'] == 'final') ...[
                    InfoRow(context.tr('paid'), fmt.money(toDouble(s['total_paid'])), valueColor: Brand.tone(context, Brand.success)),
                    if (due > 0) InfoRow(context.tr('due'), fmt.money(due), bold: true, valueColor: Brand.tone(context, Brand.danger)),
                  ],
                ]),
              ),
              if (payments.isNotEmpty)
                Section(
                  title: context.tr('payments'),
                  child: Column(children: [
                    for (final p in payments)
                      ListTile(
                        contentPadding: EdgeInsets.zero,
                        dense: true,
                        leading: Icon(p['is_return'] == true ? Icons.undo : Icons.payments_outlined),
                        title: Text('${const ['cash', 'card', 'cheque', 'bank_transfer', 'other'].contains(p['method']) ? context.tr('${p['method']}') : p['method']}  ${p['payment_ref_no'] ?? ''}'),
                        subtitle: Text(fmt.dateTime(Fmt.parse(p['paid_on']))),
                        trailing: Text(fmt.money(toDouble(p['amount'])), style: const TextStyle(fontWeight: FontWeight.w700)),
                      ),
                  ]),
                ),
              if (s['status'] == 'final' && due > 0 && me.can('sell.payments')) ...[
                const SizedBox(height: 8),
                FilledButton.icon(
                  icon: const Icon(Icons.add_card),
                  label: Text(context.tr('add_payment')),
                  onPressed: () => _addPayment(context, ref, s, due),
                ),
              ],
              const SizedBox(height: 10),
              RecordActions(module: 'sells', id: id, actions: rowsOf(manage['actions'])),
            ]),
          );
        },
      ),
    );
  }

  Future<void> _addPayment(BuildContext context, WidgetRef ref, Map<String, dynamic> sale, double due) async {
    final settings = await ref.read(posSettingsProvider(sale['location_id'] as int).future).catchError((_) => <String, dynamic>{});
    if (!context.mounted) return;
    final methods = ((settings['payment_methods'] as List?) ?? const [{'key': 'cash', 'label': 'Cash'}]).cast<Map>();
    var method = '${methods.first['key']}';
    final amount = TextEditingController(text: plain(due));
    final note = TextEditingController();
    final ok = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      builder: (c) => StatefulBuilder(
        builder: (c, set) => Padding(
          padding: EdgeInsets.fromLTRB(16, 16, 16, 16 + MediaQuery.of(c).viewInsets.bottom),
          child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            Text(context.tr('add_payment'), style: Theme.of(c).textTheme.titleLarge),
            const SizedBox(height: 12),
            TextField(controller: amount, keyboardType: const TextInputType.numberWithOptions(decimal: true), decoration: InputDecoration(labelText: context.tr('amount'))),
            const SizedBox(height: 10),
            DropdownButtonFormField<String>(
              initialValue: method,
              decoration: InputDecoration(labelText: context.tr('method')),
              items: [for (final m in methods) DropdownMenuItem(value: '${m['key']}', child: Text('${m['label']}'))],
              onChanged: (v) => set(() => method = v!),
            ),
            const SizedBox(height: 10),
            TextField(controller: note, decoration: InputDecoration(labelText: context.tr('note'))),
            const SizedBox(height: 16),
            FilledButton(onPressed: () => Navigator.pop(c, true), child: Text(context.tr('save'))),
          ]),
        ),
      ),
    );
    if (ok != true || !context.mounted) return;
    try {
      final m = methods.firstWhere((x) => x['key'] == method);
      await ref.read(apiProvider).post('/sells/$id/payments', {
        'amount': parseNumber(amount.text) ?? 0,
        'method': method,
        'account_id': m['account_id'],
        'note': note.text,
      });
      ref.invalidate(saleProvider(id));
      if (context.mounted) showDone(context, context.tr('saved'));
    } catch (e) {
      if (context.mounted) showError(context, e);
    }
  }
}
