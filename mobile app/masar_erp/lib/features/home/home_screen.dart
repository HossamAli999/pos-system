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
import '../../core/widgets/motion.dart';
import '../approvals/approvals_screen.dart';
import '../hr/hr_data.dart';
import '../prayer/prayer_card.dart';
import '../prayer/prayer_times.dart';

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
    final dash = canSeeData ? ref.watch(dashboardProvider) : null;

    return Scaffold(
      body: RefreshIndicator(
        onRefresh: () async {
          ref.invalidate(dashboardProvider);
          ref.invalidate(hrMeProvider);
          ref.invalidate(approvalsProvider);
          ref.invalidate(prayerTimesProvider);
        },
        child: CustomScrollView(slivers: [
          SliverToBoxAdapter(
            child: SafeArea(
              bottom: false,
              child: Padding(
                padding: const EdgeInsets.fromLTRB(16, 8, 8, 0),
                child: Row(children: [
                  Image.asset('assets/brand/masar-mark.png', height: 26),
                  const SizedBox(width: 10),
                  Expanded(
                    child: Text(me.business.name,
                        overflow: TextOverflow.ellipsis, style: Theme.of(context).textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w800)),
                  ),
                  IconButton(icon: const Icon(Icons.settings_outlined), tooltip: context.tr('settings'), onPressed: () => context.push('/settings')),
                ]),
              ),
            ),
          ),
          SliverPadding(
            padding: const EdgeInsets.fromLTRB(16, 8, 16, 24),
            sliver: SliverList.list(children: [
              FadeSlideIn(child: _Header(name: _firstName(me.user.name), dash: dash, period: period)),
              const PrayerCard(),
              if (canSeeData) ...[
                const SizedBox(height: 14),
                FadeSlideIn(
                  index: 1,
                  child: SizedBox(
                    width: double.infinity,
                    child: SegmentedButton<Period>(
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
                  ),
                ),
              ],
              const _MyDay(),
              const SizedBox(height: 18),
              _Heading(context.tr('quick_actions')),
              if (me.can('sell.create')) ...[const FadeSlideIn(index: 2, child: _NewSale()), const SizedBox(height: 14)],
              const _QuickActions(),
              if (canSeeData) ...[
                const SizedBox(height: 18),
                _Heading(context.tr('at_a_glance')),
                AsyncBody(
                  value: dash!,
                  onRetry: () => ref.invalidate(dashboardProvider),
                  skeleton: const _FiguresSkeleton(),
                  data: (d) => _Figures(data: d),
                ),
              ],
            ]),
          ),
        ]),
      ),
    );
  }
}

/// Morning until noon, then evening; Arabic says the same for both halves of it.
String greetingKey(DateTime now) => switch (now.hour) {
      >= 4 && < 12 => 'good_morning',
      >= 12 && < 17 => 'good_afternoon',
      _ => 'good_evening',
    };

/// The name to greet with: the portal keeps a title (Mr, Mrs…) in front of it.
String _firstName(String full) {
  final parts = full.split(' ').where((p) => p.isNotEmpty).toList();
  const titles = {'mr', 'mrs', 'ms', 'miss', 'dr', 'eng', 'السيد', 'السيدة', 'أ', 'د', 'م'};
  return parts.firstWhere((p) => !titles.contains(p.toLowerCase().replaceAll('.', '')), orElse: () => full);
}

class _Heading extends StatelessWidget {
  const _Heading(this.text);
  final String text;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(bottom: 10, top: 2),
        child: Text(text, style: Theme.of(context).textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w800)),
      );
}

