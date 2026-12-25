import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/fields.dart';

/// The user's own employee record: today's log, this month and leave balances.
class HrMe {
  HrMe(this.data) : _at = DateTime.now();
  final Map<String, dynamic> data;
  final DateTime _at;

  Map<String, dynamic>? get log => (data['log'] as Map?)?.cast<String, dynamic>();
  bool get isEmployee => data['employee'] != null;
  DateTime? get clockIn => Fmt.parse(log?['clock_in']);
  DateTime? get clockOut => Fmt.parse(log?['clock_out']);
  bool get working => clockIn != null && clockOut == null;
  bool get finished => clockIn != null && clockOut != null;
  List<Map<String, dynamic>> get balances => ((data['balances'] as List?) ?? const []).cast<Map<String, dynamic>>();

  /// How long since clocking in, by the business's clock and not the phone's.
  Duration get elapsed {
    final server = Fmt.parse(data['now']);
    if (server == null || clockIn == null) return Duration.zero;
    final d = server.difference(clockIn!) + DateTime.now().difference(_at);
    return d.isNegative ? Duration.zero : d;
  }
}

final hrMeProvider = FutureProvider.autoDispose<HrMe>((ref) async {
  final res = await ref.watch(apiProvider).get('/hr/me');
  return HrMe((res['data'] as Map).cast<String, dynamic>());
});

/// Clocks in, or out after asking. Refreshes [hrMeProvider] when done.
Future<bool> punch(BuildContext context, WidgetRef ref, {required bool out}) async {
  if (out && !await confirm(context, context.tr('clock_out_confirm'), yes: context.tr('clock_out'))) return false;
  try {
    final res = await ref.read(apiProvider).post(out ? '/hr/clock-out' : '/hr/clock-in');
    ref.invalidate(hrMeProvider);
    if (context.mounted) showDone(context, '${res['message']}');
    return true;
  } catch (e) {
    if (context.mounted) showError(context, e);
    return false;
  }
}

/// Rebuilds every second while [running], for a clock that moves.
class Ticking extends StatefulWidget {
  const Ticking({super.key, required this.running, required this.builder});
  final bool running;
  final WidgetBuilder builder;

  @override
  State<Ticking> createState() => _TickingState();
}

class _TickingState extends State<Ticking> {
  Timer? _t;

  void _set() {
    _t?.cancel();
    if (widget.running) _t = Timer.periodic(const Duration(seconds: 1), (_) => setState(() {}));
  }

  @override
  void initState() {
    super.initState();
    _set();
  }

  @override
  void didUpdateWidget(covariant Ticking old) {
    super.didUpdateWidget(old);
    if (old.running != widget.running) _set();
  }

  @override
  void dispose() {
    _t?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => widget.builder(context);
}

/// 7:05:09
String clockText(Duration d, {bool seconds = true}) {
  String two(int n) => n.toString().padLeft(2, '0');
  return '${d.inHours}:${two(d.inMinutes % 60)}${seconds ? ':${two(d.inSeconds % 60)}' : ''}';
}
