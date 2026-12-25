import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/l10n/strings.dart';
import '../../core/lookups.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/scan.dart';
import '../pos/pos_screen.dart';

/// Adds a single product, or changes one ([product] is its details from the API).
class ProductForm extends ConsumerStatefulWidget {
  const ProductForm({super.key, this.product});
  final Map<String, dynamic>? product;

  @override
  ConsumerState<ProductForm> createState() => _ProductFormState();
}

class _ProductFormState extends ConsumerState<ProductForm> {
  final _form = GlobalKey<FormState>();
  late final _name = TextEditingController(text: widget.product?['name'] as String?);
  late final _sku = TextEditingController(text: widget.product?['sku'] as String?);
  late final _alert = TextEditingController(text: _num(widget.product?['alert_quantity']));
  late final _cost = TextEditingController(text: _num(_variation?['purchase_price']));
  late final _price = TextEditingController(text: _num(_variation?[_taxType == 'inclusive' ? 'sell_price_inc_tax' : 'sell_price_exc_tax']));
  late int? _unit = widget.product?['unit_id'] as int?;
  late int? _category = widget.product?['category_id'] as int?;
  late int? _brand = widget.product?['brand_id'] as int?;
  late int? _tax = widget.product?['tax_id'] as int?;
  late String _taxType = (widget.product?['tax_type'] as String?) ?? 'exclusive';
  late bool _stock = (widget.product?['enable_stock'] as bool?) ?? true;
  late final Set<int> _locations = {...((widget.product?['locations'] as List?) ?? const []).cast<int>()};
  bool _busy = false;

  Map? get _variation => (widget.product?['variations'] as List?)?.cast<Map>().firstOrNull;
  static String _num(dynamic v) => v == null ? '' : plain((v as num).toDouble());

  Future<void> _save() async {
    if (!_form.currentState!.validate()) return;
    setState(() => _busy = true);
    try {
      final body = {
        'name': _name.text.trim(),
        'unit_id': _unit,
        'category_id': _category,
        'brand_id': _brand,
        'tax_id': _tax,
        'tax_type': _taxType,
        'sku': _sku.text.trim(),
        'alert_quantity': parseNumber(_alert.text),
        'enable_stock': _stock,
        'purchase_price': parseNumber(_cost.text) ?? 0,
        'selling_price': parseNumber(_price.text) ?? 0,
        if (_locations.isNotEmpty) 'locations': _locations.toList(),
      };
      final api = ref.read(apiProvider);
      widget.product == null ? await api.post('/products', body) : await api.put('/products/${widget.product!['id']}', body);
      if (mounted) Navigator.pop(context, true);
    } catch (e) {
      if (mounted) showError(context, e);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  String? _required(String? v) => (v == null || v.trim().isEmpty) ? context.tr('required') : null;
  String? _number(String? v) => _required(v) ?? (parseNumber(v!) == null ? context.tr('invalid_number') : null);

  @override
  Widget build(BuildContext context) {
    final me = ref.watch(meProvider);
    final lookups = ref.watch(lookupsProvider(null));
    return Scaffold(
      appBar: AppBar(title: Text(context.tr(widget.product == null ? 'add_product' : 'edit_product'))),
      body: AsyncBody(
        value: lookups,
        onRetry: () => ref.invalidate(lookupsProvider(null)),
        data: (l) {
          final units = listOf(l, 'units');
          _unit ??= units.firstOrNull?['id'] as int?;
          final taxes = listOf(l, 'tax_rates');
          return Form(
            key: _form,
            child: ListView(padding: const EdgeInsets.all(12), children: [
              Section(
                child: Column(children: [
                  TextFormField(controller: _name, decoration: InputDecoration(labelText: context.tr('product_name')), validator: _required),
                  const SizedBox(height: 10),
                  TextFormField(controller: _sku, decoration: InputDecoration(labelText: context.tr('sku'), hintText: context.tr('sku_auto'), suffixIcon: ScanIcon(onCode: (code) => _sku.text = code))),
                  const SizedBox(height: 10),
                  _pick(context.tr('unit'), _unit, units, (v) => setState(() => _unit = v), label: (u) => '${u['name']} (${u['short_name']})', optional: false),
                  const SizedBox(height: 10),
                  _pick(context.tr('category'), _category, listOf(l, 'categories'), (v) => setState(() => _category = v)),
                  const SizedBox(height: 10),
                  _pick(context.tr('brand'), _brand, listOf(l, 'brands'), (v) => setState(() => _brand = v)),
                ]),
              ),
              Section(
                title: context.tr('prices'),
                child: Column(children: [
                  _pick(context.tr('tax'), _tax, taxes, (v) => setState(() => _tax = v), label: (t) => '${t['name']} (${plain((t['amount'] as num).toDouble())}%)'),
                  if (_tax != null) ...[
                    const SizedBox(height: 10),
                    SegmentedButton<String>(
                      showSelectedIcon: false,
                      segments: [
                        ButtonSegment(value: 'exclusive', label: Text(context.tr('price_exc_tax'))),
                        ButtonSegment(value: 'inclusive', label: Text(context.tr('price_inc_tax'))),
                      ],
                      selected: {_taxType},
                      onSelectionChanged: (v) => setState(() => _taxType = v.first),
                    ),
                  ],
                  const SizedBox(height: 10),
                  Row(children: [
                    Expanded(
                      child: TextFormField(
                        controller: _cost,
                        keyboardType: const TextInputType.numberWithOptions(decimal: true),
                        decoration: InputDecoration(labelText: context.tr('purchase_price')),
                        validator: _number,
                      ),
                    ),
                    const SizedBox(width: 8),
                    Expanded(
                      child: TextFormField(
                        controller: _price,
                        keyboardType: const TextInputType.numberWithOptions(decimal: true),
                        decoration: InputDecoration(labelText: context.tr('selling_price')),
                        validator: _number,
                      ),
                    ),
                  ]),
                ]),
              ),
              Section(
                title: context.tr('stock'),
                child: Column(children: [
                  SwitchListTile(
                    contentPadding: EdgeInsets.zero,
                    title: Text(context.tr('manage_stock')),
                    value: _stock,
                    onChanged: (v) => setState(() => _stock = v),
                  ),
                  if (_stock)
                    TextFormField(
                      controller: _alert,
                      keyboardType: const TextInputType.numberWithOptions(decimal: true),
                      decoration: InputDecoration(labelText: context.tr('alert_quantity')),
                    ),
                ]),
              ),
              if (me.locations.length > 1)
                Section(
                  title: context.tr('sold_at'),
                  child: Wrap(spacing: 6, children: [
                    for (final loc in me.locations)
                      FilterChip(
                        label: Text(loc.name),
                        selected: _locations.contains(loc.id),
                        onSelected: (v) => setState(() => v ? _locations.add(loc.id) : _locations.remove(loc.id)),
                      ),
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
        },
      ),
    );
  }

  Widget _pick(String title, int? value, List<Map<String, dynamic>> items, ValueChanged<int?> onChanged,
      {String Function(Map<String, dynamic>)? label, bool optional = true}) {
    return DropdownButtonFormField<int?>(
      initialValue: items.any((i) => i['id'] == value) ? value : null,
      isExpanded: true,
      decoration: InputDecoration(labelText: title),
      validator: optional ? null : (v) => v == null ? context.tr('required') : null,
      items: [
        if (optional) DropdownMenuItem(value: null, child: Text(context.tr('none'))),
        for (final i in items) DropdownMenuItem(value: i['id'] as int, child: Text(label?.call(i) ?? '${i['name']}')),
      ],
      onChanged: onChanged,
    );
  }
}
