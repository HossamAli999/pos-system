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
import '../../core/widgets/fields.dart';
import '../../core/widgets/paged_list.dart';
import '../home/home_screen.dart' show Period, rangeOf;
import '../records/record_data.dart';
import '../records/record_screen.dart';
import '../records/records_screen.dart';

/// One report as the server describes it: a period, filters, the figures on
/// top and the rows under them.
class ReportScreen extends ConsumerStatefulWidget {
  const ReportScreen({super.key, required this.report});
  final String report;

  @override
  ConsumerState<ReportScreen> createState() => _ReportScreenState();
}

class _ReportScreenState extends ConsumerState<ReportScreen> {
  Json? _info;
  List<Json> _summary = const [];
  List<Json> _sections = const [];
  bool _more = false;
  final Json _filters = {};
  Period? _period = Period.month;
  DateTimeRange? _dates;
  String _q = '';
  Timer? _t;

  @override
  void dispose() {
    _t?.cancel();
    super.dispose();
  }

  List<Json> get _fields => rowsOf(_info?['filters']);
  Json? get _view => _fields.where((f) => f['key'] == 'view').firstOrNull;
  bool get _until => _info?['dates'] == 'until';

  Json get _query {
    final (start, end) = _dates != null ? (_dates!.start, _dates!.end) : rangeOf(_period!);
    return {..._filters, 'start_date': Fmt.apiDate(start), 'end_date': Fmt.apiDate(end), 'q': _q};
  }

  Future<PageResult<Json>> _fetch(int page) async {
    final res = await ref.read(apiProvider).get('/reports/show/${widget.report}', query: {..._query, 'page': page});
    if (mounted && page == 1) {
      setState(() {
        _info = (res['report'] as Map).cast<String, dynamic>();
        _summary = rowsOf(res['summary']);
        _sections = rowsOf(res['sections']);
        _more = _info!['partial'] == true;
      });
    }
    return PageResult.fromJson(res, (j) => j);
  }

  Future<void> _pickDates() async {
    if (_until) {
      final d = await showDatePicker(context: context, firstDate: DateTime(2000), lastDate: DateTime(2100), initialDate: _dates?.end ?? DateTime.now());
      if (d != null) setState(() => _dates = DateTimeRange(start: DateTime(2000), end: d));
      return;
    }
    final d = await showDateRangePicker(context: context, firstDate: DateTime(2000), lastDate: DateTime(2100), initialDateRange: _dates);
    if (d != null) {
      setState(() {
        _dates = d;
        _period = null;
      });
    }
  }

  Future<void> _openFilters() async {
    final res = await openFilters(context, ref, fields: _fields.where((f) => f['key'] != 'view').toList(), values: _filters);
    if (res == null || !mounted) return;
    final view = _filters['view'];
    setState(() {
      _filters
        ..clear()
        ..addAll(res.$1);
      if (view != null) _filters['view'] = view;
    });
  }

  void _open(Json row) {
    final cells = rowsOf(row['cells']);
    final route = row['route'] as String?;
    if (cells.isEmpty) {
      if (route != null) context.push(route);
      return;
    }
    final fmt = ref.read(fmtProvider);
    formSheet<void>(context, title: '${row['title'] ?? ''}', children: (c, _) => [
          for (final r in cells) InfoRow('${r['label']}', showValue(fmt, r['value'], r['type'] as String?), bold: r['type'] == 'money'),
          if (route != null) ...[
            const SizedBox(height: 14),
            FilledButton.icon(
              icon: const Icon(Icons.open_in_new),
              label: Text(context.tr('open_document')),
              onPressed: () {
                Navigator.pop(c);
                context.push(route);
              },
            ),
          ],
        ]);
  }

