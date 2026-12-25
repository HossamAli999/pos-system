import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/providers.dart';
import '../../core/theme.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/paged_list.dart';
import '../register/open_register.dart';
import 'cart.dart';
import 'checkout_screen.dart';
import 'pos_providers.dart';

class PosScreen extends ConsumerWidget {
  const PosScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final me = ref.watch(meProvider);
    if (!me.can('sell.create')) {
      return Scaffold(appBar: AppBar(title: Text(context.tr('pos'))), body: EmptyState(icon: Icons.lock_outline, message: context.tr('no_permission')));
    }
    final register = ref.watch(registerProvider);
    return register.when(
      loading: () => const Scaffold(body: Center(child: CircularProgressIndicator())),
      error: (e, _) => Scaffold(appBar: AppBar(title: Text(context.tr('pos'))), body: ErrorView(error: e, onRetry: () => ref.invalidate(registerProvider))),
      data: (r) => r == null
          ? Scaffold(appBar: AppBar(title: Text(context.tr('pos'))), body: const OpenRegister())
          : _Pos(register: r),
    );
  }
}

class _Pos extends ConsumerStatefulWidget {
  const _Pos({required this.register});
  final Map<String, dynamic> register;

  @override
  ConsumerState<_Pos> createState() => _PosState();
}

class _PosState extends ConsumerState<_Pos> {
  String _query = '';
  Timer? _debounce;

  int get _locationId => widget.register['location_id'] as int;

  @override
  void dispose() {
    _debounce?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final fmt = ref.watch(fmtProvider);
    final cart = ref.watch(cartProvider);
    final api = ref.watch(apiProvider);

    return Scaffold(
      appBar: AppBar(
        title: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(context.tr('pos')),
          Text('${widget.register['location_name'] ?? ''}', style: Theme.of(context).textTheme.bodySmall),
        ]),
        actions: [
          IconButton(icon: const Icon(Icons.account_balance_wallet_outlined), tooltip: context.tr('register'), onPressed: () => context.push('/register')),
          if (cart.lines.isNotEmpty)
            IconButton(icon: const Icon(Icons.remove_shopping_cart_outlined), tooltip: context.tr('clear'), onPressed: () => ref.read(cartProvider.notifier).clear()),
        ],
      ),
      body: Column(children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(12, 8, 12, 4),
          child: TextField(
            decoration: InputDecoration(prefixIcon: const Icon(Icons.search), hintText: context.tr('search_products')),
            onChanged: (v) {
              _debounce?.cancel();
              _debounce = Timer(const Duration(milliseconds: 350), () => setState(() => _query = v.trim()));
            },
          ),
        ),
        Expanded(
          child: PagedList<PosProduct>(
            filterKey: _query,
            fetch: (page) async => PageResult.fromJson(
              await api.get('/pos/products', query: {'location_id': _locationId, 'q': _query, 'page': page, 'per_page': 30}),
              PosProduct.fromJson,
            ),
            empty: EmptyState(icon: Icons.search_off, message: context.tr('no_results')),
            itemBuilder: (context, p) {
              final inCart = cart.lines.where((l) => l.product.variationId == p.variationId).fold<double>(0, (s, l) => s + l.quantity);
              final out = p.enableStock && (p.qtyAvailable ?? 0) <= 0;
              return ListTile(
                leading: _Thumb(url: p.imageUrl, name: p.name),
                title: Text(p.name, maxLines: 2, overflow: TextOverflow.ellipsis),
                subtitle: Text([
                  if (p.sku != null) p.sku!,
                  p.enableStock ? '${context.tr('stock')}: ${fmt.qty(p.qtyAvailable)} ${p.unit ?? ''}' : context.tr('not_tracked'),
                ].join('  ·  '), style: TextStyle(color: out ? Brand.danger : null)),
                trailing: Row(mainAxisSize: MainAxisSize.min, children: [
                  Text(fmt.money(p.price), style: const TextStyle(fontWeight: FontWeight.w700)),
                  if (inCart > 0) ...[
                    const SizedBox(width: 8),
                    CircleAvatar(radius: 12, backgroundColor: Brand.brand600, child: Text(fmt.qty(inCart), style: const TextStyle(color: Colors.white, fontSize: 11))),
                  ],
                ]),
                onTap: () => ref.read(cartProvider.notifier).add(p),
              );
            },
          ),
        ),
      ]),
      bottomNavigationBar: cart.lines.isEmpty
          ? null
          : SafeArea(
              child: Padding(
                padding: const EdgeInsets.fromLTRB(12, 6, 12, 8),
                child: FilledButton(
                  style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(56)),
                  onPressed: () => Navigator.of(context, rootNavigator: true).push(MaterialPageRoute(builder: (_) => CheckoutScreen(locationId: _locationId))),
                  child: Row(children: [
                    CircleAvatar(radius: 14, backgroundColor: Colors.white, child: Text(fmt.qty(cart.itemCount), style: const TextStyle(color: Brand.brand600, fontSize: 12, fontWeight: FontWeight.w700))),
                    const SizedBox(width: 12),
                    Text(context.tr('checkout')),
                    const Spacer(),
                    Text(fmt.money(cart.total), style: const TextStyle(fontWeight: FontWeight.w800)),
                  ]),
                ),
              ),
            ),
    );
  }
}

class _Thumb extends StatelessWidget {
  const _Thumb({required this.url, required this.name});
  final String? url;
  final String name;

  @override
  Widget build(BuildContext context) {
    final fallback = Container(
      color: Brand.brand50,
      alignment: Alignment.center,
      child: Text(name.isEmpty ? '?' : name.characters.first, style: const TextStyle(color: Brand.brand600, fontWeight: FontWeight.w700)),
    );
    return ClipRRect(
      borderRadius: BorderRadius.circular(8),
      child: SizedBox(
        width: 44,
        height: 44,
        child: url == null ? fallback : Image.network(url!, fit: BoxFit.cover, errorBuilder: (_, _, _) => fallback),
      ),
    );
  }
}

/// Reads a number the user typed (Arabic digits and either decimal mark).
double? parseNumber(String s) {
  const arabic = '٠١٢٣٤٥٦٧٨٩';
  var t = s.trim();
  for (var i = 0; i < 10; i++) {
    t = t.replaceAll(arabic[i], '$i');
  }
  t = t.replaceAll('٫', '.').replaceAll(',', '.');
  return t.isEmpty ? null : double.tryParse(t);
}

String plain(double v) => v == v.roundToDouble() ? v.toStringAsFixed(0) : v.toStringAsFixed(2);

double moneyOf(dynamic v) => toDouble(v);
