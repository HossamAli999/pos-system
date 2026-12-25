import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../auth/session.dart';
import '../l10n/strings.dart';
import 'common.dart';
import 'paged_list.dart';

/// A searchable, paged list of records from one API path, with an add button
/// that reloads the list when the form saved something.
class RecordListScreen extends ConsumerStatefulWidget {
  const RecordListScreen({
    super.key,
    required this.title,
    required this.path,
    required this.itemBuilder,
    this.searchHint,
    this.emptyIcon = Icons.inbox_outlined,
    this.onAdd,
    this.addLabel,
    this.addNow = false,
    this.filters = const {},
    this.filterBar,
  });

  final String title;
  final String path;
  final Widget Function(BuildContext context, Map<String, dynamic> row, VoidCallback reload) itemBuilder;
  final String? searchHint;
  final IconData emptyIcon;
  final Future<bool?> Function(BuildContext context)? onAdd;
  final String? addLabel;

  /// Opened from a menu item that adds a record: shows the form at once.
  final bool addNow;
  final Map<String, Object?> filters;
  final Widget? filterBar;

  @override
  ConsumerState<RecordListScreen> createState() => _RecordListScreenState();
}

class _RecordListScreenState extends ConsumerState<RecordListScreen> {
  String _q = '';
  int _reload = 0;
  Timer? _t;

  @override
  void initState() {
    super.initState();
    if (widget.addNow && widget.onAdd != null) WidgetsBinding.instance.addPostFrameCallback((_) => _add());
  }

  Future<void> _add() async {
    if (await widget.onAdd!(context) == true && mounted) _refresh();
  }

  @override
  void dispose() {
    _t?.cancel();
    super.dispose();
  }

  void _refresh() => setState(() => _reload++);

  @override
  Widget build(BuildContext context) {
    final api = ref.watch(apiProvider);
    final filters = {for (final e in widget.filters.entries) if (e.value != null) e.key: e.value};
    return Scaffold(
      appBar: AppBar(title: Text(widget.title)),
      floatingActionButton: widget.onAdd == null
          ? null
          : FloatingActionButton.extended(
              icon: const Icon(Icons.add),
              label: Text(widget.addLabel ?? context.tr('add')),
              onPressed: _add,
            ),
      body: Column(children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(12, 8, 12, 4),
          child: TextField(
            decoration: InputDecoration(prefixIcon: const Icon(Icons.search), hintText: widget.searchHint ?? context.tr('search')),
            onChanged: (v) {
              _t?.cancel();
              _t = Timer(const Duration(milliseconds: 350), () => setState(() => _q = v.trim()));
            },
          ),
        ),
        ?widget.filterBar,
        Expanded(
          child: PagedList<Map<String, dynamic>>(
            filterKey: '$_q|$_reload|$filters',
            fetch: (page) async => PageResult.fromJson(await api.get(widget.path, query: {...filters, 'q': _q, 'page': page}), (j) => j),
            empty: EmptyState(icon: widget.emptyIcon, message: context.tr('no_results')),
            itemBuilder: (context, row) => widget.itemBuilder(context, row, _refresh),
          ),
        ),
      ]),
    );
  }
}

/// Opens a full screen form; true when it saved.
Future<bool?> openForm(BuildContext context, Widget form) =>
    Navigator.of(context, rootNavigator: true).push<bool>(MaterialPageRoute(builder: (_) => form, fullscreenDialog: true));
