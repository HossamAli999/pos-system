import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/providers.dart';
import '../../core/theme.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/motion.dart';
import '../home/home_screen.dart';
import '../records/record_data.dart';

typedef _Query = ({Period period, int? location});

final _reportPeriod = NotifierProvider<_QueryController, _Query>(_QueryController.new);

class _QueryController extends Notifier<_Query> {
  @override
  _Query build() => (period: Period.month, location: null);
  void set(_Query q) => state = q;
}

Map<String, Object?> _params(_Query q) {
  final (start, end) = rangeOf(q.period);
  return {'start_date': Fmt.apiDate(start), 'end_date': Fmt.apiDate(end), 'location_id': ?q.location};
}

final _plProvider = FutureProvider.autoDispose<Map<String, dynamic>>((ref) async {
  final res = await ref.watch(apiProvider).get('/reports/profit-loss', query: _params(ref.watch(_reportPeriod)));
  return res['data'] as Map<String, dynamic>;
});

final _trendingProvider = FutureProvider.autoDispose<List<Map<String, dynamic>>>((ref) async {
  final res = await ref.watch(apiProvider).get('/reports/trending-products', query: {..._params(ref.watch(_reportPeriod)), 'limit': 8});
  return (res['data'] as List).cast<Map<String, dynamic>>();
});

final _expensesProvider = FutureProvider.autoDispose<List<Map<String, dynamic>>>((ref) async {
  final res = await ref.watch(apiProvider).get('/reports/expenses', query: _params(ref.watch(_reportPeriod)));
  return (res['data'] as List).cast<Map<String, dynamic>>();
});

/// Profit and loss, best sellers and expenses by category for a period, and
/// the way to every other report.
class ReportsScreen extends ConsumerWidget {
  const ReportsScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final me = ref.watch(meProvider);
    final q = ref.watch(_reportPeriod);
    void refresh() {
      ref.invalidate(_plProvider);
      ref.invalidate(_trendingProvider);
      ref.invalidate(_expensesProvider);
    }

    return Scaffold(
      appBar: AppBar(title: Text(context.tr('reports'))),
      body: RefreshIndicator(
        onRefresh: () async => refresh(),
        child: ListView(padding: const EdgeInsets.all(12), children: [
          SegmentedButton<Period>(
            showSelectedIcon: false,
            segments: [
              ButtonSegment(value: Period.today, label: Text(context.tr('today'))),
              ButtonSegment(value: Period.week, label: Text(context.tr('this_week'))),
              ButtonSegment(value: Period.month, label: Text(context.tr('this_month'))),
              ButtonSegment(value: Period.year, label: Text(context.tr('this_year'))),
            ],
            selected: {q.period},
            onSelectionChanged: (v) => ref.read(_reportPeriod.notifier).set((period: v.first, location: q.location)),
          ),
          const SizedBox(height: 12),
          if (me.locations.length > 1) ...[
            DropdownButtonFormField<int?>(
              initialValue: q.location,
              isExpanded: true,
              decoration: InputDecoration(labelText: context.tr('location'), prefixIcon: const Icon(Icons.place_outlined)),
              items: [
                DropdownMenuItem(value: null, child: Text(context.tr('all_locations'))),
                for (final l in me.locations) DropdownMenuItem(value: l.id, child: Text(l.name)),
              ],
              onChanged: (v) => ref.read(_reportPeriod.notifier).set((period: q.period, location: v)),
            ),
            const SizedBox(height: 12),
          ],
          if (me.can('profit_loss_report.view')) const _ProfitLoss(),
          if (me.can('trending_product_report.view')) const _Trending(),
          if (me.can('expense_report.view')) const _Expenses(),
          if (me.can('stock_report.view'))
            Card(
              margin: const EdgeInsets.only(bottom: 12),
              child: ListTile(
                leading: const Icon(Icons.inventory_outlined, color: Brand.brand600),
                title: Text(context.tr('stock_report')),
                subtitle: Text(context.tr('stock_report_hint')),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => context.push('/reports/stock'),
              ),
            ),
          const _AllReports(),
        ]),
      ),
    );
  }
}

final _listProvider = FutureProvider.autoDispose<List<Json>>((ref) async => rowsOf((await ref.watch(apiProvider).get('/reports'))['data']));

/// Every report the user may open, under what it is about.
class _AllReports extends ConsumerWidget {
  const _AllReports();

  @override
  Widget build(BuildContext context, WidgetRef ref) => AsyncBody(
        value: ref.watch(_listProvider),
        onRetry: () => ref.invalidate(_listProvider),
        data: (all) => Column(children: [
          for (final g in ['money', 'goods', 'people', 'books'])
            if (all.any((r) => r['group'] == g))
              Section(
                title: context.tr('reports_$g'),
                child: Column(children: [
                  for (final r in all.where((r) => r['group'] == g))
                    ListTile(
                      contentPadding: EdgeInsets.zero,
                      leading: Icon(recordIcon(r['icon'] as String?), color: Brand.tone(context, Brand.brand600)),
                      title: Text('${r['title']}'),
                      trailing: const Icon(Icons.chevron_right),
                      onTap: () => context.push('/report/${r['key']}'),
                    ),
                ]),
              ),
        ]),
      );
}

