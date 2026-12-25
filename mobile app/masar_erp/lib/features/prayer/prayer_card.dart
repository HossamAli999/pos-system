import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/l10n/strings.dart';
import '../../core/theme.dart';
import '../../core/widgets/paged_list.dart';
import 'adhan_alerts.dart';
import 'prayer_times.dart';

/// The next prayer with the time left to it, and the day's five.
class PrayerCard extends ConsumerStatefulWidget {
  const PrayerCard({super.key});

  @override
  ConsumerState<PrayerCard> createState() => _PrayerCardState();
}

class _PrayerCardState extends ConsumerState<PrayerCard> {
  late final Timer _tick;
  late final AppLifecycleListener _lifecycle;
  var _asked = DateTime.now();

  @override
  void initState() {
    super.initState();
    _tick = Timer.periodic(const Duration(seconds: 15), (_) => setState(() {}));
    // an app left open for days still gets the coming ones
    _lifecycle = AppLifecycleListener(onResume: () {
      if (DateTime.now().difference(_asked) < const Duration(hours: 6)) return;
      _asked = DateTime.now();
      ref.invalidate(prayerTimesProvider);
    });
  }

  @override
  void dispose() {
    _tick.cancel();
    _lifecycle.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final times = ref.watch(prayerTimesProvider).value;
    ref.watch(adhanScheduleProvider);
    final now = DateTime.now();
    final next = times?.next(now);
    if (times == null || !times.enabled || next == null) return const SizedBox.shrink();

    final twelve = ref.watch(meProvider).business.timeFormat == 12;
    final alerts = ref.watch(adhanAlertsProvider);
    final scheme = Theme.of(context).colorScheme;
    final minutes = (next.at.difference(now).inSeconds / 60).ceil();
    final left = '${minutes ~/ 60}:${(minutes % 60).toString().padLeft(2, '0')}';

    return Padding(
      padding: const EdgeInsets.only(top: 14),
      child: RowCard(
        child: Padding(
          padding: const EdgeInsetsDirectional.fromSTEB(14, 8, 6, 12),
          child: Column(children: [
            Row(children: [
              const Icon(Icons.mosque_outlined, color: Brand.brand500),
              const SizedBox(width: 10),
              Expanded(
                child: Text.rich(
                  TextSpan(children: [
                    TextSpan(text: next.name, style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 16)),
                    TextSpan(text: '  ${context.tr('in_time', {'time': left})}', style: TextStyle(color: scheme.onSurfaceVariant)),
                  ]),
                  overflow: TextOverflow.ellipsis,
                ),
              ),
              if (times.city != null) Text(times.city!, style: TextStyle(color: scheme.onSurfaceVariant, fontSize: 13)),
              if (adhanAlertsSupported)
                IconButton(
                  icon: Icon(alerts ? Icons.notifications_active_outlined : Icons.notifications_off_outlined),
                  tooltip: context.tr('adhan_alerts'),
                  onPressed: () => ref.read(adhanAlertsProvider.notifier).set(!alerts),
                )
              else
                const SizedBox(width: 8, height: 40),
            ]),
            const SizedBox(height: 6),
            Padding(
              padding: const EdgeInsetsDirectional.only(end: 8),
              child: Row(children: [
                for (final t in times.day(now).where((t) => t.isPrayer))
                  Expanded(child: _Time(time: t, label: clock(t.time, twelve: twelve), next: t.at == next.at, past: !t.at.isAfter(now))),
              ]),
            ),
          ]),
        ),
      ),
    );
  }
}

/// HH:mm as the business writes times; without AM/PM, which the prayer tells.
String clock(String hm, {required bool twelve}) {
  if (!twelve) return hm;
  final [hour, minute] = hm.split(':');
  final h = int.parse(hour) % 12;
  return '${h == 0 ? 12 : h}:$minute';
}

class _Time extends StatelessWidget {
  const _Time({required this.time, required this.label, required this.next, required this.past});
  final PrayerTime time;
  final String label;
  final bool next;
  final bool past;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final color = next ? scheme.primary : (past ? scheme.onSurfaceVariant.withValues(alpha: 0.7) : scheme.onSurface);
    return Container(
      padding: const EdgeInsets.symmetric(vertical: 8, horizontal: 2),
      decoration: BoxDecoration(color: next ? scheme.primary.withValues(alpha: 0.12) : null, borderRadius: BorderRadius.circular(12)),
      child: Column(children: [
        FittedBox(fit: BoxFit.scaleDown, child: Text(time.name, style: TextStyle(color: color, fontSize: 12.5))),
        const SizedBox(height: 2),
        FittedBox(fit: BoxFit.scaleDown, child: Text(label, style: TextStyle(color: color, fontSize: 14, fontWeight: FontWeight.w800))),
      ]),
    );
  }
}