/// The one dark panel on the screen: who is here, the period's sales counting
/// up, and the last thirty days as a line in the logo's orange.
class _Header extends ConsumerWidget {
  const _Header({required this.name, required this.dash, required this.period});
  final String name;
  final AsyncValue<Map<String, dynamic>>? dash;
  final Period period;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final d = dash?.value;
    final periodLabel = context.tr(switch (period) {
      Period.today => 'today',
      Period.week => 'this_week',
      Period.month => 'this_month',
      Period.year => 'this_year',
    });
    const muted = Color(0xFFB9AFA6);
    return Container(
      padding: const EdgeInsets.fromLTRB(20, 18, 20, 16),
      decoration: BoxDecoration(
        color: Brand.ink900,
        borderRadius: BorderRadius.circular(24),
        border: Border.all(color: Colors.white.withValues(alpha: 0.08)),
        boxShadow: [BoxShadow(color: Brand.ink900.withValues(alpha: 0.18), blurRadius: 24, offset: const Offset(0, 10))],
      ),
      child: Stack(children: [
        PositionedDirectional(
          end: -18,
          top: -10,
          child: Opacity(opacity: 0.10, child: Image.asset('assets/brand/masar-mark.png', height: 110)),
        ),
        Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(context.tr(greetingKey(DateTime.now()), {'name': name}), style: const TextStyle(color: Colors.white, fontSize: 20, fontWeight: FontWeight.w800)),
          const SizedBox(height: 2),
          Text(fmt.date(DateTime.now()), style: const TextStyle(color: muted, fontSize: 13)),
          if (dash != null) ...[
            const SizedBox(height: 18),
            Text('${context.tr('total_sales')} · $periodLabel', style: const TextStyle(color: muted, fontSize: 13)),
            const SizedBox(height: 4),
            if (d == null)
              const SizedBox(height: 38, child: Align(alignment: AlignmentDirectional.centerStart, child: _PulseBar()))
            else
              FittedBox(
                fit: BoxFit.scaleDown,
                alignment: AlignmentDirectional.centerStart,
                child: CountUp(
                  value: toDouble(d['total_sell']),
                  format: fmt.money,
                  style: const TextStyle(color: Colors.white, fontSize: 32, fontWeight: FontWeight.w900, letterSpacing: -0.5),
                ),
              ),
            const SizedBox(height: 12),
            SizedBox(height: 46, child: _Sparkline(points: (d?['sales_last_30_days'] as List?) ?? const [])),
            const SizedBox(height: 10),
            Row(children: [
              _HeaderFigure(label: context.tr('net'), value: d == null ? '—' : fmt.money(toDouble(d['net']))),
              const SizedBox(width: 18),
              _HeaderFigure(label: context.tr('invoice_due'), value: d == null ? '—' : fmt.money(toDouble(d['invoice_due']))),
            ]),
          ],
        ]),
      ]),
    );
  }
}

class _HeaderFigure extends StatelessWidget {
  const _HeaderFigure({required this.label, required this.value});
  final String label;
  final String value;

  @override
  Widget build(BuildContext context) => Flexible(
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(label, style: const TextStyle(color: Color(0xFFB9AFA6), fontSize: 12)),
          Text(value, overflow: TextOverflow.ellipsis, style: const TextStyle(color: Colors.white, fontSize: 15, fontWeight: FontWeight.w800)),
        ]),
      );
}

/// A placeholder bar that breathes while the figure loads.
class _PulseBar extends StatefulWidget {
  const _PulseBar();

  @override
  State<_PulseBar> createState() => _PulseBarState();
}

class _PulseBarState extends State<_PulseBar> with SingleTickerProviderStateMixin {
  late final _c = AnimationController(vsync: this, duration: const Duration(milliseconds: 900))..repeat(reverse: true);

  @override
  void dispose() {
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => FadeTransition(
        opacity: Tween(begin: 0.25, end: 0.6).animate(_c),
        child: Container(width: 170, height: 26, decoration: BoxDecoration(color: Colors.white24, borderRadius: BorderRadius.circular(8))),
      );
}

/// The last thirty days as a line that draws itself, today's point marked.
class _Sparkline extends StatelessWidget {
  const _Sparkline({required this.points});
  final List points;

  @override
  Widget build(BuildContext context) {
    final values = points.map((p) => toDouble((p as Map)['total'])).toList();
    if (values.length < 2) return const SizedBox.shrink();
    final rtl = Directionality.of(context) == TextDirection.rtl;
    return TweenAnimationBuilder<double>(
      tween: Tween(begin: reduceMotion(context) ? 1 : 0, end: 1),
      duration: const Duration(milliseconds: 1100),
      curve: Curves.easeOutCubic,
      builder: (context, t, _) => CustomPaint(size: Size.infinite, painter: _SparkPainter(values, t, rtl)),
    );
  }
}

class _SparkPainter extends CustomPainter {
  _SparkPainter(this.values, this.t, this.rtl);
  final List<double> values;
  final double t;
  final bool rtl;

