import 'dart:math' as math;

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/providers.dart';
import '../../core/theme.dart';
import '../../core/widgets/common.dart';

enum Period { today, week, month, year }

final _periodProvider = NotifierProvider<_PeriodController, Period>(_PeriodController.new);

class _PeriodController extends Notifier<Period> {
  @override
  Period build() => Period.month;
  void set(Period p) => state = p;
}

(DateTime, DateTime) rangeOf(Period p) {
  final now = DateTime.now();
  final today = DateTime(now.year, now.month, now.day);
  return switch (p) {
    Period.today => (today, today),
    Period.week => (today.subtract(Duration(days: today.weekday - 1)), today),
    Period.month => (DateTime(now.year, now.month), today),
    Period.year => (DateTime(now.year), today),
  };
}

final dashboardProvider = FutureProvider.autoDispose<Map<String, dynamic>>((ref) async {
  final (start, end) = rangeOf(ref.watch(_periodProvider));
  final res = await ref.watch(apiProvider).get('/dashboard', query: {
    'start_date': Fmt.apiDate(start),
    'end_date': Fmt.apiDate(end),
  });
  return res['data'] as Map<String, dynamic>;
});

class HomeScreen extends ConsumerWidget {
  const HomeScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final me = ref.watch(meProvider);
    final canSeeData = me.can('dashboard.data');
    final period = ref.watch(_periodProvider);

    return Scaffold(
      appBar: AppBar(
        title: Text(me.business.name),
        actions: [
          IconButton(icon: const Icon(Icons.settings_outlined), tooltip: context.tr('settings'), onPressed: () => context.push('/settings')),
        ],
      ),
      body: RefreshIndicator(
        onRefresh: () async => ref.invalidate(dashboardProvider),
        child: ListView(
          padding: const EdgeInsets.fromLTRB(16, 8, 16, 24),
          children: [
            Text(context.tr('hello', {'name': me.user.name.split(' ').first}),
                style: Theme.of(context).textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w800)),
            const SizedBox(height: 12),
            _QuickActions(),
            const SizedBox(height: 16),
            if (canSeeData) ...[
              SegmentedButton<Period>(
                showSelectedIcon: false,
                segments: [
                  ButtonSegment(value: Period.today, label: Text(context.tr('today'))),
                  ButtonSegment(value: Period.week, label: Text(context.tr('this_week'))),
                  ButtonSegment(value: Period.month, label: Text(context.tr('this_month'))),
                  ButtonSegment(value: Period.year, label: Text(context.tr('this_year'))),
                ],
                selected: {period},
                onSelectionChanged: (v) => ref.read(_periodProvider.notifier).set(v.first),
              ),
              const SizedBox(height: 12),
              AsyncBody(
                value: ref.watch(dashboardProvider),
                onRetry: () => ref.invalidate(dashboardProvider),
                data: (d) => _Figures(data: d),
              ),
            ],
          ],
        ),
      ),
    );
  }
}

class _QuickActions extends ConsumerWidget {
  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final me = ref.watch(meProvider);
    final actions = <(IconData, String, String)>[
      if (me.can('sell.create')) (Icons.point_of_sale, context.tr('new_sale'), '/pos'),
      if (me.can('sell.create')) (Icons.account_balance_wallet_outlined, context.tr('register'), '/register'),
      if (me.canAny(['customer.view', 'customer.view_own'])) (Icons.group_outlined, context.tr('customers'), '/contacts/customer'),
      if (me.canAny(['supplier.view', 'supplier.view_own'])) (Icons.local_shipping_outlined, context.tr('suppliers'), '/contacts/supplier'),
      if (me.canAny(['product.view'])) (Icons.inventory_2_outlined, context.tr('products'), '/products'),
      if (me.canAny(['all_expense.access', 'view_own_expense']))
        (Icons.payments_outlined, context.tr('expenses'), '/expenses'),
      if (me.canAny(['purchase.view', 'purchase.create', 'view_own_purchase'])) (Icons.shopping_cart_outlined, context.tr('purchases'), '/purchases'),
    ];
    return GridView.count(
      crossAxisCount: 3,
      shrinkWrap: true,
      physics: const NeverScrollableScrollPhysics(),
      mainAxisSpacing: 10,
      crossAxisSpacing: 10,
      childAspectRatio: 1.15,
      children: [
        for (final a in actions)
          Material(
            color: Theme.of(context).colorScheme.surfaceContainerLow,
            borderRadius: BorderRadius.circular(14),
            child: InkWell(
              borderRadius: BorderRadius.circular(14),
              onTap: () => context.push(a.$3),
              child: Column(mainAxisAlignment: MainAxisAlignment.center, children: [
                Icon(a.$1, color: Brand.brand600, size: 28),
                const SizedBox(height: 8),
                Text(a.$2, textAlign: TextAlign.center, style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 13)),
              ]),
            ),
          ),
      ],
    );
  }
}

