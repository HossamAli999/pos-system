import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/lookups.dart';
import '../../core/providers.dart';
import '../../core/theme.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/fields.dart';
import '../../core/widgets/paged_list.dart';
import '../../core/widgets/record_list.dart';
import 'hr_data.dart';

/// Leave balances and requests: the user's own, and everyone's for whoever
/// may see and decide them.
class LeaveScreen extends ConsumerStatefulWidget {
  const LeaveScreen({super.key});

  @override
  ConsumerState<LeaveScreen> createState() => _LeaveScreenState();
}

class _LeaveScreenState extends ConsumerState<LeaveScreen> {
  bool? _team;
  String _status = '';
  int _reload = 0;

  void _refresh() {
    ref.invalidate(hrMeProvider);
    setState(() => _reload++);
  }

  Future<void> _act(String path, [Object? body]) async {
    try {
      final res = await ref.read(apiProvider).post(path, body);
      if (mounted) showDone(context, '${res['message']}');
      _refresh();
    } catch (e) {
      if (mounted) showError(context, e);
    }
  }

  @override
  Widget build(BuildContext context) {
    final me = ref.watch(meProvider);
    final hr = ref.watch(hrMeProvider);
    final api = ref.watch(apiProvider);
    final employee = hr.value?.isEmployee ?? false;
    final all = me.can('leave_request.view_all');
    // until the user picks: an employee starts from their own, a manager who is not one from everyone's
    final team = all && (_team ?? !employee);
    return Scaffold(
      appBar: AppBar(title: Text(context.tr('leave_requests'))),
      floatingActionButton: employee || all
          ? FloatingActionButton.extended(
              icon: const Icon(Icons.add),
              label: Text(context.tr('request_leave')),
              onPressed: () async {
                if (await openForm(context, LeaveForm(balances: hr.value?.balances ?? const [])) == true) _refresh();
              },
            )
          : null,
      body: hr.isLoading && !hr.hasValue
          ? const SkeletonBlockBody()
          : Column(children: [
              if (all && employee)
                Padding(
                  padding: const EdgeInsets.fromLTRB(12, 4, 12, 8),
                  child: SizedBox(
                    width: double.infinity,
                    child: SegmentedButton<bool>(
                      showSelectedIcon: false,
                      segments: [
                        ButtonSegment(value: false, label: Text(context.tr('mine'))),
                        ButtonSegment(value: true, label: Text(context.tr('team'))),
                      ],
                      selected: {team},
                      onSelectionChanged: (v) => setState(() => _team = v.first),
                    ),
                  ),
                ),
              if (!team && (hr.value?.balances.isNotEmpty ?? false)) _Balances(hr.value!.balances),
              FilterChips(
                options: [('', context.tr('all')), for (final s in ['pending', 'approved', 'rejected', 'cancelled']) (s, context.tr(s))],
                value: _status,
                onChanged: (v) => setState(() => _status = v),
              ),
              Expanded(
                child: PagedList<Map<String, dynamic>>(
                  filterKey: '$team|$_status|$_reload',
                  fetch: (page) async => PageResult.fromJson(
                      await api.get('/hr/leave-requests', query: {'mine': team ? null : 1, 'status': _status, 'page': page}), (j) => j),
                  empty: EmptyState(icon: Icons.beach_access_outlined, message: context.tr('no_leave')),
                  itemBuilder: (context, r) => _LeaveCard(
                    row: r,
                    showName: team,
                    onDecide: (action) => _act('/hr/leave-requests/${r['id']}/decide', {'action': action}),
                    onCancel: () async {
                      if (await confirm(context, context.tr('cancel_request_confirm'), yes: context.tr('cancel_request'), no: context.tr('keep'), danger: true)) {
                        _act('/hr/leave-requests/${r['id']}/cancel');
                      }
                    },
                  ),
                ),
              ),
            ]),
    );
  }
}

/// The skeleton without its own scaffold padding, while the balances load.
class SkeletonBlockBody extends StatelessWidget {
  const SkeletonBlockBody({super.key});

  @override
  Widget build(BuildContext context) => AsyncBody<void>(value: const AsyncLoading(), data: (_) => const SizedBox());
}