class _ProfitLoss extends ConsumerWidget {
  const _ProfitLoss();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final value = ref.watch(_plProvider);
    return Section(
      title: context.tr('profit_loss'),
      child: AsyncBody(
        value: value,
        onRetry: () => ref.invalidate(_plProvider),
        data: (d) {
          double v(String k) => toDouble(d[k]);
          final net = v('net_profit');
          return Column(children: [
            Container(
              width: double.infinity,
              padding: const EdgeInsets.all(14),
              margin: const EdgeInsets.only(bottom: 8),
              decoration: BoxDecoration(
                color: (net < 0 ? Brand.danger : Brand.success).withValues(alpha: 0.08),
                borderRadius: BorderRadius.circular(12),
              ),
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text(context.tr('net_profit'), style: Theme.of(context).textTheme.bodyMedium),
                const SizedBox(height: 4),
                CountUp(value: net, format: fmt.money,
                    style: Theme.of(context).textTheme.headlineSmall?.copyWith(fontWeight: FontWeight.w800, color: net < 0 ? Brand.tone(context, Brand.danger) : Brand.tone(context, Brand.success))),
                Text('${context.tr('gross_profit')}: ${fmt.money(v('gross_profit'))}', style: Theme.of(context).textTheme.bodySmall),
              ]),
            ),
            InfoRow(context.tr('total_sales'), fmt.money(v('total_sell'))),
            if (v('total_sell_return') != 0) InfoRow(context.tr('sell_returns'), fmt.money(v('total_sell_return'))),
            if (v('total_sell_discount') != 0) InfoRow(context.tr('sales_discount'), fmt.money(v('total_sell_discount'))),
            InfoRow(context.tr('total_purchases'), fmt.money(v('total_purchase'))),
            if (v('total_purchase_return') != 0) InfoRow(context.tr('purchase_returns'), fmt.money(v('total_purchase_return'))),
            InfoRow(context.tr('expenses'), fmt.money(v('total_expense'))),
            if (v('total_adjustment') != 0) InfoRow(context.tr('stock_adjustments'), fmt.money(v('total_adjustment'))),
            InfoRow(context.tr('opening_stock'), fmt.money(v('opening_stock'))),
            InfoRow(context.tr('closing_stock'), fmt.money(v('closing_stock'))),
          ]);
        },
      ),
    );
  }
}

/// Horizontal bars, longest first, labelled in text so nothing hangs on colour.
class _Bars extends StatelessWidget {
  const _Bars({required this.rows, required this.label, required this.value, required this.format});
  final List<Map<String, dynamic>> rows;
  final String Function(Map<String, dynamic>) label;
  final double Function(Map<String, dynamic>) value;
  final String Function(double) format;

  @override
  Widget build(BuildContext context) {
    final max = rows.fold<double>(0, (m, r) => value(r) > m ? value(r) : m);
    return Column(children: [
      for (final r in rows)
        Padding(
          padding: const EdgeInsets.symmetric(vertical: 6),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Row(children: [
              Expanded(child: Text(label(r), maxLines: 1, overflow: TextOverflow.ellipsis)),
              const SizedBox(width: 8),
              Text(format(value(r)), style: const TextStyle(fontWeight: FontWeight.w700)),
            ]),
            const SizedBox(height: 4),
            ClipRRect(
              borderRadius: BorderRadius.circular(4),
              child: TweenAnimationBuilder<double>(
                tween: Tween(begin: reduceMotion(context) ? null : 0, end: max <= 0 ? 0 : (value(r) / max).clamp(0, 1).toDouble()),
                duration: const Duration(milliseconds: 700),
                curve: Curves.easeOutCubic,
                builder: (context, v, _) =>
                    LinearProgressIndicator(value: v, minHeight: 8, color: Brand.brand500, backgroundColor: Brand.tint(context)),
              ),
            ),
          ]),
        ),
    ]);
  }
}

class _Trending extends ConsumerWidget {
  const _Trending();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    return Section(
      title: context.tr('best_sellers'),
      child: AsyncBody(
        value: ref.watch(_trendingProvider),
        onRetry: () => ref.invalidate(_trendingProvider),
        data: (rows) => rows.isEmpty
            ? Text(context.tr('no_sales_in_period'))
            : _Bars(
                rows: rows,
                label: (r) => '${r['product']}',
                value: (r) => toDouble(r['total_unit_sold']),
                format: fmt.qty,
              ),
      ),
    );
  }
}

class _Expenses extends ConsumerWidget {
  const _Expenses();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    return Section(
      title: context.tr('expenses_by_category'),
      child: AsyncBody(
        value: ref.watch(_expensesProvider),
        onRetry: () => ref.invalidate(_expensesProvider),
        data: (rows) => rows.isEmpty
            ? Text(context.tr('no_expenses_in_period'))
            : _Bars(rows: rows, label: (r) => '${r['category']}', value: (r) => toDouble(r['total']), format: fmt.money),
      ),
    );
  }
}
