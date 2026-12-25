import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/providers.dart';
import '../../core/theme.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/paged_list.dart';

/// Stock by product at the user's locations, with its value; low stock only on demand.
class StockReportScreen extends ConsumerStatefulWidget {
  const StockReportScreen({super.key});

  @override
  ConsumerState<StockReportScreen> createState() => _StockReportScreenState();
}

class _StockReportScreenState extends ConsumerState<StockReportScreen> {
  String _q = '';
  bool _low = false;
  int? _location;
  Map<String, dynamic>? _totals;

  @override
  Widget build(BuildContext context) {
    final api = ref.watch(apiProvider);
    final fmt = ref.watch(fmtProvider);
    final me = ref.watch(meProvider);
    return Scaffold(
      appBar: AppBar(title: Text(context.tr('stock_report'))),
      body: Column(children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(12, 8, 12, 0),
          child: TextField(
            decoration: InputDecoration(prefixIcon: const Icon(Icons.search), hintText: context.tr('search_products')),
            onSubmitted: (v) => setState(() => _q = v.trim()),
          ),
        ),
        SingleChildScrollView(
          scrollDirection: Axis.horizontal,
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
          child: Row(children: [
            FilterChip(label: Text(context.tr('low_stock_only')), selected: _low, onSelected: (v) => setState(() => _low = v)),
            if (me.locations.length > 1)
              for (final l in me.locations)
                Padding(
                  padding: const EdgeInsetsDirectional.only(start: 6),
                  child: ChoiceChip(
                    label: Text(l.name),
                    selected: _location == l.id,
                    onSelected: (v) => setState(() => _location = v ? l.id : null),
                  ),
                ),
          ]),
        ),
        if (_totals != null)
          Padding(
            padding: const EdgeInsets.symmetric(horizontal: 12),
            child: Row(children: [
              Expanded(child: _Figure(label: context.tr('value_by_price'), value: fmt.money(toDouble(_totals!['by_price'])))),
              if (_totals!['by_cost'] != null) ...[
                const SizedBox(width: 8),
                Expanded(child: _Figure(label: context.tr('value_by_cost'), value: fmt.money(toDouble(_totals!['by_cost'])))),
              ],
            ]),
          ),
        Expanded(
          child: PagedList<Map<String, dynamic>>(
            filterKey: '$_q|$_low|$_location',
            fetch: (page) async {
              final res = await api.get('/reports/stock', query: {'q': _q, 'page': page, if (_low) 'low_only': 1, 'location_id': ?_location});
              if (page == 1) {
                WidgetsBinding.instance.addPostFrameCallback((_) {
                  if (mounted) setState(() => _totals = (res['totals'] as Map?)?.cast<String, dynamic>());
                });
              }
              return PageResult.fromJson(res, (j) => j);
            },
            empty: EmptyState(icon: Icons.inventory_outlined, message: context.tr('no_results')),
            itemBuilder: (context, r) {
              final qty = toDouble(r['qty']);
              final alert = r['alert_quantity'] == null ? null : toDouble(r['alert_quantity']);
              final low = qty <= 0 || (alert != null && qty <= alert);
              return ListTile(
                title: Text('${r['name']}'),
                subtitle: Text([
                  if (r['sku'] != null) '${r['sku']}',
                  if (alert != null) '${context.tr('alert_quantity')}: ${fmt.qty(alert)}',
                ].join('  ·  ')),
                trailing: Column(mainAxisAlignment: MainAxisAlignment.center, crossAxisAlignment: CrossAxisAlignment.end, children: [
                  Text('${fmt.qty(qty)} ${r['unit'] ?? ''}',
                      style: TextStyle(fontWeight: FontWeight.w800, color: low ? Brand.tone(context, Brand.danger) : null)),
                  Text(fmt.money(toDouble(r['value_by_price'])), style: Theme.of(context).textTheme.bodySmall),
                ]),
              );
            },
          ),
        ),
      ]),
    );
  }
}

class _Figure extends StatelessWidget {
  const _Figure({required this.label, required this.value});
  final String label;
  final String value;

  @override
  Widget build(BuildContext context) => Container(
        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
        decoration: BoxDecoration(color: Theme.of(context).colorScheme.surfaceContainerLow, borderRadius: BorderRadius.circular(10)),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(label, style: Theme.of(context).textTheme.bodySmall),
          Text(value, style: const TextStyle(fontWeight: FontWeight.w800)),
        ]),
      );
}