class _Balances extends ConsumerWidget {
  const _Balances(this.rows);
  final List<Map<String, dynamic>> rows;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    return SizedBox(
      height: 124,
      child: ListView.separated(
        scrollDirection: Axis.horizontal,
        padding: const EdgeInsets.fromLTRB(12, 4, 12, 8),
        itemCount: rows.length,
        separatorBuilder: (_, _) => const SizedBox(width: 10),
        itemBuilder: (context, i) {
          final b = rows[i];
          final left = b['left'] == null ? null : toDouble(b['left']);
          final total = toDouble(b['total']);
          return SizedBox(
            width: rows.length == 1 ? MediaQuery.sizeOf(context).width - 24 : 196,
            child: Card(
              child: Padding(
                padding: const EdgeInsets.all(14),
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Text('${b['name']}', maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontWeight: FontWeight.w700)),
                  const Spacer(),
                  if (left == null) ...[
                    Text(context.tr('no_limit'), style: Theme.of(context).textTheme.bodySmall),
                    Text(context.tr('days_used', {'n': fmt.qty(toDouble(b['used']))}), style: const TextStyle(fontWeight: FontWeight.w800)),
                  ] else ...[
                    Text(context.tr('days_left', {'n': fmt.qty(left), 'total': fmt.qty(total)}), style: const TextStyle(fontWeight: FontWeight.w800)),
                    const SizedBox(height: 8),
                    ProgressBar(value: total <= 0 ? 0 : left / total, height: 6, color: left <= 0 ? Brand.danger : Brand.brand500),
                  ],
                ]),
              ),
            ),
          );
        },
      ),
    );
  }
}

class _LeaveCard extends ConsumerWidget {
  const _LeaveCard({required this.row, required this.showName, required this.onDecide, required this.onCancel});
  final Map<String, dynamic> row;
  final bool showName;
  final ValueChanged<String> onDecide;
  final VoidCallback onCancel;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final reason = '${row['reason'] ?? ''}';
    final from = fmt.date(Fmt.parse(row['start_date'])), to = fmt.date(Fmt.parse(row['end_date']));
    return Padding(
      padding: const EdgeInsets.all(14),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Row(children: [
          Expanded(
            child: Text(showName ? '${row['employee']}' : '${row['leave_type']}', style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 15)),
          ),
          StatusChip('${row['status']}', label: '${row['status_label']}'),
        ]),
        const SizedBox(height: 6),
        Text(
          [
            if (showName) '${row['leave_type']}',
            context.tr('days_n', {'n': fmt.qty(toDouble(row['days']))}),
            from == to ? from : '$from – $to',
          ].join('  ·  '),
          style: Theme.of(context).textTheme.bodyMedium,
        ),
        if (reason.isNotEmpty)
          Padding(padding: const EdgeInsets.only(top: 6), child: Text(reason, style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant))),
        if (row['can_decide'] == true)
          Padding(
            padding: const EdgeInsets.only(top: 12),
            child: Row(children: [
              Expanded(child: FilledButton(onPressed: () => onDecide('approved'), child: Text(context.tr('approve')))),
              const SizedBox(width: 8),
              Expanded(
                child: OutlinedButton(
                  style: OutlinedButton.styleFrom(minimumSize: const Size(64, 50), foregroundColor: Brand.tone(context, Brand.danger)),
                  onPressed: () => onDecide('rejected'),
                  child: Text(context.tr('reject')),
                ),
              ),
            ]),
          ),
        if (row['can_cancel'] == true && row['mine'] == true)
          Align(
            alignment: AlignmentDirectional.centerEnd,
            child: TextButton(onPressed: onCancel, child: Text(context.tr('cancel_request'))),
          ),
      ]),
    );
  }
}

final _leaveFormProvider = FutureProvider.autoDispose<Map<String, dynamic>>((ref) async {
  final res = await ref.watch(apiProvider).get('/hr/leave-form');
  return (res['data'] as Map).cast<String, dynamic>();
});

class LeaveForm extends ConsumerStatefulWidget {
  const LeaveForm({super.key, required this.balances});
  final List<Map<String, dynamic>> balances;

  @override
  ConsumerState<LeaveForm> createState() => _LeaveFormState();
}