class _Figures extends ConsumerWidget {
  const _Figures({required this.data});
  final Map<String, dynamic> data;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    Widget tile(String label, String key, IconData icon, {Color? color}) => _FigureTile(
          label: context.tr(label),
          value: fmt.money(toDouble(data[key])),
          icon: icon,
          color: color ?? Brand.brand600,
        );
    final low = data['low_stock_count'];

    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      GridView.count(
        crossAxisCount: 2,
        shrinkWrap: true,
        physics: const NeverScrollableScrollPhysics(),
        mainAxisSpacing: 10,
        crossAxisSpacing: 10,
        childAspectRatio: 1.9,
        children: [
          tile('total_sales', 'total_sell', Icons.trending_up),
          tile('net', 'net', Icons.account_balance_wallet_outlined, color: Brand.success),
          tile('invoice_due', 'invoice_due', Icons.pending_actions_outlined, color: Brand.warning),
          tile('total_purchases', 'total_purchase', Icons.shopping_cart_outlined, color: Brand.ink600),
          tile('purchase_due', 'purchase_due', Icons.schedule, color: Brand.danger),
          tile('expenses', 'total_expense', Icons.payments_outlined, color: Brand.ink600),
        ],
      ),
      const SizedBox(height: 12),
      Section(title: context.tr('sales_last_30'), child: SizedBox(height: 150, child: _Bars(points: (data['sales_last_30_days'] as List? ?? const [])))),
      if (low is num && low > 0) ...[
        const SizedBox(height: 8),
        Card(
          child: ListTile(
            leading: const Icon(Icons.warning_amber_rounded, color: Brand.warning),
            title: Text(context.tr('low_stock')),
            trailing: Text('$low', style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 18)),
            onTap: () => context.push('/portal?path=${Uri.encodeQueryComponent('/reports/stock-report')}'),
          ),
        ),
      ],
    ]);
  }
}

class _FigureTile extends StatelessWidget {
  const _FigureTile({required this.label, required this.value, required this.icon, required this.color});
  final String label;
  final String value;
  final IconData icon;
  final Color color;

  @override
  Widget build(BuildContext context) {
    return Card(
      margin: EdgeInsets.zero,
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, mainAxisAlignment: MainAxisAlignment.spaceBetween, children: [
          Row(children: [
            Icon(icon, size: 18, color: color),
            const SizedBox(width: 6),
            Expanded(child: Text(label, overflow: TextOverflow.ellipsis, style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant, fontSize: 13))),
          ]),
          FittedBox(
            fit: BoxFit.scaleDown,
            alignment: AlignmentDirectional.centerStart,
            child: Text(value, style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 18)),
          ),
        ]),
      ),
    );
  }
}

/// Daily sales as bars, today on the trailing edge.
class _Bars extends StatelessWidget {
  const _Bars({required this.points});
  final List points;

  @override
  Widget build(BuildContext context) {
    final values = points.map((p) => toDouble((p as Map)['total'])).toList();
    final maxV = values.fold<double>(0, math.max);
    if (maxV <= 0) return Center(child: Text(context.tr('nothing_here')));
    return Row(crossAxisAlignment: CrossAxisAlignment.end, children: [
      for (var i = 0; i < values.length; i++)
        Expanded(
          child: Tooltip(
            message: '${(points[i] as Map)['date']}',
            child: Container(
              margin: const EdgeInsets.symmetric(horizontal: 1.5),
              height: math.max(2, 140 * values[i] / maxV),
              decoration: BoxDecoration(
                color: i == values.length - 1 ? Brand.brand600 : Brand.brand500.withValues(alpha: 0.45),
                borderRadius: const BorderRadius.vertical(top: Radius.circular(3)),
              ),
            ),
          ),
        ),
    ]);
  }
}
