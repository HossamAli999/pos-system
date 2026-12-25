import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/lookups.dart';
import '../../core/providers.dart';
import '../../core/theme.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/fields.dart';
import '../../core/widgets/record_list.dart';
import '../contacts/contact_picker.dart';
import '../pos/pos_screen.dart';
import 'item_picker.dart';
import 'purchase_return.dart';

class PurchasesScreen extends ConsumerStatefulWidget {
  const PurchasesScreen({super.key, this.addNow = false});
  final bool addNow;

  @override
  ConsumerState<PurchasesScreen> createState() => _PurchasesScreenState();
}

class _PurchasesScreenState extends ConsumerState<PurchasesScreen> {
  String? _status;

  @override
  Widget build(BuildContext context) {
    final fmt = ref.watch(fmtProvider);
    final me = ref.watch(meProvider);
    return RecordListScreen(
      title: context.tr('purchases'),
      path: '/purchases',
      searchHint: context.tr('search_purchases'),
      emptyIcon: Icons.shopping_cart_outlined,
      filters: {'status': _status},
      filterBar: SingleChildScrollView(
        scrollDirection: Axis.horizontal,
        padding: const EdgeInsets.symmetric(horizontal: 12),
        child: Row(children: [
          for (final s in ['received', 'pending', 'ordered'])
            Padding(
              padding: const EdgeInsetsDirectional.only(end: 6),
              child: FilterChip(label: Text(context.tr(s)), selected: _status == s, onSelected: (v) => setState(() => _status = v ? s : null)),
            ),
        ]),
      ),
      addLabel: context.tr('add_purchase'),
      addNow: widget.addNow,
      onAdd: me.can('purchase.create') ? (c) => openForm(c, const PurchaseForm()) : null,
      itemBuilder: (context, p, reload) => ListTile(
        title: Row(children: [
          Expanded(child: Text('${p['ref_no']}', style: const TextStyle(fontWeight: FontWeight.w700))),
          Text(fmt.money(toDouble(p['final_total'])), style: const TextStyle(fontWeight: FontWeight.w700)),
        ]),
        subtitle: Padding(
          padding: const EdgeInsets.only(top: 4),
          child: Row(children: [
            Expanded(child: Text('${p['contact_name'] ?? ''}  ·  ${fmt.date(Fmt.parse(p['transaction_date']))}', overflow: TextOverflow.ellipsis)),
            StatusChip('${p['status']}', label: context.tr('${p['status']}')),
            const SizedBox(width: 4),
            StatusChip('${p['payment_status']}'),
          ]),
        ),
        onTap: () async {
          await Navigator.of(context).push(MaterialPageRoute(builder: (_) => PurchaseScreen(id: p['id'] as int)));
          reload();
        },
      ),
    );
  }
}

final _purchaseProvider = FutureProvider.autoDispose.family<Map<String, dynamic>, int>((ref, id) async {
  return (await ref.watch(apiProvider).get('/purchases/$id'))['data'] as Map<String, dynamic>;
});

