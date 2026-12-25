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
import '../../core/widgets/paged_list.dart';
import '../../core/widgets/record_list.dart';
import '../inventory/purchases_screen.dart';
import 'contact_form.dart';

final contactProvider = FutureProvider.autoDispose.family<Map<String, dynamic>, int>((ref, id) async {
  final res = await ref.watch(apiProvider).get('/contacts/$id');
  return res['data'] as Map<String, dynamic>;
});

/// A contact: details, what they owe or are owed, their sales or purchases,
/// and the way to their ledger.
class ContactScreen extends ConsumerWidget {
  const ContactScreen({super.key, required this.id});
  final int id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final api = ref.watch(apiProvider);
    final value = ref.watch(contactProvider(id));
    final me = ref.watch(meProvider);

    return Scaffold(
      appBar: AppBar(
        title: Text('${value.value?['name'] ?? value.value?['supplier_business_name'] ?? ''}'),
        actions: [
          IconButton(
            icon: const Icon(Icons.menu_book_outlined),
            tooltip: context.tr('ledger'),
            onPressed: () => context.push('/contact/$id/ledger'),
          ),
          if (value.value?['can_edit'] == true)
            IconButton(
              icon: const Icon(Icons.edit_outlined),
              tooltip: context.tr('edit_contact'),
              onPressed: () async {
                if (await openForm(context, ContactForm(type: '${value.value!['type']}', contact: value.value)) == true) ref.invalidate(contactProvider(id));
              },
            ),
        ],
      ),
      body: AsyncBody(
        value: value,
        onRetry: () => ref.invalidate(contactProvider(id)),
        data: (c) {
          final isCustomer = c['type'] != 'supplier';
          final isSupplier = c['type'] != 'customer';
          final mobile = '${c['mobile'] ?? ''}';
          return NestedScrollView(
            headerSliverBuilder: (context, _) => [
              SliverToBoxAdapter(
                child: Padding(
                  padding: const EdgeInsets.all(12),
                  child: Column(children: [
                    Section(
                      child: Column(children: [
                        if (mobile.isNotEmpty)
                          Row(children: [
                            Expanded(child: InfoRow(context.tr('mobile'), bidi(mobile))),
                            IconButton(icon: const Icon(Icons.call_outlined, color: Brand.brand600), onPressed: () => launchUrl(Uri.parse('tel:$mobile'))),
                          ]),
                        if ((c['email'] ?? '') != '') InfoRow(context.tr('email'), '${c['email']}'),
                        if ((c['contact_id'] ?? '') != '') InfoRow(context.tr('contact_code'), '${c['contact_id']}'),
                        if (c['credit_limit'] != null) InfoRow(context.tr('credit_limit'), fmt.money(toDouble(c['credit_limit']))),
                        if ((c['tax_number'] ?? '') != '') InfoRow(context.tr('tax_number'), '${c['tax_number']}'),
                        if ((c['address_line_1'] ?? '') != '' || (c['city'] ?? '') != '')
                          InfoRow(context.tr('address'), [c['address_line_1'], c['city']].where((e) => (e ?? '') != '').join('، ')),
                      ]),
                    ),
                    Section(
                      child: Column(children: [
                        if (isCustomer) ...[
                          InfoRow(context.tr('total_sales'), fmt.money(toDouble(c['total_invoice']))),
                          InfoRow(context.tr('paid'), fmt.money(toDouble(c['invoice_received']))),
                          InfoRow(context.tr('sell_due'), fmt.money(toDouble(c['sell_due'])), bold: true,
                              valueColor: toDouble(c['sell_due']) > 0 ? Brand.tone(context, Brand.danger) : null),
                        ],
                        if (isSupplier) ...[
                          InfoRow(context.tr('total_purchases'), fmt.money(toDouble(c['total_purchase']))),
                          InfoRow(context.tr('purchase_due'), fmt.money(toDouble(c['purchase_due'])), bold: true,
                              valueColor: toDouble(c['purchase_due']) > 0 ? Brand.tone(context, Brand.danger) : null),
                        ],
                        if (toDouble(c['opening_balance_due']) != 0) InfoRow(context.tr('opening_balance'), fmt.money(toDouble(c['opening_balance_due']))),
                        if (toDouble(c['balance']) != 0) InfoRow(context.tr('advance_balance'), fmt.money(toDouble(c['balance']))),
                      ]),
                    ),
                    Wrap(spacing: 8, children: [
                      for (final (type, due, perm) in [
                        if (isCustomer) ('sell', toDouble(c['sell_due']) + (isSupplier ? 0 : toDouble(c['opening_balance_due'])), 'sell.payments'),
                        if (isSupplier) ('purchase', toDouble(c['purchase_due']) + (isCustomer ? 0 : toDouble(c['opening_balance_due'])), 'purchase.payments'),
                      ])
                        if (due > 0 && me.can(perm))
                          FilledButton.tonalIcon(
                            icon: const Icon(Icons.payments_outlined),
                            label: Text(context.tr(type == 'sell' ? 'receive_payment' : 'pay_supplier')),
                            onPressed: () async {
                              final ok = await payDialog(context, ref,
                                  path: '/contacts/$id/pay-due', amount: due, extra: {'due_payment_type': type});
                              if (ok) ref.invalidate(contactProvider(id));
                            },
                          ),
                    ]),
                    if (isCustomer || me.canAny(['purchase.view', 'purchase.create', 'view_own_purchase']))
                      Padding(
                        padding: const EdgeInsets.only(top: 8),
                        child: Align(alignment: AlignmentDirectional.centerStart, child: Text(context.tr(isCustomer ? 'sales' : 'purchases'), style: Theme.of(context).textTheme.titleMedium)),
                      ),
                  ]),
                ),
              ),
            ],
            body: isCustomer
                ? PagedList<Map<String, dynamic>>(
                    fetch: (page) async => PageResult.fromJson(await api.get('/sells', query: {'contact_id': id, 'page': page}), (j) => j),
                    empty: EmptyState(icon: Icons.receipt_long_outlined, message: context.tr('no_results')),
                    itemBuilder: (context, s) => ListTile(
                      title: Text('${s['invoice_no']}'),
                      subtitle: Text(fmt.dateTime(Fmt.parse(s['transaction_date']))),
                      trailing: Row(mainAxisSize: MainAxisSize.min, children: [
                        Text(fmt.money(toDouble(s['final_total']))),
                        const SizedBox(width: 8),
                        if (s['status'] == 'final') StatusChip('${s['payment_status']}'),
                      ]),
                      onTap: () => context.push('/sales/${s['id']}'),
                    ),
                  )
                : !me.canAny(['purchase.view', 'purchase.create', 'view_own_purchase'])
                ? const SizedBox.shrink()
                : PagedList<Map<String, dynamic>>(
                    fetch: (page) async => PageResult.fromJson(await api.get('/purchases', query: {'contact_id': id, 'page': page}), (j) => j),
                    empty: EmptyState(icon: Icons.shopping_cart_outlined, message: context.tr('no_results')),
                    itemBuilder: (context, p) => ListTile(
                      title: Text('${p['ref_no']}'),
                      subtitle: Text(fmt.dateTime(Fmt.parse(p['transaction_date']))),
                      trailing: TileEnd(children: [Text(fmt.money(toDouble(p['final_total']))), const SizedBox(height: 4), StatusChip('${p['payment_status']}')]),
                      onTap: () => context.push('/purchases/${p['id']}'),
                    ),
                  ),
          );
        },
      ),
    );
  }
}