  @override
  Widget build(BuildContext context) {
    final fmt = ref.watch(fmtProvider);
    final others = _fields.where((f) => f['key'] != 'view').length;
    final count = _filters.entries.where((e) => e.key != 'view' && e.value != null && '${e.value}'.isNotEmpty).length;
    final view = _view;
    final rows = _info?['has_rows'] == true;
    return Scaffold(
      appBar: AppBar(title: Text('${_info?['title'] ?? ''}'), actions: [
        if (others > 0)
          IconButton(
            tooltip: context.tr('filters'),
            icon: Badge(isLabelVisible: count > 0, label: Text('$count'), child: const Icon(Icons.tune)),
            onPressed: _openFilters,
          ),
      ]),
      body: Column(children: [
        if (_info?['dates'] == 'range')
          FilterChips(
            options: [
              ('today', context.tr('today')),
              ('week', context.tr('this_week')),
              ('month', context.tr('this_month')),
              ('year', context.tr('this_year')),
              ('custom', _dates == null ? context.tr('custom') : ltr('${fmt.date(_dates!.start)} – ${fmt.date(_dates!.end)}')),
            ],
            value: _dates != null ? 'custom' : _period!.name,
            onChanged: (v) {
              if (v == 'custom') {
                _pickDates();
              } else {
                setState(() {
                  _period = Period.values.byName(v);
                  _dates = null;
                });
              }
            },
          ),
        if (_until)
          Align(
            alignment: AlignmentDirectional.centerStart,
            child: Padding(
              padding: const EdgeInsets.fromLTRB(12, 4, 12, 4),
              child: ActionChip(
                avatar: const Icon(Icons.calendar_today_outlined, size: 16),
                label: Text(context.tr('until_date').replaceFirst('%s', ltr(fmt.date(_dates?.end ?? DateTime.now())))),
                onPressed: _pickDates,
              ),
            ),
          ),
        if (view != null)
          FilterChips(
            options: [for (final o in rowsOf(view['options'])) ('${o['id']}', '${o['name']}')],
            value: '${_filters['view'] ?? view['value']}',
            onChanged: (v) => setState(() => _filters['view'] = v),
          ),
        if (rows)
          Padding(
            padding: const EdgeInsets.fromLTRB(12, 4, 12, 4),
            child: TextField(
              decoration: InputDecoration(prefixIcon: const Icon(Icons.search), hintText: context.tr('search')),
              onChanged: (v) {
                _t?.cancel();
                _t = Timer(const Duration(milliseconds: 350), () => setState(() => _q = v.trim()));
              },
            ),
          ),
        Expanded(
          child: PagedList<Json>(
            filterKey: '$_query',
            fetch: _fetch,
            header: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
              if (_summary.isNotEmpty) _Summary(_summary),
              if (_more) Padding(padding: const EdgeInsets.only(bottom: 8), child: Text(context.tr('total_partial'), style: Theme.of(context).textTheme.bodySmall)),
              for (final s in _sections) RecordSection(section: s),
            ]),
            empty: rows
                ? EmptyState(icon: recordIcon(_info?['icon'] as String?), message: context.tr('no_results'))
                : _sections.isEmpty
                    ? EmptyState(icon: Icons.tune, message: context.tr('choose_filter'))
                    : const SizedBox.shrink(),
            itemBuilder: (context, row) => ReportTile(row: row, onTap: row['route'] == null && rowsOf(row['cells']).isEmpty ? null : () => _open(row)),
          ),
        ),
      ]),
    );
  }
}

/// The figures a report opens with, the last money one as the result.
class _Summary extends ConsumerWidget {
  const _Summary(this.rows);
  final List<Json> rows;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    if (rows.length == 1) {
      return Section(
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text('${rows[0]['label']}', style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant)),
          const SizedBox(height: 2),
          Text(showValue(fmt, rows[0]['value'], rows[0]['type'] as String?),
              style: Theme.of(context).textTheme.headlineSmall?.copyWith(fontWeight: FontWeight.w800, color: Brand.tone(context, Brand.brand600))),
        ]),
      );
    }
    return Section(child: Column(children: [for (final r in rows) InfoRow('${r['label']}', showValue(fmt, r['value'], r['type'] as String?), bold: true)]));
  }
}

class ReportTile extends ConsumerWidget {
  const ReportTile({super.key, required this.row, this.onTap});
  final Json row;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final under = '${row['subtitle'] ?? ''}';
    final end = [
      if (row['amount'] != null) Text(fmt.money(toDouble(row['amount'])), style: const TextStyle(fontWeight: FontWeight.w700)),
      if (row['tag'] != null) Text(ltr('${row['tag']}'), style: const TextStyle(fontWeight: FontWeight.w700)),
      if (row['status'] != null) Padding(padding: const EdgeInsets.only(top: 4), child: ToneChip(row['status'] as Map)),
    ];
    return ListTile(
      title: Text(bidi('${row['title'] ?? ''}'), style: const TextStyle(fontWeight: FontWeight.w600)),
      subtitle: under.isEmpty ? null : Text(bidi(under), maxLines: 4, overflow: TextOverflow.ellipsis),
      trailing: end.isEmpty ? null : TileEnd(children: end),
      onTap: onTap,
    );
  }
}