class _LeaveFormState extends ConsumerState<LeaveForm> {
  int? _employee;
  int? _type;
  DateTime? _from;
  DateTime? _to;
  final _reason = TextEditingController();
  bool _busy = false;

  int get _days => _from == null || _to == null ? 0 : DateTime.utc(_to!.year, _to!.month, _to!.day).difference(DateTime.utc(_from!.year, _from!.month, _from!.day)).inDays + 1;

  @override
  void dispose() {
    _reason.dispose();
    super.dispose();
  }

  Future<void> _save(bool self) async {
    if (_type == null || _from == null || _to == null || (!self && _employee == null)) {
      showError(context, context.tr('leave_incomplete'));
      return;
    }
    if (_days < 1) {
      showError(context, context.tr('dates_reversed'));
      return;
    }
    setState(() => _busy = true);
    try {
      await ref.read(apiProvider).post('/hr/leave-requests', {
        'employee_id': _employee,
        'leave_type_id': _type,
        'start_date': Fmt.apiDate(_from!),
        'end_date': Fmt.apiDate(_to!),
        'reason': _reason.text,
      });
      if (mounted) Navigator.pop(context, true);
    } catch (e) {
      if (mounted) showError(context, e);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final fmt = ref.watch(fmtProvider);
    final form = ref.watch(_leaveFormProvider);
    return Scaffold(
      appBar: AppBar(title: Text(context.tr('request_leave'))),
      body: AsyncBody(
        value: form,
        onRetry: () => ref.invalidate(_leaveFormProvider),
        data: (d) {
          final types = listOf(d, 'leave_types');
          final employees = listOf(d, 'employees');
          final self = d['employee_id'] != null;
          if (types.isEmpty) return EmptyState(icon: Icons.beach_access_outlined, message: context.tr('no_leave_types'));
          // the balance shown is the user's own, for this year
          final balance = _employee == null || _employee == d['employee_id']
              ? widget.balances.where((b) => b['leave_type_id'] == _type && b['left'] != null).firstOrNull
              : null;
          final left = toDouble(balance?['left']);
          final over = balance != null && _days > left && _from?.year == DateTime.now().year;
          return ListView(padding: const EdgeInsets.all(12), children: [
            Section(
              child: Column(children: [
                if (employees.isNotEmpty) ...[
                  PickField(
                    label: context.tr('employee'),
                    items: employees,
                    value: _employee,
                    none: self ? context.tr('myself') : null,
                    onChanged: (v) => setState(() => _employee = v),
                  ),
                  const SizedBox(height: 12),
                ],
                PickField(label: context.tr('leave_type'), items: types, value: _type, onChanged: (v) => setState(() => _type = v)),
                const SizedBox(height: 12),
                Row(children: [
                  Expanded(
                    child: DateField(
                      label: context.tr('from_date'),
                      value: _from,
                      onChanged: (v) => setState(() {
                        _from = v;
                        if (_to == null || _to!.isBefore(v!)) _to = v;
                      }),
                    ),
                  ),
                  const SizedBox(width: 10),
                  Expanded(child: DateField(label: context.tr('to_date'), value: _to, first: _from, onChanged: (v) => setState(() => _to = v))),
                ]),
                if (_days > 0)
                  Padding(
                    padding: const EdgeInsets.only(top: 12),
                    child: Row(children: [
                      Text(context.tr('days_n', {'n': _days}), style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 16)),
                      const Spacer(),
                      if (balance != null)
                        Flexible(
                          child: Text(
                            over
                                ? context.tr('over_balance', {'n': fmt.qty(left)})
                                : context.tr('days_left', {'n': fmt.qty(left), 'total': fmt.qty(toDouble(balance['total']))}),
                            textAlign: TextAlign.end,
                            style: TextStyle(color: over ? Brand.tone(context, Brand.danger) : Theme.of(context).colorScheme.onSurfaceVariant),
                          ),
                        ),
                    ]),
                  ),
              ]),
            ),
            Section(child: TextField(controller: _reason, maxLines: 3, decoration: InputDecoration(labelText: context.tr('reason')))),
            const SizedBox(height: 8),
            SaveButton(busy: _busy, onPressed: () => _save(self), label: context.tr('request_leave')),
          ]);
        },
      ),
    );
  }
}
