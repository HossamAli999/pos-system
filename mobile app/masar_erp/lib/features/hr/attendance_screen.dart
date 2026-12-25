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
import '../../core/widgets/fields.dart';
import '../../core/widgets/motion.dart';
import '../../core/widgets/paged_list.dart';
import '../../core/widgets/record_list.dart';
import 'hr_data.dart';

/// The user's own clock and log; with attendance.view, everyone's log too.
class AttendanceScreen extends ConsumerWidget {
  const AttendanceScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final me = ref.watch(meProvider);
    final value = ref.watch(hrMeProvider);
    return Scaffold(
      appBar: AppBar(
        title: Text(context.tr('attendance')),
        actions: [
          IconButton(icon: const Icon(Icons.beach_access_outlined), tooltip: context.tr('leave_requests'), onPressed: () => context.push('/leave')),
          if (me.can('attendance.view'))
            Padding(
              padding: const EdgeInsetsDirectional.only(end: 8),
              child: TextButton.icon(
                icon: const Icon(Icons.groups_outlined),
                label: Text(context.tr('team')),
                onPressed: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const TeamAttendanceScreen())),
              ),
            ),
        ],
      ),
      body: AsyncBody(
        value: value,
        onRetry: () => ref.invalidate(hrMeProvider),
        data: (hr) => hr.isEmployee
            ? _Mine(hr: hr)
            : EmptyState(
                icon: Icons.badge_outlined,
                message: context.tr('not_an_employee'),
                action: me.can('attendance.view')
                    ? OutlinedButton(
                        onPressed: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const TeamAttendanceScreen())),
                        child: Text(context.tr('team')))
                    : null,
              ),
      ),
    );
  }
}

class _Mine extends ConsumerWidget {
  const _Mine({required this.hr});
  final HrMe hr;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final api = ref.watch(apiProvider);
    final fmt = ref.watch(fmtProvider);
    final month = (hr.data['month'] as Map).cast<String, dynamic>();
    return NestedScrollView(
      headerSliverBuilder: (context, _) => [
        SliverPadding(
          padding: const EdgeInsets.fromLTRB(12, 8, 12, 0),
          sliver: SliverList.list(children: [
            _ClockCard(hr: hr),
            const SizedBox(height: 12),
            Row(children: [
              _Figure(context.tr('days_present'), fmt.number(toDouble(month['days']), decimals: 0)),
              const SizedBox(width: 8),
              _Figure(context.tr('hours_worked'), fmt.number(toDouble(month['hours']), decimals: 1)),
              const SizedBox(width: 8),
              _Figure(context.tr('late_days'), fmt.number(toDouble(month['late']), decimals: 0), warn: toDouble(month['late']) > 0),
            ]),
            Padding(
              padding: const EdgeInsets.fromLTRB(4, 18, 4, 6),
              child: Text(context.tr('my_log'), style: Theme.of(context).textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w800)),
            ),
          ]),
        ),
      ],
      body: PagedList<Map<String, dynamic>>(
        filterKey: '${hr.log}',
        fetch: (page) async => PageResult.fromJson(await api.get('/hr/attendance', query: {'mine': 1, 'page': page}), (j) => j),
        empty: EmptyState(icon: Icons.schedule, message: context.tr('no_attendance')),
        itemBuilder: (context, l) => _LogTile(log: l),
      ),
    );
  }
}

class _Figure extends StatelessWidget {
  const _Figure(this.label, this.value, {this.warn = false});
  final String label;
  final String value;
  final bool warn;

  @override
  Widget build(BuildContext context) => Expanded(
        child: Card(
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 12),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(value,
                  style: Theme.of(context).textTheme.titleLarge?.copyWith(
                      fontWeight: FontWeight.w800, color: warn ? Brand.tone(context, Brand.warning) : null)),
              Text(label, maxLines: 1, overflow: TextOverflow.ellipsis, style: Theme.of(context).textTheme.bodySmall),
            ]),
          ),
        ),
      );
}

/// The dark panel with the running time inside a ring that fills over an
/// eight hour day, and the one button that fits the moment.
class _ClockCard extends ConsumerStatefulWidget {
  const _ClockCard({required this.hr});
  final HrMe hr;

  @override
  ConsumerState<_ClockCard> createState() => _ClockCardState();
}

class _ClockCardState extends ConsumerState<_ClockCard> {
  bool _busy = false;

  Future<void> _punch() async {
    setState(() => _busy = true);
    await punch(context, ref, out: widget.hr.working);
    if (mounted) setState(() => _busy = false);
  }

