import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/providers.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/record_list.dart';
import '../pos/pos_screen.dart';
import 'item_picker.dart';

class TransfersScreen extends ConsumerWidget {
  const TransfersScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final me = ref.watch(meProvider);
    return RecordListScreen(
      title: context.tr('stock_transfers'),
      path: '/stock-transfers',
      emptyIcon: Icons.swap_horiz,
      addLabel: context.tr('add_transfer'),
      onAdd: me.can('purchase.create') && me.locations.length > 1 ? (c) => openForm(c, const StockForm(transfer: true)) : null,
      itemBuilder: (context, t, _) => ListTile(
        leading: const CircleAvatar(child: Icon(Icons.swap_horiz)),
        title: Text('${t['ref_no']}', style: const TextStyle(fontWeight: FontWeight.w700)),
        subtitle: Text('${t['from_location']}  ←  ${t['to_location']}\n${fmt.date(Fmt.parse(t['transaction_date']))}'),
        isThreeLine: true,
        trailing: Column(mainAxisAlignment: MainAxisAlignment.center, crossAxisAlignment: CrossAxisAlignment.end, children: [
          Text(fmt.money(toDouble(t['final_total'])), style: const TextStyle(fontWeight: FontWeight.w700)),
          const SizedBox(height: 4),
          StatusChip('${t['status']}', label: context.tr('${t['status']}')),
        ]),
      ),
    );
  }
}

class AdjustmentsScreen extends ConsumerWidget {
  const AdjustmentsScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final me = ref.watch(meProvider);
    return RecordListScreen(
      title: context.tr('stock_adjustments'),
      path: '/stock-adjustments',
      emptyIcon: Icons.inventory_outlined,
      addLabel: context.tr('add_adjustment'),
      onAdd: me.can('purchase.create') ? (c) => openForm(c, const StockForm(transfer: false)) : null,
      itemBuilder: (context, t, _) => ListTile(
        leading: const CircleAvatar(child: Icon(Icons.remove_circle_outline)),
        title: Text('${t['ref_no']}', style: const TextStyle(fontWeight: FontWeight.w700)),
        subtitle: Text([
          '${t['location'] ?? ''}  ·  ${fmt.date(Fmt.parse(t['transaction_date']))}',
          if ((t['additional_notes'] ?? '').toString().isNotEmpty) '${t['additional_notes']}',
        ].join('\n')),
        trailing: Column(mainAxisAlignment: MainAxisAlignment.center, crossAxisAlignment: CrossAxisAlignment.end, children: [
          Text(fmt.money(toDouble(t['final_total'])), style: const TextStyle(fontWeight: FontWeight.w700)),
          Text(context.tr('${t['adjustment_type']}'), style: Theme.of(context).textTheme.bodySmall),
        ]),
      ),
    );
  }
}

class _StockLine {
  _StockLine(this.item);
  final StockItem item;
  double qty = 1;
}

/// A stock transfer between two locations, or a stock adjustment (stock taken out).
class StockForm extends ConsumerStatefulWidget {
  const StockForm({super.key, required this.transfer});
  final bool transfer;

  @override
  ConsumerState<StockForm> createState() => _StockFormState();
}

class _StockFormState extends ConsumerState<StockForm> {
  int? _from;
  int? _to;
  String _status = 'completed';
  String _type = 'normal';
  final _lines = <_StockLine>[];
  final _shipping = TextEditingController(text: '0');
  final _recovered = TextEditingController(text: '0');
  final _note = TextEditingController();
  bool _busy = false;

  double get _total => _lines.fold(0, (s, l) => s + l.qty * l.item.purchasePrice);

