import 'dart:async';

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
import '../../core/widgets/motion_art.dart';
import '../../core/widgets/motion.dart';
import '../../core/widgets/paged_list.dart';
import '../../core/widgets/scan.dart';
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
      loading: () => Scaffold(appBar: AppBar(title: Text(context.tr('pos'))), body: const SkeletonGrid(delegate: _productGrid)),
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
  final _search = TextEditingController();

  int get _locationId => widget.register['location_id'] as int;

  @override
  void dispose() {
    _debounce?.cancel();
    _search.dispose();
    super.dispose();
  }

  /// Puts the product with this barcode in the cart and says what it was;
  /// null when no single product here has it.
  Future<String?> _addCode(String code) async {
    final res = await ref.read(apiProvider).get('/pos/products', query: {'location_id': _locationId, 'code': code, 'per_page': 2});
    final found = listOf(res, 'data');
    if (found.length != 1 || !mounted) return null;
    final p = PosProduct.fromJson(found.first);
    final qty = toDouble(found.first['scanned_quantity'] ?? 1);
    ref.read(cartProvider.notifier).add(p, qty > 0 ? qty : 1);
    final fmt = ref.read(fmtProvider);
    return '${p.name}\n${qty == 1 ? '' : '${fmt.qty(qty)} × '}${fmt.money(p.price)}';
  }

  /// A barcode reader types the code and presses Enter.
  Future<void> _submitted(String text) async {
    final code = text.trim();
    if (code.isEmpty) return;
    try {
      if (await _addCode(code) == null) return;
      _debounce?.cancel();
      _search.clear();
      if (mounted) setState(() => _query = '');
    } catch (e) {
      if (mounted) showError(context, e);
    }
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
            controller: _search,
            textInputAction: TextInputAction.search,
            decoration: InputDecoration(
              prefixIcon: const Icon(Icons.search),
              hintText: context.tr('search_products'),
              suffixIcon: IconButton(
                icon: const Icon(Icons.qr_code_scanner),
                tooltip: context.tr('scan_barcode'),
                onPressed: () => scanMany(context, onCode: _addCode, summary: const _CartSummary()),
              ),
            ),
            onSubmitted: _submitted,
            onChanged: (v) {
              _debounce?.cancel();
              _debounce = Timer(const Duration(milliseconds: 350), () => setState(() => _query = v.trim()));
            },
          ),
        ),
        Expanded(
          child: PagedList<PosProduct>(
            grid: _productGrid,
            padding: const EdgeInsets.fromLTRB(12, 6, 12, 12),
            filterKey: _query,
            fetch: (page) async => PageResult.fromJson(
              await api.get('/pos/products', query: {'location_id': _locationId, 'q': _query, 'page': page, 'per_page': 30}),
              PosProduct.fromJson,
            ),
            empty: EmptyState(icon: Icons.search_off, message: context.tr('no_results')),
            itemBuilder: (context, p) {
              final inCart = cart.lines.where((l) => l.product.variationId == p.variationId).fold<double>(0, (s, l) => s + l.quantity);
              final out = p.enableStock && (p.qtyAvailable ?? 0) <= 0;
              return _ProductCard(product: p, inCart: inCart, out: out, onTap: () => ref.read(cartProvider.notifier).add(p));
            },
          ),
        ),
      ]),
      // the checkout bar rises when the first item goes in
      bottomNavigationBar: AnimatedSize(
        duration: Duration(milliseconds: reduceMotion(context) ? 0 : 260),
        curve: Curves.easeOutCubic,
        alignment: Alignment.topCenter,
        child: cart.lines.isEmpty
          ? const SizedBox(width: double.infinity)
          : SafeArea(
              child: Padding(
                padding: const EdgeInsets.fromLTRB(12, 6, 12, 8),
                child: FilledButton(
                  style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(56)),
                  onPressed: () => Navigator.of(context, rootNavigator: true).push(MaterialPageRoute(builder: (_) => CheckoutScreen(locationId: _locationId))),
                  child: Row(children: [
                    BasketArt(count: cart.itemCount),
                    const SizedBox(width: 8),
                    CircleAvatar(radius: 14, backgroundColor: Colors.white, child: Text(fmt.qty(cart.itemCount), style: const TextStyle(color: Brand.brand600, fontSize: 12, fontWeight: FontWeight.w700))),
                    const SizedBox(width: 12),
                    Text(context.tr('checkout')),
                    const Spacer(),
                    Text(fmt.money(cart.total), style: const TextStyle(fontWeight: FontWeight.w800)),
                  ]),
                ),
              ),
            ),
      ),
    );
  }
}