  @override
  void paint(Canvas canvas, Size size) {
    final maxV = values.fold<double>(0, math.max);
    final n = values.length;
    Offset at(int i) {
      const inset = 6.0; // room for today's dot
      final x = inset + (size.width - inset * 2) * i / (n - 1);
      final y = maxV <= 0 ? size.height - 2 : size.height - 4 - (size.height - 8) * values[i] / maxV;
      // time runs in the reading direction: today at the end of the line
      return Offset(rtl ? size.width - x : x, y);
    }

    final line = Path()..moveTo(at(0).dx, at(0).dy);
    for (var i = 1; i < n; i++) {
      final a = at(i - 1), b = at(i);
      final mid = (a.dx + b.dx) / 2;
      line.cubicTo(mid, a.dy, mid, b.dy, b.dx, b.dy);
    }
    final metric = line.computeMetrics().first;
    final drawn = metric.extractPath(0, metric.length * t);

    final area = Path.from(drawn)
      ..lineTo(metric.getTangentForOffset(metric.length * t)!.position.dx, size.height)
      ..lineTo(at(0).dx, size.height)
      ..close();
    canvas.drawPath(
      area,
      Paint()
        ..shader = LinearGradient(
          begin: Alignment.topCenter,
          end: Alignment.bottomCenter,
          colors: [Brand.brand500.withValues(alpha: 0.35), Brand.brand500.withValues(alpha: 0)],
        ).createShader(Offset.zero & size),
    );
    canvas.drawPath(
      drawn,
      Paint()
        ..color = Brand.brand500
        ..strokeWidth = 2.2
        ..style = PaintingStyle.stroke
        ..strokeCap = StrokeCap.round,
    );
    if (t >= 0.999) {
      canvas.drawCircle(at(n - 1), 4.5, Paint()..color = Brand.brand500);
      canvas.drawCircle(at(n - 1), 2, Paint()..color = Colors.white);
    }
  }

  @override
  bool shouldRepaint(_SparkPainter old) => old.t != t || old.values != values;
}

/// What is the user's own to do today: clock in or out if they are an
/// employee, and decide what waits for them. Nothing shows when there is none.
class _MyDay extends ConsumerWidget {
  const _MyDay();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final hr = ref.watch(meProvider).business.enabledModules.contains('hr') ? ref.watch(hrMeProvider).value : null;
    final waiting = ref.watch(approvalsProvider).value?.length ?? 0;
    return Column(children: [
      if (hr != null && hr.isEmployee)
        _DayCard(
          icon: hr.finished ? Icons.task_alt : Icons.fingerprint,
          title: context.tr(hr.finished ? 'day_done' : hr.working ? 'attendance' : 'not_clocked_in'),
          subtitle: hr.clockIn == null
              ? null
              : hr.working
                  ? context.tr('clocked_in_at', {'time': fmt.time(hr.clockIn)})
                  : '${fmt.time(hr.clockIn)} – ${fmt.time(hr.clockOut)}',
          trailing: hr.finished
              ? const Icon(Icons.chevron_right)
              : hr.working
                  ? OutlinedButton(onPressed: () => punch(context, ref, out: true), child: Text(context.tr('clock_out')))
                  : FilledButton(style: FilledButton.styleFrom(minimumSize: const Size(64, 42)), onPressed: () => punch(context, ref, out: false), child: Text(context.tr('clock_in'))),
          onTap: () => context.push('/attendance'),
        ),
      if (waiting > 0)
        _DayCard(
          icon: Icons.rule,
          title: waiting == 1 ? context.tr('approvals_waiting_one') : context.tr('approvals_waiting', {'n': waiting}),
          trailing: const Icon(Icons.chevron_right),
          onTap: () => context.push('/approvals'),
        ),
    ]);
  }
}

class _DayCard extends StatelessWidget {
  const _DayCard({required this.icon, required this.title, this.subtitle, required this.trailing, required this.onTap});
  final IconData icon;
  final String title;
  final String? subtitle;
  final Widget trailing;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(top: 12),
        child: FadeSlideIn(
          child: Card(
            clipBehavior: Clip.antiAlias,
            child: ListTile(
              onTap: onTap,
              leading: CircleAvatar(backgroundColor: Brand.tint(context), child: Icon(icon, color: Theme.of(context).colorScheme.primary)),
              title: Text(title, style: const TextStyle(fontWeight: FontWeight.w700)),
              subtitle: subtitle == null ? null : Text(subtitle!),
              trailing: trailing,
            ),
          ),
        ),
      );
}

/// The thing done most, across the full width.
class _NewSale extends StatelessWidget {
  const _NewSale();

  @override
  Widget build(BuildContext context) => Pressable(
        onTap: () => context.go('/pos'),
        child: Container(
          padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 14),
          decoration: BoxDecoration(color: Brand.brand600, borderRadius: BorderRadius.circular(18)),
          child: Row(children: [
            const Icon(Icons.point_of_sale, color: Colors.white, size: 26),
            const SizedBox(width: 12),
            Expanded(child: Text(context.tr('new_sale'), style: const TextStyle(color: Colors.white, fontSize: 17, fontWeight: FontWeight.w800))),
            const Icon(Icons.chevron_right, color: Colors.white),
          ]),
        ),
      );
}