  Future<void> _save() async {
    if (_from == null || _lines.isEmpty || (widget.transfer && _to == null)) {
      showError(context, context.tr('stock_incomplete'));
      return;
    }
    for (final l in _lines) {
      if (l.item.qtyAvailable != null && l.qty > l.item.qtyAvailable!) {
        showError(context, '${l.item.name}: ${context.tr('not_enough_stock')}');
        return;
      }
    }
    setState(() => _busy = true);
    try {
      final lines = [for (final l in _lines) {'variation_id': l.item.variationId, 'quantity': l.qty}];
      if (widget.transfer) {
        await ref.read(apiProvider).post('/stock-transfers', {
          'location_id': _from, 'transfer_location_id': _to, 'status': _status, 'lines': lines,
          'shipping_charges': parseNumber(_shipping.text) ?? 0, 'additional_notes': _note.text,
        });
      } else {
        await ref.read(apiProvider).post('/stock-adjustments', {
          'location_id': _from, 'adjustment_type': _type, 'lines': lines,
          'total_amount_recovered': parseNumber(_recovered.text) ?? 0, 'additional_notes': _note.text,
        });
      }
      if (mounted) Navigator.pop(context, true);
    } catch (e) {
      if (mounted) showError(context, e);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _editQty(_StockLine l) async {
    final ctl = TextEditingController(text: plain(l.qty));
    final ok = await showDialog<bool>(
      context: context,
      builder: (c) => AlertDialog(
        title: Text(l.item.name),
        content: TextField(
          controller: ctl,
          autofocus: true,
          keyboardType: const TextInputType.numberWithOptions(decimal: true),
          decoration: InputDecoration(labelText: context.tr('qty')),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(c, false), child: Text(context.tr('cancel'))),
          FilledButton(onPressed: () => Navigator.pop(c, true), child: Text(context.tr('apply'))),
        ],
      ),
    );
    final v = parseNumber(ctl.text);
    if (ok == true && v != null && v > 0) setState(() => l.qty = v);
  }

  @override
  Widget build(BuildContext context) {
    final fmt = ref.watch(fmtProvider);
    _from ??= ref.watch(currentLocationProvider);
    return Scaffold(
      appBar: AppBar(title: Text(context.tr(widget.transfer ? 'add_transfer' : 'add_adjustment'))),
      body: ListView(padding: const EdgeInsets.all(12), children: [
        Section(
          child: Column(children: [
            LocationField(
              value: _from,
              label: context.tr(widget.transfer ? 'from_location' : 'location'),
              onChanged: (v) => setState(() {
                _from = v;
                if (_to == v) _to = null;
                _lines.clear();
              }),
            ),
            if (widget.transfer) ...[
              const SizedBox(height: 10),
              LocationField(value: _to, exclude: _from, label: context.tr('to_location'), onChanged: (v) => setState(() => _to = v)),
              const SizedBox(height: 10),
              SegmentedButton<String>(
                showSelectedIcon: false,
                segments: [for (final s in ['pending', 'in_transit', 'completed']) ButtonSegment(value: s, label: Text(context.tr(s)))],
                selected: {_status},
                onSelectionChanged: (v) => setState(() => _status = v.first),
              ),
            ] else ...[
              const SizedBox(height: 10),
              SegmentedButton<String>(
                showSelectedIcon: false,
                segments: [for (final s in ['normal', 'abnormal']) ButtonSegment(value: s, label: Text(context.tr(s)))],
                selected: {_type},
                onSelectionChanged: (v) => setState(() => _type = v.first),
              ),
            ],
          ]),
        ),
        Section(
          title: context.tr('items'),
          trailing: TextButton.icon(
            icon: const Icon(Icons.add, size: 18),
            label: Text(context.tr('add_item')),
            onPressed: _from == null
                ? null
                : () async {
                    final it = await pickItem(context, locationId: _from!, stockOnly: true);
                    if (it == null) return;
                    final existing = _lines.where((l) => l.item.variationId == it.variationId).firstOrNull;
                    setState(() => existing == null ? _lines.add(_StockLine(it)) : existing.qty++);
                  },
          ),
          child: _lines.isEmpty
              ? Padding(padding: const EdgeInsets.all(8), child: Text(context.tr('no_items_yet')))
              : Column(children: [
                  for (final l in _lines)
                    ListTile(
                      contentPadding: EdgeInsets.zero,
                      title: Text(l.item.name),
                      subtitle: Text('${fmt.qty(l.qty)} ${l.item.unit ?? ''}  ·  ${context.tr('stock')}: ${fmt.qty(l.item.qtyAvailable)}'),
                      trailing: Row(mainAxisSize: MainAxisSize.min, children: [
                        Text(fmt.money(l.qty * l.item.purchasePrice)),
                        IconButton(icon: const Icon(Icons.close), onPressed: () => setState(() => _lines.remove(l))),
                      ]),
                      onTap: () => _editQty(l),
                    ),
                ]),
        ),
        Section(
          child: Column(children: [
            if (widget.transfer)
              TextField(
                controller: _shipping,
                keyboardType: const TextInputType.numberWithOptions(decimal: true),
                decoration: InputDecoration(labelText: context.tr('shipping')),
              )
            else
              TextField(
                controller: _recovered,
                keyboardType: const TextInputType.numberWithOptions(decimal: true),
                decoration: InputDecoration(labelText: context.tr('amount_recovered')),
              ),
            const SizedBox(height: 10),
            TextField(controller: _note, maxLines: 2, decoration: InputDecoration(labelText: context.tr(widget.transfer ? 'note' : 'reason'))),
            const SizedBox(height: 8),
            InfoRow(context.tr('total'), fmt.money(_total), bold: true),
          ]),
        ),
        const SizedBox(height: 8),
        FilledButton(
          style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
          onPressed: _busy ? null : _save,
          child: Text(context.tr('save')),
        ),
      ]),
    );
  }
}
