import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/providers.dart';
import '../../core/theme.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/motion_art.dart';
import '../contacts/contact_picker.dart';
import 'cart.dart';
import 'pos_providers.dart';
import 'pos_screen.dart';

class _Payment {
  _Payment(this.method, this.amount, this.accountId);
  String method;
  double amount;
  int? accountId;
  late final controller = TextEditingController(text: plain(amount));
}

/// The cart, the customer, discounts and payments; then a final sale, a
/// draft or a quotation.
class CheckoutScreen extends ConsumerStatefulWidget {
  const CheckoutScreen({super.key, required this.locationId});
  final int locationId;

  @override
  ConsumerState<CheckoutScreen> createState() => _CheckoutScreenState();
}

class _CheckoutScreenState extends ConsumerState<CheckoutScreen> {
  final _payments = <_Payment>[];
  bool _busy = false;
  bool _paymentsTouched = false;

  void _ensurePayments(Map<String, dynamic> settings, double total) {
    final methods = (settings['payment_methods'] as List).cast<Map>();
    if (methods.isEmpty) return;
    if (_payments.isEmpty) {
      final cash = methods.firstWhere((m) => m['key'] == 'cash', orElse: () => methods.first);
      _payments.add(_Payment('${cash['key']}', total, cash['account_id'] as int?));
    } else if (!_paymentsTouched && _payments.length == 1) {
      // follow the total until the cashier types an amount
      _payments.first.amount = total;
      _payments.first.controller.text = plain(total);
    }
  }