class PurchaseScreen extends ConsumerWidget {
  const PurchaseScreen({super.key, required this.id});
  final int id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final me = ref.watch(meProvider);
    final value = ref.watch(_purchaseProvider(id));
    return Scaffold(
      appBar: AppBar(
        title: Text('${value.value?['ref_no'] ?? context.tr('purchases')}'),
        actions: [if (value.hasValue) _PurchaseMenu(purchase: value.value!, onChanged: () => ref.invalidate(_purchaseProvider(id)))],
      ),
      body: AsyncBody(
        value: value,
        onRetry: () => ref.invalidate(_purchaseProvider(id)),
        data: (p) {
          final due = toDouble(p['due']);
          return ListView(padding: const EdgeInsets.all(12), children: [
            Section(
              child: Column(children: [
                Row(children: [
                  Expanded(child: Text('${p['contact_name'] ?? ''}', style: Theme.of(context).textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w700))),
                  StatusChip('${p['status']}', label: context.tr('${p['status']}')),
                ]),
                InfoRow(context.tr('date'), fmt.dateTime(Fmt.parse(p['transaction_date']))),
                InfoRow(context.tr('location'), '${p['location_name'] ?? ''}'),
              ]),
            ),
            Section(
              title: context.tr('items'),
              child: Column(children: [
                for (final l in (p['lines'] as List).cast<Map>())
                  InfoRow('${l['name']}\n${ltr('${fmt.qty(toDouble(l['quantity']))} ${l['unit'] ?? ''} × ${fmt.money(toDouble(l['purchase_price_inc_tax']))}')}'
                          '${toDouble(l['quantity_returned']) > 0 ? '\n${context.tr('returned')}: ${fmt.qty(toDouble(l['quantity_returned']))}' : ''}',
                      fmt.money(toDouble(l['quantity']) * toDouble(l['purchase_price_inc_tax']))),
              ]),
            ),
            Section(
              child: Column(children: [
                if (toDouble(p['discount_amount']) > 0)
                  InfoRow(context.tr('discount'), p['discount_type'] == 'percentage' ? '${plain(toDouble(p['discount_amount']))}%' : fmt.money(toDouble(p['discount_amount']))),
                if (toDouble(p['tax_amount']) > 0) InfoRow(context.tr('tax'), fmt.money(toDouble(p['tax_amount']))),
                if (toDouble(p['additional_expenses']) > 0) InfoRow(context.tr('additional_expenses'), fmt.money(toDouble(p['additional_expenses']))),
                if (toDouble(p['shipping_charges']) > 0) InfoRow(context.tr('shipping'), fmt.money(toDouble(p['shipping_charges']))),
                InfoRow(context.tr('total'), fmt.money(toDouble(p['final_total'])), bold: true),
                InfoRow(context.tr('paid'), fmt.money(toDouble(p['total_paid'])), valueColor: Brand.tone(context, Brand.success)),
                if (due > 0) InfoRow(context.tr('due'), fmt.money(due), bold: true, valueColor: Brand.tone(context, Brand.danger)),
              ]),
            ),
            if (p['return'] != null)
              Section(
                title: context.tr('purchase_return'),
                child: InfoRow('${p['return']['ref_no']}\n${fmt.date(Fmt.parse(p['return']['transaction_date']))}', fmt.money(toDouble(p['return']['final_total'])), bold: true),
              ),
            if ('${p['additional_notes'] ?? ''}'.isNotEmpty) Section(title: context.tr('note'), child: Text('${p['additional_notes']}')),
            if (due > 0 && me.can('purchase.payments'))
              FilledButton.icon(
                icon: const Icon(Icons.add_card),
                label: Text(context.tr('add_payment')),
                onPressed: () async {
                  final ok = await payDialog(context, ref, path: '/purchases/$id/payments', amount: due, locationId: p['location_id'] as int?);
                  if (ok) ref.invalidate(_purchaseProvider(id));
                },
              ),
          ]);
        },
      ),
    );
  }
}

/// Editing, returning and deleting a purchase, each when the user may.
class _PurchaseMenu extends ConsumerWidget {
  const _PurchaseMenu({required this.purchase, required this.onChanged});
  final Map<String, dynamic> purchase;
  final VoidCallback onChanged;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final p = purchase;
    if (p['can_edit'] != true && p['can_return'] != true && p['can_delete'] != true) return const SizedBox.shrink();
    return PopupMenuButton<String>(
      onSelected: (action) async {
        switch (action) {
          case 'edit':
            if (p['edit_blocked'] != null) {
              showError(context, '${p['edit_blocked']}');
            } else if (p['edit_in_portal'] == true) {
              await context.push('/portal?path=${Uri.encodeQueryComponent('/purchases/${p['id']}/edit')}');
              onChanged();
            } else if (await openForm(context, PurchaseForm(purchase: p)) == true) {
              onChanged();
            }
          case 'return':
            if (await openForm(context, PurchaseReturnForm(purchase: p)) == true) onChanged();
          case 'delete':
            if (!await confirm(context, context.tr('delete_purchase_confirm', {'ref': p['ref_no']}), yes: context.tr('delete'), danger: true)) return;
            try {
              await ref.read(apiProvider).delete('/purchases/${p['id']}');
              if (context.mounted) Navigator.of(context).pop();
            } catch (e) {
              if (context.mounted) showError(context, e);
            }
        }
      },
      itemBuilder: (_) => [
        for (final (key, icon, label, show) in [
          ('edit', Icons.edit_outlined, 'edit_purchase', p['can_edit'] == true),
          ('return', Icons.assignment_return_outlined, p['return'] == null ? 'return_goods' : 'edit_return', p['can_return'] == true),
          ('delete', Icons.delete_outline, 'delete_purchase', p['can_delete'] == true),
        ])
          if (show) PopupMenuItem(value: key, child: Row(children: [Icon(icon, size: 20), const SizedBox(width: 12), Text(context.tr(label))])),
      ],
    );
  }
}

