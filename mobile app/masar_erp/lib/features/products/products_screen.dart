import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/providers.dart';
import '../../core/theme.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/paged_list.dart';
import '../../core/widgets/record_list.dart';
import '../../core/widgets/scan.dart';
import 'product_form.dart';

/// Products with prices; tap for stock at each location.
class ProductsScreen extends ConsumerStatefulWidget {
  const ProductsScreen({super.key, this.addNow = false});
  final bool addNow;

  @override
  ConsumerState<ProductsScreen> createState() => _ProductsScreenState();
}

class _ProductsScreenState extends ConsumerState<ProductsScreen> {
  String _q = '';
  int _reload = 0;
  Timer? _t;
  final _search = TextEditingController();

  @override
  void initState() {
    super.initState();
    if (widget.addNow && ref.read(meProvider).can('product.create')) WidgetsBinding.instance.addPostFrameCallback((_) => _add());
  }

  Future<void> _add() async {
    if (await openForm(context, const ProductForm()) == true && mounted) setState(() => _reload++);
  }

  @override
  void dispose() {
    _t?.cancel();
    _search.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final api = ref.watch(apiProvider);
    final fmt = ref.watch(fmtProvider);
    final me = ref.watch(meProvider);
    return Scaffold(
      appBar: AppBar(title: Text(context.tr('products'))),
      floatingActionButton: me.can('product.create')
          ? FloatingActionButton.extended(
              icon: const Icon(Icons.add),
              label: Text(context.tr('add_product')),
              onPressed: _add,
            )
          : null,
      body: Column(children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(12, 8, 12, 4),
          child: TextField(
            controller: _search,
            decoration: InputDecoration(
              prefixIcon: const Icon(Icons.search),
              hintText: context.tr('search_products'),
              suffixIcon: ScanIcon(onCode: (code) {
                _search.text = code;
                setState(() => _q = code);
              }),
            ),
            onChanged: (v) {
              _t?.cancel();
              _t = Timer(const Duration(milliseconds: 350), () => setState(() => _q = v.trim()));
            },
          ),
        ),
        Expanded(
          child: PagedList<Map<String, dynamic>>(
            filterKey: '$_q|$_reload',
            fetch: (page) async => PageResult.fromJson(await api.get('/products', query: {'search': _q, 'page': page}), (j) => j),
            empty: EmptyState(icon: Icons.inventory_2_outlined, message: context.tr('no_results')),
            itemBuilder: (context, p) {
              final vars = (p['variations'] as List? ?? const []).cast<Map>();
              final prices = vars.map((v) => toDouble(v['sell_price_inc_tax'])).toList()..sort();
              final price = prices.isEmpty
                  ? ''
                  : prices.first == prices.last
                      ? fmt.money(prices.first)
                      : '${fmt.money(prices.first)} – ${fmt.money(prices.last)}';
              return ListTile(
                leading: CircleAvatar(backgroundColor: Brand.tint(context), child: Icon(Icons.inventory_2_outlined, color: Theme.of(context).colorScheme.primary)),
                title: Text('${p['name']}'),
                subtitle: Text([p['sku'], p['category']].whereType<String>().join('  ·  ')),
                trailing: Text(price, style: const TextStyle(fontWeight: FontWeight.w700)),
                onTap: () async {
                  await showModalBottomSheet(
                    context: context,
                    isScrollControlled: true,
                    useSafeArea: true,
                    builder: (_) => _ProductSheet(id: p['id'] as int),
                  );
                  if (mounted) setState(() => _reload++);
                },
              );
            },
          ),
        ),
      ]),
    );
  }
}

final _productProvider = FutureProvider.autoDispose.family<Map<String, dynamic>, int>((ref, id) async {
  final res = await ref.watch(apiProvider).get('/products/$id');
  return res['data'] as Map<String, dynamic>;
});

class _ProductSheet extends ConsumerWidget {
  const _ProductSheet({required this.id});
  final int id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    return DraggableScrollableSheet(
      expand: false,
      initialChildSize: 0.6,
      maxChildSize: 0.95,
      builder: (context, scroll) => AsyncBody(
        value: ref.watch(_productProvider(id)),
        onRetry: () => ref.invalidate(_productProvider(id)),
        data: (p) {
          final vars = (p['variations'] as List).cast<Map>();
          return ListView(controller: scroll, padding: const EdgeInsets.all(16), children: [
            if (p['image_url'] != null)
              ClipRRect(
                borderRadius: BorderRadius.circular(12),
                child: Image.network('${p['image_url']}', height: 160, fit: BoxFit.cover, errorBuilder: (_, _, _) => const SizedBox.shrink()),
              ),
            const SizedBox(height: 8),
            Row(children: [
              Expanded(child: Text('${p['name']}', style: Theme.of(context).textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w800))),
              if (p['type'] == 'single' && ref.watch(meProvider).can('product.update'))
                IconButton(
                  icon: const Icon(Icons.edit_outlined),
                  tooltip: context.tr('edit_product'),
                  onPressed: () async {
                    if (await openForm(context, ProductForm(product: p)) == true) ref.invalidate(_productProvider(id));
                  },
                ),
            ]),
            const SizedBox(height: 8),
            InfoRow(context.tr('sku'), '${p['sku'] ?? ''}'),
            if (p['category'] != null) InfoRow(context.tr('category'), '${p['category']}'),
            if (p['brand'] != null) InfoRow(context.tr('brand'), '${p['brand']}'),
            if (p['unit'] != null) InfoRow(context.tr('unit'), '${p['unit']}'),
            if (p['alert_quantity'] != null) InfoRow(context.tr('alert_quantity'), fmt.qty(toDouble(p['alert_quantity']))),
            for (final v in vars)
              Section(
                title: vars.length > 1 ? '${v['name']}' : null,
                child: Column(children: [
                  InfoRow(context.tr('selling_price'), fmt.money(toDouble(v['sell_price_inc_tax'])), bold: true),
                  if (v['purchase_price'] != null) InfoRow(context.tr('purchase_price'), fmt.money(toDouble(v['purchase_price']))),
                  if (p['enable_stock'] == true)
                    for (final s in (v['stock'] as List? ?? const []).cast<Map>())
                      InfoRow('${s['location_name'] ?? s['location_id']}', '${fmt.qty(toDouble(s['qty_available']))} ${p['unit'] ?? ''}',
                          valueColor: toDouble(s['qty_available']) <= 0 ? Brand.tone(context, Brand.danger) : null)
                  else
                    InfoRow(context.tr('stock'), context.tr('not_tracked')),
                ]),
              ),
          ]);
        },
      ),
    );
  }
}
