import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/providers.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/fields.dart';
import '../../core/widgets/paged_list.dart';
import 'record_data.dart';
import 'record_fields.dart';
import 'record_form.dart';

/// A module's list: search, filters, rows and the add button.
class RecordsScreen extends ConsumerStatefulWidget {
  const RecordsScreen({super.key, required this.module, this.filters = const {}, this.addNow = false, this.formQuery = const {}});
  final String module;
  final Map<String, String> filters;

  /// Opened from a menu item that adds a record: shows the form at once.
  final bool addNow;
  final Map<String, String> formQuery;

  @override
  ConsumerState<RecordsScreen> createState() => _RecordsScreenState();
}

class _RecordsScreenState extends ConsumerState<RecordsScreen> {
  Json? _info;
  late final Json _filters = {...widget.filters};
  DateTimeRange? _dates;
  String _q = '';
  Timer? _t;

  @override
  void initState() {
    super.initState();
    if (widget.addNow) WidgetsBinding.instance.addPostFrameCallback((_) => openRecordForm(context, widget.module, query: widget.formQuery));
  }

  @override
  void dispose() {
    _t?.cancel();
    super.dispose();
  }

  Json get _query => {
        ..._filters,
        if (_dates != null) 'from': Fmt.apiDate(_dates!.start),
        if (_dates != null) 'to': Fmt.apiDate(_dates!.end),
        'q': _q,
      };

  List<Json> get _fields => rowsOf(_info?['filters']);

  /// A short set of choices is shown as chips; the rest sits in the sheet.
  Json? get _chips => _fields.where((f) => f['type'] == 'select' && rowsOf(f['options']).length <= 6).firstOrNull;

  int get _count => _filters.values.where((v) => v != null && '$v'.isNotEmpty).length + (_dates == null ? 0 : 1);

  Future<void> _openFilters() async {
    final res = await openFilters(context, ref, fields: _fields, values: _filters, hasDates: _info?['has_dates'] == true, dates: _dates);
    if (res == null || !mounted) return;
    setState(() {
      _filters
        ..clear()
        ..addAll(res.$1);
      _dates = res.$2;
    });
  }

  @override
  Widget build(BuildContext context) {
    final api = ref.watch(apiProvider);
    final revision = ref.watch(recordsRevisionProvider);
    final chips = _chips;
    final related = rowsOf(_info?['related']);
    return Scaffold(
      appBar: AppBar(
        title: Text('${_info?['title'] ?? ''}'),
        actions: [
          if (_fields.isNotEmpty || _info?['has_dates'] == true)
            IconButton(
              tooltip: context.tr('filters'),
              icon: Badge(isLabelVisible: _count > 0, label: Text('$_count'), child: const Icon(Icons.tune)),
              onPressed: _openFilters,
            ),
          if (related.isNotEmpty)
            PopupMenuButton<String>(
              onSelected: (r) => context.push(r),
              itemBuilder: (_) => [for (final r in related) PopupMenuItem(value: '${r['route']}', child: Text('${r['title']}'))],
            ),
        ],
      ),
      floatingActionButton: _info?['can_create'] == true
          ? FloatingActionButton.extended(icon: const Icon(Icons.add), label: Text(context.tr('add')), onPressed: () => openRecordForm(context, widget.module))
          : null,
      body: Column(children: [
        if (_info?['has_search'] != false)
          Padding(
            padding: const EdgeInsets.fromLTRB(12, 8, 12, 4),
            child: TextField(
              decoration: InputDecoration(prefixIcon: const Icon(Icons.search), hintText: context.tr('search')),
              onChanged: (v) {
                _t?.cancel();
                _t = Timer(const Duration(milliseconds: 350), () => setState(() => _q = v.trim()));
              },
            ),
          ),
        if (chips != null)
          FilterChips(
            options: [('', context.tr('all')), for (final o in rowsOf(chips['options'])) ('${o['id']}', '${o['name']}')],
            value: '${_filters[chips['key']] ?? ''}',
            onChanged: (v) => setState(() => _filters[chips['key'] as String] = v.isEmpty ? null : v),
          ),
        Expanded(
          child: PagedList<Json>(
            filterKey: '$_query|$revision',
            fetch: (page) async {
              final res = await api.get('/records/${widget.module}', query: {..._query, 'page': page});
              if (mounted && _info == null) setState(() => _info = (res['module'] as Map).cast<String, dynamic>());
              return PageResult.fromJson(res, (j) => j);
            },
            empty: EmptyState(icon: recordIcon(_info?['icon'] as String?), message: _count > 0 || _q.isNotEmpty ? context.tr('no_results') : null),
            itemBuilder: (context, row) => RecordTile(
              row: row,
              onTap: _info?['has_detail'] == false ? null : () => context.push('${row['route'] ?? '/records/${widget.module}/${row['id']}'}'),
            ),
          ),
        ),
      ]),
    );
  }
}