/// Asks for an amount and a method and posts a payment; true when saved.
Future<bool> payDialog(BuildContext context, WidgetRef ref,
    {required String path, required double amount, int? locationId, Map<String, Object?> extra = const {}}) async {
  final lookups = await ref.read(lookupsProvider(locationId).future).catchError((_) => <String, dynamic>{});
  if (!context.mounted) return false;
  final methods = listOf(lookups, 'payment_methods');
  var method = methods.isEmpty ? 'cash' : '${methods.first['key']}';
  final amountCtl = TextEditingController(text: plain(amount));
  final note = TextEditingController();
  final ok = await showModalBottomSheet<bool>(
    context: context,
    isScrollControlled: true,
    builder: (c) => Padding(
      padding: EdgeInsets.fromLTRB(16, 16, 16, 16 + MediaQuery.of(c).viewInsets.bottom),
      child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Text(context.tr('add_payment'), style: Theme.of(c).textTheme.titleLarge),
        const SizedBox(height: 12),
        TextField(controller: amountCtl, keyboardType: const TextInputType.numberWithOptions(decimal: true), decoration: InputDecoration(labelText: context.tr('amount'))),
        const SizedBox(height: 10),
        MethodField(methods: methods, value: method, onChanged: (v) => method = v ?? method),
        const SizedBox(height: 10),
        TextField(controller: note, decoration: InputDecoration(labelText: context.tr('note'))),
        const SizedBox(height: 16),
        FilledButton(onPressed: () => Navigator.pop(c, true), child: Text(context.tr('save'))),
      ]),
    ),
  );
  if (ok != true || !context.mounted) return false;
  try {
    final m = methods.where((x) => x['key'] == method).firstOrNull;
    await ref.read(apiProvider).post(path, {
      ...extra,
      'amount': parseNumber(amountCtl.text) ?? 0,
      'method': method,
      'account_id': m?['account_id'],
      'note': note.text,
    });
    if (context.mounted) showDone(context, context.tr('saved'));
    return true;
  } catch (e) {
    if (context.mounted) showError(context, e);
    return false;
  }
}

class _Line {
  _Line(this.item)
      : id = null,
        price = item.purchasePrice;

  /// A line already on the purchase, with the price, unit and tax it was bought with.
  _Line.of(Map<String, dynamic> l)
      : id = l['id'] as int,
        item = StockItem(variationId: l['variation_id'] as int, name: '${l['name']}', unit: l['unit'] as String?, taxRate: toDouble(l['tax_rate'])),
        qty = toDouble(l['quantity']),
        price = toDouble(l['price_before_discount']),
        discount = toDouble(l['discount_percent']);

  final int? id;
  final StockItem item;
  double qty = 1;
  double price;
  double discount = 0;
  double get net => price * (1 - discount / 100);
  double get total => net * (1 + item.taxRate / 100) * qty;
}

/// A new purchase, or [purchase] to change: supplier, location, status, items, discount, shipping and a first payment.
class PurchaseForm extends ConsumerStatefulWidget {
  const PurchaseForm({super.key, this.purchase});
  final Map<String, dynamic>? purchase;

  @override
  ConsumerState<PurchaseForm> createState() => _PurchaseFormState();
}

class _PurchaseFormState extends ConsumerState<PurchaseForm> {
  late final _old = widget.purchase;
  late int? _location = _old?['location_id'] as int?;
  late Map<String, dynamic>? _supplier = _old == null ? null : {'id': _old['contact_id'], 'name': _old['contact_name']};
  late String _status = '${_old?['status'] ?? 'received'}';
  late final _lines = <_Line>[if (_old != null) for (final l in listOf(_old, 'lines')) _Line.of(l)];
  late final _discount = TextEditingController(text: plain(toDouble(_old?['discount_amount'])));
  late final _shipping = TextEditingController(text: plain(toDouble(_old?['shipping_charges'])));
  final _paid = TextEditingController(text: '0');
  late final _note = TextEditingController(text: '${_old?['additional_notes'] ?? ''}');
  late String _discountType = _old?['discount_type'] == 'percentage' ? 'percentage' : 'fixed';
  String? _method;
  bool _busy = false;

  double get _subtotal => _lines.fold(0, (s, l) => s + l.total);
  double get _orderDiscount {
    final d = parseNumber(_discount.text) ?? 0;
    return _discountType == 'percentage' ? _subtotal * d / 100 : d;
  }