  Future<void> _submit(String status, Map<String, dynamic> settings) async {
    final cart = ref.read(cartProvider);
    final contactId = cart.contactId ?? (settings['walk_in_customer'] as Map?)?['id'];
    if (contactId == null) {
      showError(context, context.tr('choose_customer'));
      return;
    }
    setState(() => _busy = true);
    try {
      final res = await ref.read(apiProvider).post('/pos/sales', {
        'location_id': widget.locationId,
        'contact_id': contactId,
        'status': status,
        'lines': cart.lines.map((l) => l.toJson()).toList(),
        'discount_type': cart.discountType,
        'discount_amount': cart.discount,
        'shipping_charges': cart.shipping,
        'sale_note': cart.note,
        if (status == 'final')
          'payments': _payments.where((p) => p.amount > 0).map((p) => {'method': p.method, 'amount': p.amount, 'account_id': p.accountId}).toList(),
      });
      if (!mounted) return;
      final data = res['data'] as Map<String, dynamic>;
      ref.read(cartProvider.notifier).clear();
      ref.invalidate(registerProvider);
      await _done(res['message'] as String?, data);
    } catch (e) {
      if (mounted) showError(context, e);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _done(String? message, Map<String, dynamic> data) async {
    final fmt = ref.read(fmtProvider);
    final change = toDouble(data['change_return']);
    final id = data['id'] as int?;
    final router = GoRouter.of(context);
    final nav = Navigator.of(context);
    await showDialog<void>(
      context: context,
      barrierDismissible: false,
      builder: (c) => AlertDialog(
        icon: const LottieOnce('success', width: 120, height: 120),
        title: Text(message ?? context.tr('sale_done')),
        content: Column(mainAxisSize: MainAxisSize.min, children: [
          InfoRow(context.tr('total'), fmt.money(toDouble(data['final_total'])), bold: true),
          if (change > 0) InfoRow(context.tr('change_return'), fmt.money(change), bold: true, valueColor: Brand.brand600),
        ]),
        actions: [
          if (id != null)
            TextButton(
              onPressed: () {
                Navigator.pop(c);
                nav.pop();
                router.push('/sales/$id');
              },
              child: Text(context.tr('invoice')),
            ),
          FilledButton(
            onPressed: () {
              Navigator.pop(c);
              nav.pop();
            },
            child: Text(context.tr('new_sale_again')),
          ),
        ],
      ),
    );
  }

  Future<void> _editLine(CartLine line, Map<String, dynamic> settings) async {
    final price = TextEditingController(text: plain(line.price));
    final discount = TextEditingController(text: plain(line.discount));
    var type = line.discountType;
    final canPrice = settings['can_edit_price'] == true;
    final canDiscount = settings['can_edit_discount'] == true;
    final ok = await showDialog<bool>(
      context: context,
      builder: (c) => StatefulBuilder(
        builder: (c, set) => AlertDialog(
          title: Text(line.product.name),
          content: Column(mainAxisSize: MainAxisSize.min, children: [
            TextField(
              controller: price,
              enabled: canPrice,
              keyboardType: const TextInputType.numberWithOptions(decimal: true),
              decoration: InputDecoration(labelText: context.tr('price')),
            ),
            const SizedBox(height: 12),
            Row(children: [
              Expanded(
                child: TextField(
                  controller: discount,
                  enabled: canDiscount,
                  keyboardType: const TextInputType.numberWithOptions(decimal: true),
                  decoration: InputDecoration(labelText: context.tr('discount')),
                ),
              ),
              const SizedBox(width: 8),
              SegmentedButton<String>(
                showSelectedIcon: false,
                segments: const [ButtonSegment(value: 'fixed', label: Text('#')), ButtonSegment(value: 'percentage', label: Text('%'))],
                selected: {type},
                onSelectionChanged: canDiscount ? (v) => set(() => type = v.first) : null,
              ),
            ]),
          ]),
          actions: [
            TextButton(onPressed: () => Navigator.pop(c, false), child: Text(context.tr('cancel'))),
            FilledButton(onPressed: () => Navigator.pop(c, true), child: Text(context.tr('apply'))),
          ],
        ),
      ),
    );
    if (ok == true) {
      ref.read(cartProvider.notifier).update(line,
          price: canPrice ? parseNumber(price.text) ?? line.price : null,
          discountType: canDiscount ? type : null,
          discount: canDiscount ? parseNumber(discount.text) ?? 0 : null);
    }
  }

  Future<void> _editOrder(Cart cart, Map<String, dynamic> settings) async {
    final discount = TextEditingController(text: plain(cart.discount));
    final shipping = TextEditingController(text: plain(cart.shipping));
    final note = TextEditingController(text: cart.note);
    var type = cart.discountType;
    final canDiscount = settings['can_edit_discount'] == true;
    final ok = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      builder: (c) => StatefulBuilder(
        builder: (c, set) => Padding(
          padding: EdgeInsets.fromLTRB(16, 16, 16, 16 + MediaQuery.of(c).viewInsets.bottom),
          child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            if (canDiscount)
              Row(children: [
                Expanded(
                  child: TextField(
                    controller: discount,
                    keyboardType: const TextInputType.numberWithOptions(decimal: true),
                    decoration: InputDecoration(labelText: context.tr('order_discount')),
                  ),
                ),
                const SizedBox(width: 8),
                SegmentedButton<String>(
                  showSelectedIcon: false,
                  segments: const [ButtonSegment(value: 'fixed', label: Text('#')), ButtonSegment(value: 'percentage', label: Text('%'))],
                  selected: {type},
                  onSelectionChanged: (v) => set(() => type = v.first),
                ),
              ]),
            const SizedBox(height: 12),
            TextField(
              controller: shipping,
              keyboardType: const TextInputType.numberWithOptions(decimal: true),
              decoration: InputDecoration(labelText: context.tr('shipping')),
            ),
            const SizedBox(height: 12),
            TextField(controller: note, maxLines: 2, decoration: InputDecoration(labelText: context.tr('note'))),
            const SizedBox(height: 16),
            FilledButton(onPressed: () => Navigator.pop(c, true), child: Text(context.tr('apply'))),
          ]),
        ),
      ),
    );
    if (ok == true) {
      ref.read(cartProvider.notifier).setOrder(
            discountType: canDiscount ? type : null,
            discount: canDiscount ? parseNumber(discount.text) ?? 0 : null,
            shipping: parseNumber(shipping.text) ?? 0,
            note: note.text,
          );
    }
  }

  @override
  Widget build(BuildContext context) {
    final fmt = ref.watch(fmtProvider);
    final cart = ref.watch(cartProvider);
    final settingsValue = ref.watch(posSettingsProvider(widget.locationId));

    return Scaffold(
      appBar: AppBar(title: Text(context.tr('checkout'))),
      body: AsyncBody(
        value: settingsValue,
        onRetry: () => ref.invalidate(posSettingsProvider(widget.locationId)),
        data: (settings) {
          if (cart.lines.isEmpty) return EmptyState(icon: Icons.shopping_cart_outlined, message: context.tr('cart_empty'));
          _ensurePayments(settings, cart.total);
          final methods = (settings['payment_methods'] as List).cast<Map>();
          final paid = _payments.fold<double>(0, (s, p) => s + p.amount);
          final change = paid - cart.total;
          final walkIn = (settings['walk_in_customer'] as Map?)?['name'] ?? context.tr('walk_in');

          return ListView(padding: const EdgeInsets.fromLTRB(12, 8, 12, 24), children: [
            Card(
              margin: const EdgeInsets.only(bottom: 12),
              child: ListTile(
                leading: const Icon(Icons.person_outline),
                title: Text(cart.contactName ?? '$walkIn'),
                subtitle: Text(context.tr('customer')),
                trailing: const Icon(Icons.edit_outlined),
                onTap: () async {
                  final c = await pickContact(context);
                  if (c != null) ref.read(cartProvider.notifier).setCustomer(c['id'] as int, '${c['name'] ?? c['supplier_business_name']}');
                },
              ),
            ),
            Section(
              title: '${context.tr('items')} (${fmt.qty(cart.itemCount)})',
              padding: const EdgeInsets.fromLTRB(16, 12, 16, 8),
              child: Column(children: [
                for (final l in cart.lines)
                  ListTile(
                    contentPadding: EdgeInsets.zero,
                    title: Text(l.product.name, maxLines: 2, overflow: TextOverflow.ellipsis),
                    subtitle: Text(
                      '${fmt.money(l.price)} × ${fmt.qty(l.quantity)}${l.discount > 0 ? '  −${l.discountType == 'percentage' ? '${plain(l.discount)}%' : fmt.money(l.discount)}' : ''}  =  ${fmt.money(l.total)}',
                    ),
                    onTap: () => _editLine(l, settings),
                    trailing: Row(mainAxisSize: MainAxisSize.min, children: [
                      IconButton(
                        icon: const Icon(Icons.remove_circle_outline),
                        onPressed: () => ref.read(cartProvider.notifier).setQty(l, l.quantity - 1),
                      ),
                      InkWell(
                        onTap: () async {
                          final v = await _askNumber(context, context.tr('qty'), l.quantity);
                          if (v != null) ref.read(cartProvider.notifier).setQty(l, v);
                        },
                        child: Padding(
                          padding: const EdgeInsets.symmetric(horizontal: 4),
                          child: Text(fmt.qty(l.quantity), style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 16)),
                        ),
                      ),
                      IconButton(
                        icon: const Icon(Icons.add_circle_outline),
                        onPressed: () => ref.read(cartProvider.notifier).setQty(l, l.quantity + 1),
                      ),
                    ]),
                  ),
              ]),
            ),
            Section(
              child: Column(children: [
                InfoRow(context.tr('subtotal'), fmt.money(cart.subtotal)),
                InkWell(
                  onTap: () => _editOrder(cart, settings),
                  child: Column(children: [
                    InfoRow('${context.tr('discount')} ✎', '− ${fmt.money(cart.orderDiscount)}'),
                    InfoRow('${context.tr('shipping')} ✎', fmt.money(cart.shipping)),
                  ]),
                ),
                const Divider(),
                InfoRow(context.tr('total'), fmt.money(cart.total), bold: true),
              ]),
            ),
            Section(
              title: context.tr('payments'),
              trailing: TextButton.icon(
                icon: const Icon(Icons.add, size: 18),
                label: Text(context.tr('add_method')),
                onPressed: methods.isEmpty
                    ? null
                    : () => setState(() {
                          _paymentsTouched = true;
                          final rest = (cart.total - paid).clamp(0, double.infinity).toDouble();
                          _payments.add(_Payment('${methods.first['key']}', rest, methods.first['account_id'] as int?));
                        }),
              ),
              child: Column(children: [
                for (final p in _payments)
                  Padding(
                    padding: const EdgeInsets.only(bottom: 8),
                    child: Row(children: [
                      Expanded(
                        flex: 5,
                        child: DropdownButtonFormField<String>(
                          initialValue: p.method,
                          isExpanded: true,
                          decoration: InputDecoration(labelText: context.tr('method')),
                          items: [for (final m in methods) DropdownMenuItem(value: '${m['key']}', child: Text('${m['label']}'))],
                          onChanged: (v) => setState(() {
                            p.method = v!;
                            p.accountId = methods.firstWhere((m) => m['key'] == v)['account_id'] as int?;
                          }),
                        ),
                      ),
                      const SizedBox(width: 8),
                      Expanded(
                        flex: 4,
                        child: TextField(
                          controller: p.controller,
                          keyboardType: const TextInputType.numberWithOptions(decimal: true),
                          decoration: InputDecoration(labelText: context.tr('amount')),
                          onChanged: (v) => setState(() {
                            _paymentsTouched = true;
                            p.amount = parseNumber(v) ?? 0;
                          }),
                        ),
                      ),
                      if (_payments.length > 1)
                        IconButton(icon: const Icon(Icons.close), onPressed: () => setState(() => _payments.remove(p))),
                    ]),
                  ),
                if (change > 0.0001) InfoRow(context.tr('change_return'), fmt.money(change), bold: true, valueColor: Brand.brand600),
                if (change < -0.0001) InfoRow(context.tr('due'), fmt.money(-change), bold: true, valueColor: Brand.tone(context, Brand.danger)),
              ]),
            ),
            const SizedBox(height: 8),
            FilledButton.icon(
              style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(54)),
              icon: _busy ? const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white)) : const Icon(Icons.check),
              label: Text('${context.tr('pay')}  ${fmt.money(cart.total)}'),
              onPressed: _busy ? null : () => _submit('final', settings),
            ),
            const SizedBox(height: 8),
            Row(children: [
              Expanded(child: OutlinedButton(onPressed: _busy ? null : () => _submit('draft', settings), child: Text(context.tr('save_draft')))),
              const SizedBox(width: 8),
              Expanded(child: OutlinedButton(onPressed: _busy ? null : () => _submit('quotation', settings), child: Text(context.tr('save_quotation')))),
            ]),
          ]);
        },
      ),
    );
  }
}

Future<double?> _askNumber(BuildContext context, String label, double value) async {
  final c = TextEditingController(text: plain(value));
  final ok = await showDialog<bool>(
    context: context,
    builder: (d) => AlertDialog(
      content: TextField(
        controller: c,
        autofocus: true,
        keyboardType: const TextInputType.numberWithOptions(decimal: true),
        decoration: InputDecoration(labelText: label),
      ),
      actions: [
        TextButton(onPressed: () => Navigator.pop(d, false), child: Text(context.tr('cancel'))),
        FilledButton(onPressed: () => Navigator.pop(d, true), child: Text(context.tr('apply'))),
      ],
    ),
  );
  return ok == true ? parseNumber(c.text) : null;
}