class _QuickActions extends ConsumerWidget {
  const _QuickActions();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final me = ref.watch(meProvider);
    final modules = me.business.enabledModules;
    const sales = Color(0xFFC84B16), people = Color(0xFF2F6FAD), stock = Color(0xFF2E7D4F), money = Color(0xFF8A5A00), numbers = Color(0xFF6B4FA0);
    final actions = <(IconData, String, String, Color)>[
      if (me.can('sell.create')) (Icons.account_balance_wallet_outlined, context.tr('register'), '/register', sales),
      if (me.canAny(['customer.view', 'customer.view_own'])) (Icons.group_outlined, context.tr('customers'), '/contacts/customer', people),
      if (me.canAny(['supplier.view', 'supplier.view_own'])) (Icons.local_shipping_outlined, context.tr('suppliers'), '/contacts/supplier', people),
      if (me.canAny(['product.view'])) (Icons.inventory_2_outlined, context.tr('products'), '/products', stock),
      if (me.canAny(['purchase.view', 'purchase.create', 'view_own_purchase'])) (Icons.shopping_cart_outlined, context.tr('purchases'), '/purchases', stock),
      if (me.canAny(['all_expense.access', 'view_own_expense'])) (Icons.payments_outlined, context.tr('expenses'), '/records/expenses', money),
      if (me.can('account.access')) (Icons.account_balance_outlined, context.tr('payment_accounts'), '/accounts', money),
      if (me.canAny(['profit_loss_report.view', 'trending_product_report.view', 'expense_report.view', 'stock_report.view']))
        (Icons.insights_outlined, context.tr('reports'), '/reports', numbers),
      if (modules.contains('crm') && me.canAny(['crm_lead.view_all', 'crm_lead.view_own'])) (Icons.filter_alt_outlined, context.tr('leads'), '/leads', people),
      if (modules.contains('projects') && me.canAny(['project.view_all', 'project.view_own'])) (Icons.folder_open_outlined, context.tr('projects'), '/projects', numbers),
      if (modules.contains('hr') && me.can('attendance.view')) (Icons.schedule, context.tr('attendance'), '/attendance', stock),
      if (modules.contains('hr') && me.canAny(['leave_request.view_all', 'leave_request.view_own'])) (Icons.beach_access_outlined, context.tr('leave'), '/leave', stock),
    ];
    final dark = Theme.of(context).brightness == Brightness.dark;
    return GridView.count(
      crossAxisCount: 4,
      shrinkWrap: true,
      padding: EdgeInsets.zero,
      physics: const NeverScrollableScrollPhysics(),
      mainAxisSpacing: 10,
      crossAxisSpacing: 8,
      childAspectRatio: 0.92,
      children: [
        for (var i = 0; i < actions.length; i++)
          FadeSlideIn(
            index: i + 2,
            child: Pressable(
              onTap: () => context.push(actions[i].$3),
              child: Column(children: [
                Container(
                  width: 58,
                  height: 58,
                  decoration: BoxDecoration(
                    color: actions[i].$4.withValues(alpha: dark ? 0.22 : 0.10),
                    borderRadius: BorderRadius.circular(18),
                    border: Border.all(color: actions[i].$4.withValues(alpha: 0.16)),
                  ),
                  child: Icon(actions[i].$1, color: dark ? Colors.white : actions[i].$4, size: 26),
                ),
                const SizedBox(height: 6),
                Text(actions[i].$2,
                    textAlign: TextAlign.center, maxLines: 2, overflow: TextOverflow.ellipsis, style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 12, height: 1.2)),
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
    final tiles = <(String, String, IconData, Color)>[
      ('total_purchases', 'total_purchase', Icons.shopping_cart_outlined, const Color(0xFF2F6FAD)),
      ('purchase_due', 'purchase_due', Icons.schedule, Brand.danger),
      ('expenses', 'total_expense', Icons.payments_outlined, const Color(0xFF8A5A00)),
      ('sell_returns', 'total_sell_return', Icons.undo, Brand.ink600),
    ];
    final low = data['low_stock_count'];

    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      GridView.count(
        crossAxisCount: 2,
        shrinkWrap: true,
        padding: EdgeInsets.zero,
        physics: const NeverScrollableScrollPhysics(),
        mainAxisSpacing: 10,
        crossAxisSpacing: 10,
        childAspectRatio: 1.65,
        children: [
          for (var i = 0; i < tiles.length; i++)
            FadeSlideIn(
              index: i,
              child: _FigureTile(label: context.tr(tiles[i].$1), value: toDouble(data[tiles[i].$2]), format: fmt.money, icon: tiles[i].$3, color: tiles[i].$4),
            ),
        ],
      ),
      const SizedBox(height: 12),
      FadeSlideIn(
        index: 4,
        child: Section(title: context.tr('sales_last_30'), child: SizedBox(height: 150, child: _Bars(points: (data['sales_last_30_days'] as List? ?? const [])))),
      ),
      if (low is num && low > 0) ...[
        const SizedBox(height: 10),
        FadeSlideIn(
          index: 5,
          child: Pressable(
            onTap: () => context.push('/reports/stock'),
            child: Container(
              padding: const EdgeInsets.all(14),
              decoration: BoxDecoration(
                color: Brand.warning.withValues(alpha: 0.08),
                borderRadius: BorderRadius.circular(18),
                border: Border.all(color: Brand.warning.withValues(alpha: 0.25)),
              ),
              child: Row(children: [
                const Icon(Icons.warning_amber_rounded, color: Brand.warning),
                const SizedBox(width: 10),
                Expanded(child: Text(context.tr('low_stock'), style: const TextStyle(fontWeight: FontWeight.w700))),
                Text('$low', style: const TextStyle(fontWeight: FontWeight.w900, fontSize: 18, color: Brand.warning)),
                const Icon(Icons.chevron_right, color: Brand.warning),
              ]),
            ),
          ),
        ),
      ],
    ]);
  }
}

class _FiguresSkeleton extends StatelessWidget {
  const _FiguresSkeleton();

  @override
  Widget build(BuildContext context) => Shimmer(
        child: Column(children: [
          GridView.count(
            crossAxisCount: 2,
            shrinkWrap: true,
            padding: EdgeInsets.zero,
            physics: const NeverScrollableScrollPhysics(),
            mainAxisSpacing: 10,
            crossAxisSpacing: 10,
            childAspectRatio: 1.65,
            children: List.generate(4, (_) => const Bone(radius: 18, height: double.infinity)),
          ),
          const SizedBox(height: 12),
          const Bone(height: 200, radius: 18),
        ]),
      );
}

class _FigureTile extends StatelessWidget {
  const _FigureTile({required this.label, required this.value, required this.format, required this.icon, required this.color});
  final String label;
  final double value;
  final String Function(double) format;
  final IconData icon;
  final Color color;

  @override
  Widget build(BuildContext context) {
    return Card(
      margin: EdgeInsets.zero,
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, mainAxisAlignment: MainAxisAlignment.spaceBetween, children: [
          Row(children: [
            Container(
              width: 30,
              height: 30,
              decoration: BoxDecoration(color: color.withValues(alpha: 0.12), borderRadius: BorderRadius.circular(10)),
              child: Icon(icon, size: 17, color: Brand.tone(context, color)),
            ),
            const SizedBox(width: 8),
            Expanded(
              child: Text(label, overflow: TextOverflow.ellipsis, style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant, fontSize: 13)),
            ),
          ]),
          FittedBox(
            fit: BoxFit.scaleDown,
            alignment: AlignmentDirectional.centerStart,
            child: CountUp(value: value, format: format, style: const TextStyle(fontWeight: FontWeight.w900, fontSize: 19)),
          ),
        ]),
      ),
    );
  }
}