  double get _orderTax => (_subtotal - _orderDiscount).clamp(0, double.infinity) * toDouble(_old?['tax_rate']) / 100;
  double get _expenses => toDouble(_old?['additional_expenses']);
  double get _total => (_subtotal - _orderDiscount + _orderTax + _expenses + (parseNumber(_shipping.text) ?? 0)).clamp(0, double.infinity).toDouble();

  Future<void> _save(List<Map<String, dynamic>> methods) async {
    if (_location == null || _supplier == null || _lines.isEmpty) {
      showError(context, context.tr('purchase_incomplete'));
      return;
    }
    setState(() => _busy = true);
    try {
      final m = methods.where((x) => x['key'] == (_method ?? 'cash')).firstOrNull;
      final body = {
        'contact_id': _supplier!['id'],
        'status': _status,
        'lines': [
          for (final l in _lines) {'id': ?l.id, 'variation_id': l.item.variationId, 'quantity': l.qty, 'purchase_price': l.price, 'discount_percent': l.discount},
        ],
        'discount_type': _discountType,
        'discount_amount': parseNumber(_discount.text) ?? 0,
        'shipping_charges': parseNumber(_shipping.text) ?? 0,
        'additional_notes': _note.text,
      };
      final api = ref.read(apiProvider);
      if (_old != null) {
        await api.put('/purchases/${_old['id']}', body);
      } else {
        await api.post('/purchases', {
          ...body,
          'location_id': _location,
          'payment': {'amount': parseNumber(_paid.text) ?? 0, 'method': _method ?? 'cash', 'account_id': m?['account_id']},
        });
      }
      if (mounted) Navigator.pop(context, true);
    } catch (e) {
      if (mounted) showError(context, e);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _editLine(_Line l) async {
    final qty = TextEditingController(text: plain(l.qty));
    final price = TextEditingController(text: plain(l.price));
    final disc = TextEditingController(text: plain(l.discount));
    final ok = await showDialog<bool>(
      context: context,
      builder: (c) => AlertDialog(
        title: Text(l.item.name),
        content: Column(mainAxisSize: MainAxisSize.min, children: [
          TextField(controller: qty, keyboardType: const TextInputType.numberWithOptions(decimal: true), decoration: InputDecoration(labelText: context.tr('qty'))),
          const SizedBox(height: 10),
          TextField(controller: price, keyboardType: const TextInputType.numberWithOptions(decimal: true), decoration: InputDecoration(labelText: context.tr('purchase_price'))),
          const SizedBox(height: 10),
          TextField(controller: disc, keyboardType: const TextInputType.numberWithOptions(decimal: true), decoration: InputDecoration(labelText: '${context.tr('discount')} %')),
        ]),
        actions: [
          TextButton(onPressed: () => Navigator.pop(c, false), child: Text(context.tr('cancel'))),
          FilledButton(onPressed: () => Navigator.pop(c, true), child: Text(context.tr('apply'))),
        ],
      ),
    );
    if (ok == true) {
      setState(() {
        l.qty = parseNumber(qty.text) ?? l.qty;
        l.price = parseNumber(price.text) ?? l.price;
        l.discount = (parseNumber(disc.text) ?? 0).clamp(0, 100).toDouble();
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final fmt = ref.watch(fmtProvider);
    _location ??= ref.watch(currentLocationProvider);
    final lookups = ref.watch(lookupsProvider(_location));
    final methods = lookups.hasValue ? listOf(lookups.value!, 'payment_methods') : <Map<String, dynamic>>[];

    return Scaffold(
      appBar: AppBar(title: Text(context.tr(_old == null ? 'add_purchase' : 'edit_purchase'))),
      body: ListView(padding: const EdgeInsets.all(12), children: [
        Card(
          child: ListTile(
            leading: const Icon(Icons.local_shipping_outlined),
            title: Text(_supplier == null ? context.tr('choose_supplier') : '${_supplier!['supplier_business_name'] ?? _supplier!['name']}'),
            subtitle: Text(context.tr('supplier')),
            trailing: const Icon(Icons.edit_outlined),
            onTap: () async {
              final c = await pickContact(context, type: 'supplier');
              if (c != null) setState(() => _supplier = c);
            },
          ),
        ),
        Section(
          child: Column(children: [
            // stock was received at its location, so that stays
            if (_old == null) ...[
              LocationField(value: _location, onChanged: (v) => setState(() {
                    _location = v;
                    _lines.clear();
                  })),
              const SizedBox(height: 10),
            ],
            SegmentedButton<String>(
              showSelectedIcon: false,
              segments: [for (final s in ['received', 'pending', 'ordered']) ButtonSegment(value: s, label: Text(context.tr(s)))],
              selected: {_status},
              onSelectionChanged: (v) => setState(() => _status = v.first),
            ),
          ]),
        ),
        Section(
          title: context.tr('items'),
          trailing: TextButton.icon(
            icon: const Icon(Icons.add, size: 18),
            label: Text(context.tr('add_item')),
            onPressed: _location == null
                ? null
                : () async {
                    final it = await pickItem(context, locationId: _location!);
                    if (it != null) setState(() => _lines.add(_Line(it)));
                  },
          ),
          child: _lines.isEmpty
              ? Padding(padding: const EdgeInsets.all(8), child: Text(context.tr('no_items_yet')))
              : Column(children: [
                  for (final l in _lines)
                    ListTile(
                      contentPadding: EdgeInsets.zero,
                      title: Text(l.item.name),
                      subtitle: Text('${ltr('${fmt.qty(l.qty)} ${l.item.unit ?? ''} × ${fmt.money(l.price)}${l.discount > 0 ? '  −${plain(l.discount)}%' : ''}')}'
                          '${l.item.taxRate > 0 ? '  +${plain(l.item.taxRate)}% ${context.tr('tax')}' : ''}'),
                      trailing: Row(mainAxisSize: MainAxisSize.min, children: [
                        Text(fmt.money(l.total), style: const TextStyle(fontWeight: FontWeight.w700)),
                        IconButton(icon: const Icon(Icons.close), onPressed: () => setState(() => _lines.remove(l))),
                      ]),
                      onTap: () => _editLine(l),
                    ),
                ]),
        ),
        Section(
          child: Column(children: [
            Row(children: [
              Expanded(
                child: TextField(
                  controller: _discount,
                  keyboardType: const TextInputType.numberWithOptions(decimal: true),
                  decoration: InputDecoration(labelText: context.tr('order_discount')),
                  onChanged: (_) => setState(() {}),
                ),
              ),
              const SizedBox(width: 8),
              SegmentedButton<String>(
                showSelectedIcon: false,
                segments: const [ButtonSegment(value: 'fixed', label: Text('#')), ButtonSegment(value: 'percentage', label: Text('%'))],
                selected: {_discountType},
                onSelectionChanged: (v) => setState(() => _discountType = v.first),
              ),
            ]),
            const SizedBox(height: 10),
            TextField(
              controller: _shipping,
              keyboardType: const TextInputType.numberWithOptions(decimal: true),
              decoration: InputDecoration(labelText: context.tr('shipping')),
              onChanged: (_) => setState(() {}),
            ),
            const SizedBox(height: 8),
            InfoRow(context.tr('subtotal'), fmt.money(_subtotal)),
            if (_orderTax > 0) InfoRow(context.tr('tax'), fmt.money(_orderTax)),
            if (_expenses > 0) InfoRow(context.tr('additional_expenses'), fmt.money(_expenses)),
            InfoRow(context.tr('total'), fmt.money(_total), bold: true),
          ]),
        ),
        if (_old == null) Section(
          title: context.tr('payments'),
          child: Column(children: [
            Row(children: [
              Expanded(child: MethodField(methods: methods, value: _method, onChanged: (v) => setState(() => _method = v))),
              const SizedBox(width: 8),
              Expanded(
                child: TextField(
                  controller: _paid,
                  keyboardType: const TextInputType.numberWithOptions(decimal: true),
                  decoration: InputDecoration(labelText: context.tr('amount_paid')),
                ),
              ),
            ]),
            Align(
              alignment: AlignmentDirectional.centerEnd,
              child: TextButton(onPressed: () => setState(() => _paid.text = plain(_total)), child: Text(context.tr('pay_all'))),
            ),
          ]),
        ),
        Section(child: TextField(controller: _note, maxLines: 2, decoration: InputDecoration(labelText: context.tr('note')))),
        const SizedBox(height: 8),
        FilledButton(
          style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
          onPressed: _busy ? null : () => _save(methods),
          child: Text('${context.tr('save')}  ${fmt.money(_total)}'),
        ),
      ]),
    );
  }
}
