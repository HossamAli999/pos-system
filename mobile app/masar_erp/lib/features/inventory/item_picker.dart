import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/lookups.dart';
import '../../core/providers.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/paged_list.dart';
import '../../core/widgets/scan.dart';

/// A product line for a purchase, transfer or adjustment.
class StockItem {
  const StockItem({required this.variationId, required this.name, this.sku, this.unit, this.purchasePrice = 0, this.sellPrice = 0, this.taxRate = 0, this.qtyAvailable});

  StockItem.fromJson(Map<String, dynamic> j)
      : variationId = j['variation_id'] as int,
        name = '${j['name']}',
        sku = j['sku'] as String?,
        unit = j['unit'] as String?,
        purchasePrice = toDouble(j['purchase_price']),
        sellPrice = toDouble(j['sell_price_inc_tax']),
        taxRate = toDouble(j['tax_rate']),
        qtyAvailable = j['qty_available'] == null ? null : toDouble(j['qty_available']);

  final int variationId;
  final String name;
  final String? sku;
  final String? unit;
  final double purchasePrice;

  /// What the customer pays, tax included.
  final double sellPrice;
  final double taxRate;
  final double? qtyAvailable;
}

/// Search the location's products and pick one.
Future<StockItem?> pickItem(BuildContext context, {required int locationId, bool stockOnly = false}) {
  return showModalBottomSheet<StockItem>(
    context: context,
    isScrollControlled: true,
    useSafeArea: true,
    builder: (_) => FractionallySizedBox(heightFactor: 0.9, child: _Picker(locationId: locationId, stockOnly: stockOnly)),
  );
}

class _Picker extends ConsumerStatefulWidget {
  const _Picker({required this.locationId, required this.stockOnly});
  final int locationId;
  final bool stockOnly;

  @override
  ConsumerState<_Picker> createState() => _PickerState();
}

class _PickerState extends ConsumerState<_Picker> {
  String _q = '';
  Timer? _t;
  final _search = TextEditingController();

  @override
  void dispose() {
    _t?.cancel();
    _search.dispose();
    super.dispose();
  }

  /// Picks the product with this barcode; when there is none, searches for it.
  Future<void> _code(String code) async {
    try {
      final res = await ref.read(apiProvider).get('/inventory/variations', query: {
        'location_id': widget.locationId,
        'code': code,
        if (widget.stockOnly) 'stock_only': 1,
      });
      final found = listOf(res, 'data');
      if (!mounted) return;
      if (found.length == 1) {
        Navigator.pop(context, StockItem.fromJson(found.first));
        return;
      }
      _search.text = code;
      setState(() => _q = code);
    } catch (e) {
      if (mounted) showError(context, e);
    }
  }

  @override
  Widget build(BuildContext context) {
    final api = ref.watch(apiProvider);
    final fmt = ref.watch(fmtProvider);
    return Column(children: [
      Padding(
        padding: const EdgeInsets.fromLTRB(16, 12, 16, 8),
        child: TextField(
          controller: _search,
          autofocus: true,
          decoration: InputDecoration(
            prefixIcon: const Icon(Icons.search),
            hintText: context.tr('search_products'),
            suffixIcon: ScanIcon(onCode: _code),
          ),
          onSubmitted: (v) {
            if (v.trim().isNotEmpty) _code(v.trim());
          },
          onChanged: (v) {
            _t?.cancel();
            _t = Timer(const Duration(milliseconds: 350), () => setState(() => _q = v.trim()));
          },
        ),
      ),
      Expanded(
        child: PagedList<StockItem>(
          filterKey: _q,
          fetch: (page) async => PageResult.fromJson(
            await api.get('/inventory/variations', query: {
              'location_id': widget.locationId,
              'q': _q,
              'page': page,
              if (widget.stockOnly) 'stock_only': 1,
            }),
            StockItem.fromJson,
          ),
          empty: EmptyState(icon: Icons.search_off, message: context.tr('no_results')),
          itemBuilder: (context, it) => ListTile(
            title: Text(it.name),
            subtitle: Text([
              if (it.sku != null) it.sku!,
              if (it.qtyAvailable != null) '${context.tr('stock')}: ${fmt.qty(it.qtyAvailable)} ${it.unit ?? ''}',
            ].join('  ·  ')),
            trailing: Text(fmt.money(it.purchasePrice)),
            onTap: () => Navigator.pop(context, it),
          ),
        ),
      ),
    ]);
  }
}

/// A location dropdown limited to the user's locations.
class LocationField extends ConsumerWidget {
  const LocationField({super.key, required this.value, required this.onChanged, this.label, this.exclude});
  final int? value;
  final ValueChanged<int?> onChanged;
  final String? label;
  final int? exclude;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final me = ref.watch(meProvider);
    final items = me.locations.where((l) => l.id != exclude).toList();
    return DropdownButtonFormField<int>(
      initialValue: items.any((l) => l.id == value) ? value : null,
      isExpanded: true,
      decoration: InputDecoration(labelText: label ?? context.tr('location'), prefixIcon: const Icon(Icons.place_outlined)),
      items: [for (final l in items) DropdownMenuItem(value: l.id, child: Text(l.name))],
      onChanged: onChanged,
    );
  }
}

/// A payment method dropdown from the location's methods.
class MethodField extends StatelessWidget {
  const MethodField({super.key, required this.methods, required this.value, required this.onChanged});
  final List<Map<String, dynamic>> methods;
  final String? value;
  final ValueChanged<String?> onChanged;

  @override
  Widget build(BuildContext context) {
    return DropdownButtonFormField<String>(
      initialValue: methods.any((m) => m['key'] == value) ? value : (methods.isEmpty ? null : '${methods.first['key']}'),
      isExpanded: true,
      decoration: InputDecoration(labelText: context.tr('method')),
      items: [for (final m in methods) DropdownMenuItem(value: '${m['key']}', child: Text('${m['label']}'))],
      onChanged: onChanged,
    );
  }
}
