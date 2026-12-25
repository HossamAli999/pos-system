import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/lookups.dart';
import '../../core/providers.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/fields.dart';
import '../pos/pos_screen.dart';

/// How much of each line has gone back to the supplier. Opening it again
/// shows what was returned, to change it.
class PurchaseReturnForm extends ConsumerStatefulWidget {
  const PurchaseReturnForm({super.key, required this.purchase});
  final Map<String, dynamic> purchase;

  @override
  ConsumerState<PurchaseReturnForm> createState() => _PurchaseReturnFormState();
}

class _PurchaseReturnFormState extends ConsumerState<PurchaseReturnForm> {
  late final _lines = listOf(widget.purchase, 'lines');
  late final _qty = {for (final l in _lines) l['id'] as int: TextEditingController(text: plain(toDouble(l['quantity_returned'])))};
  bool _busy = false;

  @override
  void dispose() {
    for (final c in _qty.values) {
      c.dispose();
    }
    super.dispose();
  }

  double _of(Map<String, dynamic> l) => parseNumber(_qty[l['id']]!.text) ?? 0;

  void _set(Map<String, dynamic> l, double v) => setState(() => _qty[l['id']]!.text = plain(v.clamp(0, toDouble(l['returnable'])).toDouble()));

  bool _tooMany(Map<String, dynamic> l) => _of(l) < 0 || _of(l) > toDouble(l['returnable']) + 0.0001;

  Future<void> _save() async {
    if (_lines.any(_tooMany)) {
      showError(context, context.tr('return_too_many'));
      return;
    }
    setState(() => _busy = true);
    try {
      await ref.read(apiProvider).post('/purchases/${widget.purchase['id']}/return', {
        'lines': [for (final l in _lines) {'id': l['id'], 'quantity': _of(l)}],
      });
      if (mounted) Navigator.pop(context, true);
    } catch (e) {
      if (mounted) showError(context, e);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final fmt = ref.watch(fmtProvider);
    final goods = _lines.fold<double>(0, (s, l) => s + _of(l) * toDouble(l['purchase_price_inc_tax']));
    final tax = goods * toDouble(widget.purchase['tax_rate']) / 100;
    final muted = Theme.of(context).colorScheme.onSurfaceVariant;
    return Scaffold(
      appBar: AppBar(title: Text(context.tr(widget.purchase['return'] == null ? 'return_goods' : 'edit_return'))),
      body: ListView(padding: const EdgeInsets.all(12), children: [
        for (final l in _lines)
          Section(
            child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
              Text('${l['name']}', style: const TextStyle(fontWeight: FontWeight.w700)),
              const SizedBox(height: 2),
              Text(
                '${context.tr('bought')}: ${ltr('${fmt.qty(toDouble(l['quantity']))} ${l['unit'] ?? ''} × ${fmt.money(toDouble(l['purchase_price_inc_tax']))}')}\n'
                '${context.tr('can_return')}: ${fmt.qty(toDouble(l['returnable']))}',
                style: TextStyle(color: muted, height: 1.5),
              ),
              const SizedBox(height: 10),
              Row(children: [
                IconButton.outlined(icon: const Icon(Icons.remove), tooltip: context.tr('less'), onPressed: _of(l) <= 0 ? null : () => _set(l, _of(l) - 1)),
                const SizedBox(width: 8),
                Expanded(
                  child: TextField(
                    controller: _qty[l['id']],
                    textAlign: TextAlign.center,
                    keyboardType: const TextInputType.numberWithOptions(decimal: true),
                    decoration: InputDecoration(labelText: context.tr('returned'), errorText: _tooMany(l) ? context.tr('return_too_many') : null),
                    onChanged: (_) => setState(() {}),
                  ),
                ),
                const SizedBox(width: 8),
                IconButton.outlined(
                    icon: const Icon(Icons.add), tooltip: context.tr('more'), onPressed: _of(l) >= toDouble(l['returnable']) ? null : () => _set(l, _of(l) + 1)),
              ]),
            ]),
          ),
        Section(
          child: Column(children: [
            if (tax > 0) InfoRow(context.tr('tax'), fmt.money(tax)),
            InfoRow(context.tr('return_total'), fmt.money(goods + tax), bold: true),
          ]),
        ),
        SaveButton(busy: _busy, onPressed: _save),
      ]),
    );
  }
}