/// What is in the cart so far, under the camera.
class _CartSummary extends ConsumerWidget {
  const _CartSummary();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final cart = ref.watch(cartProvider);
    return Row(children: [
      Expanded(child: Text('${context.tr('items')}: ${fmt.qty(cart.itemCount)}')),
      Text(fmt.money(cart.total), style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 18)),
    ]);
  }
}

const _productGrid = SliverGridDelegateWithMaxCrossAxisExtent(maxCrossAxisExtent: 220, mainAxisExtent: 206, mainAxisSpacing: 10, crossAxisSpacing: 10);

/// A product to tap into the cart: picture, name, stock and price, with the
/// quantity already in the cart on its corner.
class _ProductCard extends ConsumerWidget {
  const _ProductCard({required this.product, required this.inCart, required this.out, required this.onTap});
  final PosProduct product;
  final double inCart;
  final bool out;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final scheme = Theme.of(context).colorScheme;
    final p = product;
    final chosen = inCart > 0;
    return Pressable(
      onTap: onTap,
      child: AnimatedContainer(
        duration: const Duration(milliseconds: 180),
        clipBehavior: Clip.antiAlias,
        decoration: BoxDecoration(
          color: scheme.surface,
          borderRadius: BorderRadius.circular(18),
          border: Border.all(color: chosen ? scheme.primary : Theme.of(context).dividerTheme.color!, width: chosen ? 1.6 : 1),
        ),
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Expanded(
            child: Stack(fit: StackFit.expand, children: [
              _Picture(url: p.imageUrl, name: p.name),
              PositionedDirectional(
                top: 8,
                end: 8,
                child: AnimatedScale(
                  scale: chosen ? 1 : 0,
                  duration: const Duration(milliseconds: 220),
                  curve: Curves.easeOutBack,
                  child: Container(
                    constraints: const BoxConstraints(minWidth: 28),
                    height: 28,
                    padding: const EdgeInsets.symmetric(horizontal: 8),
                    alignment: Alignment.center,
                    decoration: BoxDecoration(color: Brand.brand600, borderRadius: BorderRadius.circular(14)),
                    child: Text(fmt.qty(inCart), style: const TextStyle(color: Colors.white, fontSize: 13, fontWeight: FontWeight.w800)),
                  ),
                ),
              ),
            ]),
          ),
          Padding(
            padding: const EdgeInsets.fromLTRB(12, 8, 12, 10),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              SizedBox(
                height: 36,
                child: Text(p.name, maxLines: 2, overflow: TextOverflow.ellipsis, style: const TextStyle(fontSize: 13, height: 1.35, fontWeight: FontWeight.w600)),
              ),
              Text(p.enableStock ? '${context.tr('stock')}: ${fmt.qty(p.qtyAvailable)}' : context.tr('not_tracked'),
                  style: TextStyle(fontSize: 12, color: out ? Brand.tone(context, Brand.danger) : scheme.onSurfaceVariant)),
              const SizedBox(height: 2),
              Text(fmt.money(p.price), style: TextStyle(fontSize: 15, fontWeight: FontWeight.w800, color: scheme.primary)),
            ]),
          ),
        ]),
      ),
    );
  }
}

class _Picture extends StatelessWidget {
  const _Picture({required this.url, required this.name});
  final String? url;
  final String name;

  @override
  Widget build(BuildContext context) {
    final fallback = Container(
      color: Brand.tint(context),
      alignment: Alignment.center,
      child: Text(name.isEmpty ? '?' : name.characters.first,
          style: TextStyle(color: Theme.of(context).colorScheme.primary, fontSize: 30, fontWeight: FontWeight.w800)),
    );
    if (url == null) return fallback;
    return Image.network(
      url!,
      fit: BoxFit.cover,
      errorBuilder: (_, _, _) => fallback,
      frameBuilder: (_, child, frame, sync) =>
          sync ? child : AnimatedOpacity(opacity: frame == null ? 0 : 1, duration: const Duration(milliseconds: 250), child: child),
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

/// A number for a field to be edited: up to four decimals, as the server keeps
/// them, so opening and saving a form changes nothing by itself.
String plain(double v) => v.toStringAsFixed(4).replaceFirst(RegExp(r'\.?0+$'), '');

double moneyOf(dynamic v) => toDouble(v);