  @override
  Widget build(BuildContext context) {
    final fmt = ref.watch(fmtProvider);
    final hr = widget.hr;
    const muted = Color(0xFFB9AFA6);
    return Container(
      padding: const EdgeInsets.fromLTRB(20, 24, 20, 20),
      decoration: BoxDecoration(
        color: Brand.ink900,
        borderRadius: BorderRadius.circular(24),
        border: Border.all(color: Colors.white.withValues(alpha: 0.08)),
      ),
      child: Column(children: [
        Ticking(
          running: hr.working,
          builder: (context) {
            final worked = hr.finished ? Duration(minutes: (toDouble(hr.log?['total_hours']) * 60).round()) : hr.elapsed;
            return SizedBox(
              width: 184,
              height: 184,
              child: TweenAnimationBuilder<double>(
                tween: Tween(begin: 0, end: hr.clockIn == null ? 0 : math.min(1, worked.inSeconds / (8 * 3600))),
                duration: reduceMotion(context) ? Duration.zero : const Duration(milliseconds: 900),
                curve: Curves.easeOutCubic,
                builder: (context, v, child) => CustomPaint(painter: _RingPainter(v, hr.finished ? const Color(0xFF6FCF97) : Brand.brand500), child: child),
                child: Center(
                  child: Column(mainAxisSize: MainAxisSize.min, children: [
                    if (hr.clockIn == null)
                      const Icon(Icons.fingerprint, size: 64, color: muted)
                    else
                      Directionality(
                        textDirection: TextDirection.ltr,
                        child: Text(clockText(worked, seconds: hr.working),
                            style: const TextStyle(
                                color: Colors.white, fontSize: 34, fontWeight: FontWeight.w900, fontFeatures: [FontFeature.tabularFigures()])),
                      ),
                    if (hr.finished) Text(context.tr('day_done'), style: const TextStyle(color: muted, fontSize: 13)),
                  ]),
                ),
              ),
            );
          },
        ),
        const SizedBox(height: 16),
        Text(
          hr.clockIn == null
              ? context.tr('not_clocked_in')
              : hr.working
                  ? context.tr('clocked_in_at', {'time': fmt.time(hr.clockIn)})
                  : '${fmt.time(hr.clockIn)}  –  ${fmt.time(hr.clockOut)}',
          style: const TextStyle(color: muted, fontSize: 14),
        ),
        if (!hr.finished) ...[
          const SizedBox(height: 16),
          SizedBox(
            width: double.infinity,
            child: FilledButton.icon(
              style: hr.working
                  ? FilledButton.styleFrom(backgroundColor: Colors.white, foregroundColor: Brand.ink900, minimumSize: const Size.fromHeight(54))
                  : FilledButton.styleFrom(minimumSize: const Size.fromHeight(54)),
              icon: Icon(hr.working ? Icons.logout : Icons.login),
              label: Text(context.tr(hr.working ? 'clock_out' : 'clock_in')),
              onPressed: _busy ? null : _punch,
            ),
          ),
        ],
      ]),
    );
  }
}

class _RingPainter extends CustomPainter {
  _RingPainter(this.value, this.color);
  final double value;
  final Color color;

  @override
  void paint(Canvas canvas, Size size) {
    final rect = Offset.zero & size;
    final ring = Paint()
      ..style = PaintingStyle.stroke
      ..strokeWidth = 10
      ..strokeCap = StrokeCap.round;
    canvas.drawArc(rect.deflate(6), 0, math.pi * 2, false, ring..color = Colors.white.withValues(alpha: 0.10));
    if (value > 0) canvas.drawArc(rect.deflate(6), -math.pi / 2, math.pi * 2 * value, false, ring..color = color);
  }

  @override
  bool shouldRepaint(_RingPainter old) => old.value != value || old.color != color;
}

class _LogTile extends ConsumerWidget {
  const _LogTile({required this.log, this.name});
  final Map<String, dynamic> log;
  final String? name;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final date = Fmt.parse(log['date']);
    final cin = Fmt.parse(log['clock_in']);
    final cout = Fmt.parse(log['clock_out']);
    final times = cin == null ? '' : '${fmt.time(cin)}  –  ${cout == null ? context.tr('now') : fmt.time(cout)}';
    return ListTile(
      leading: Container(
        width: 44,
        height: 44,
        alignment: Alignment.center,
        decoration: BoxDecoration(color: Brand.tint(context), borderRadius: BorderRadius.circular(12)),
        child: Text('${date?.day ?? ''}', style: TextStyle(fontSize: 18, fontWeight: FontWeight.w800, color: Theme.of(context).colorScheme.primary)),
      ),
      title: Text(name ?? fmt.date(date), style: const TextStyle(fontWeight: FontWeight.w700)),
      subtitle: Text([if (name != null) fmt.date(date), if (times.isNotEmpty) times].join('\n')),
      trailing: TileEnd(children: [
        if (log['total_hours'] != null)
          Text(context.tr('hours_short', {'n': fmt.qty(toDouble(log['total_hours']))}), style: const TextStyle(fontWeight: FontWeight.w800)),
        const SizedBox(height: 4),
        StatusChip('${log['status']}', label: '${log['status_label']}'),
      ]),
    );
  }
}

class TeamAttendanceScreen extends StatefulWidget {
  const TeamAttendanceScreen({super.key});

  @override
  State<TeamAttendanceScreen> createState() => _TeamAttendanceScreenState();
}

class _TeamAttendanceScreenState extends State<TeamAttendanceScreen> {
  DateTime? _day = DateTime.now();

  @override
  Widget build(BuildContext context) {
    final day = _day == null ? null : Fmt.apiDate(_day!);
    return RecordListScreen(
      title: context.tr('attendance'),
      path: '/hr/attendance',
      searchHint: context.tr('search_employee'),
      emptyIcon: Icons.schedule,
      filters: {'start_date': day, 'end_date': day},
      filterBar: Padding(
        padding: const EdgeInsets.fromLTRB(12, 4, 12, 8),
        child: DateField(label: context.tr('date'), value: _day, clearable: true, onChanged: (d) => setState(() => _day = d)),
      ),
      itemBuilder: (context, l, _) => _LogTile(log: l, name: '${l['employee']}'),
    );
  }
}