/// Daily sales as bars that grow in, today on the trailing edge.
class _Bars extends StatelessWidget {
  const _Bars({required this.points});
  final List points;

  @override
  Widget build(BuildContext context) {
    final values = points.map((p) => toDouble((p as Map)['total'])).toList();
    final maxV = values.fold<double>(0, math.max);
    if (maxV <= 0) return Center(child: Text(context.tr('nothing_here')));
    return TweenAnimationBuilder<double>(
      tween: Tween(begin: reduceMotion(context) ? 1 : 0, end: 1),
      duration: const Duration(milliseconds: 800),
      curve: Curves.easeOutCubic,
      builder: (context, t, _) => Row(crossAxisAlignment: CrossAxisAlignment.end, children: [
        for (var i = 0; i < values.length; i++)
          Expanded(
            child: Tooltip(
              message: '${(points[i] as Map)['date']}',
              child: Container(
                margin: const EdgeInsets.symmetric(horizontal: 1.5),
                height: math.max(2, 140 * values[i] / maxV * t),
                decoration: BoxDecoration(
                  color: i == values.length - 1 ? Brand.brand600 : Brand.brand500.withValues(alpha: 0.4),
                  borderRadius: const BorderRadius.vertical(top: Radius.circular(4)),
                ),
              ),
            ),
          ),
      ]),
    );
  }
}