/// The filter sheet; what was chosen, or null when it was closed.
Future<(Json, DateTimeRange?)?> openFilters(
  BuildContext context,
  WidgetRef ref, {
  required List<Json> fields,
  required Json values,
  bool hasDates = false,
  DateTimeRange? dates,
}) async {
  final draft = {...values};
  final fmt = ref.read(fmtProvider);
  final ok = await formSheet<bool>(context, title: context.tr('filters'), children: (c, setState) => [
        if (hasDates)
          Padding(
            padding: const EdgeInsets.only(bottom: 12),
            child: OutlinedButton.icon(
              icon: const Icon(Icons.date_range_outlined, size: 18),
              label: Text(dates == null ? context.tr('choose_dates') : ltr('${fmt.date(dates!.start)} – ${fmt.date(dates!.end)}')),
              onPressed: () async {
                final d = await showDateRangePicker(context: c, firstDate: DateTime(2000), lastDate: DateTime(2100), initialDateRange: dates);
                if (d != null) setState(() => dates = d);
              },
            ),
          ),
        RecordFields(fields: fields, values: draft, onChanged: () => setState(() {})),
        const SizedBox(height: 16),
        Row(children: [
          Expanded(
            child: OutlinedButton(
              style: OutlinedButton.styleFrom(minimumSize: const Size.fromHeight(52)),
              onPressed: () => setState(() {
                draft.clear();
                dates = null;
              }),
              child: Text(context.tr('clear')),
            ),
          ),
          const SizedBox(width: 10),
          Expanded(child: SaveButton(busy: false, label: context.tr('apply'), onPressed: () => Navigator.pop(c, true))),
        ]),
      ]);
  return ok == true ? (draft, dates) : null;
}

class RecordTile extends ConsumerWidget {
  const RecordTile({super.key, required this.row, this.onTap});
  final Json row;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final under = [
      if ('${row['subtitle'] ?? ''}'.isNotEmpty) '${row['subtitle']}',
      if (row['date'] != null) ltr(fmt.date(Fmt.parse(row['date']))),
    ].join('\n');
    final end = [
      if (row['amount'] != null) Text(fmt.money(toDouble(row['amount'])), style: const TextStyle(fontWeight: FontWeight.w700)),
      if (row['tag'] != null) Text(ltr('${row['tag']}'), style: const TextStyle(fontWeight: FontWeight.w700)),
      if (row['status'] != null) Padding(padding: const EdgeInsets.only(top: 4), child: ToneChip(row['status'] as Map)),
    ];
    return ListTile(
      leading: CircleAvatar(child: Icon(recordIcon(row['icon'] as String?))),
      title: Text(bidi('${row['title'] ?? ''}'), style: const TextStyle(fontWeight: FontWeight.w700)),
      subtitle: under.isEmpty ? null : Text(bidi(under), maxLines: 3, overflow: TextOverflow.ellipsis),
      trailing: end.isEmpty ? null : TileEnd(children: end),
      onTap: onTap,
    );
  }
}
