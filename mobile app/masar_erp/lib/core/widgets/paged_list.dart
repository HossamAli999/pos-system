import 'package:material_ui/material_ui.dart';

import 'common.dart';
import 'motion.dart';

/// One page of an API list ({data, meta}).
class PageResult<T> {
  PageResult(this.items, {required this.page, required this.lastPage});
  final List<T> items;
  final int page;
  final int lastPage;

  static PageResult<T> fromJson<T>(Map<String, dynamic> j, T Function(Map<String, dynamic>) map) {
    final meta = (j['meta'] as Map?) ?? const {};
    return PageResult(
      ((j['data'] as List?) ?? const []).map((e) => map(e as Map<String, dynamic>)).toList(),
      page: (meta['current_page'] as num?)?.toInt() ?? 1,
      lastPage: (meta['last_page'] as num?)?.toInt() ?? 1,
    );
  }
}

/// A list that loads the next page near the end and refreshes on pull.
/// Change [filterKey] to start again from page 1 (new search or filter).
class PagedList<T> extends StatefulWidget {
  const PagedList({
    super.key,
    required this.fetch,
    required this.itemBuilder,
    this.filterKey,
    this.empty,
    this.cards = true,
    this.grid,
    this.header,
    this.padding = const EdgeInsets.fromLTRB(12, 4, 12, 88),
  });

  final Future<PageResult<T>> Function(int page) fetch;
  final Widget Function(BuildContext, T) itemBuilder;
  final Object? filterKey;
  final Widget? empty;
  /// Each row on a card of its own (the default); false for plain rows with dividers.
  final bool cards;
  /// Lay the items out as a grid; they bring their own card.
  final SliverGridDelegate? grid;
  /// Above the first row, and shown also when there are none.
  final Widget? header;
  final EdgeInsets padding;

  @override
  State<PagedList<T>> createState() => _PagedListState<T>();
}

class _PagedListState<T> extends State<PagedList<T>> {
  final _items = <T>[];
  int _page = 0;
  int _lastPage = 1;
  bool _loading = false;
  Object? _error;
  int _generation = 0;

  @override
  void initState() {
    super.initState();
    _load(reset: true);
  }

  @override
  void didUpdateWidget(covariant PagedList<T> old) {
    super.didUpdateWidget(old);
    if (old.filterKey != widget.filterKey) _load(reset: true);
  }

  Future<void> _load({bool reset = false}) async {
    if (reset) {
      _generation++;
      _items.clear();
      _page = 0;
      _lastPage = 1;
      _error = null;
    } else if (_loading || _page >= _lastPage) {
      return;
    }
    final gen = _generation;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final res = await widget.fetch(_page + 1);
      if (!mounted || gen != _generation) return;
      setState(() {
        _items.addAll(res.items);
        _page = res.page;
        _lastPage = res.lastPage;
        _loading = false;
      });
    } catch (e) {
      if (!mounted || gen != _generation) return;
      setState(() {
        _error = e;
        _loading = false;
      });
    }
  }

  Widget _grid() => CustomScrollView(slivers: [
        SliverPadding(
          padding: widget.padding.copyWith(bottom: 12),
          sliver: SliverGrid.builder(
            gridDelegate: widget.grid!,
            itemCount: _items.length,
            itemBuilder: (context, i) =>
                FadeSlideIn(key: ValueKey('$_generation-$i'), index: i < 12 ? i : 0, child: widget.itemBuilder(context, _items[i])),
          ),
        ),
        if (_page < _lastPage)
          SliverToBoxAdapter(
            child: Builder(builder: (context) {
              if (!_loading && _error == null) WidgetsBinding.instance.addPostFrameCallback((_) => _load());
              return Padding(
                padding: const EdgeInsets.all(16),
                child: Center(
                  child: _error != null
                      ? TextButton(onPressed: _load, child: Text(errorText(context, _error!)))
                      : const CircularProgressIndicator(),
                ),
              );
            }),
          ),
      ]);

  @override
  Widget build(BuildContext context) {
    if (_items.isEmpty && _loading && widget.grid != null) return SkeletonGrid(delegate: widget.grid!, padding: widget.padding);
    if (_items.isEmpty && _loading) return SkeletonList(padding: widget.padding.copyWith(bottom: 0));
    if (_items.isEmpty && _error != null) return ErrorView(error: _error!, onRetry: () => _load(reset: true));

    final head = widget.header == null ? 0 : 1;
    return RefreshIndicator(
      onRefresh: () => _load(reset: true),
      child: _items.isEmpty
          ? ListView(
              padding: widget.header == null ? null : widget.padding,
              children: [widget.header ?? const SizedBox(height: 80), widget.empty ?? const EmptyState()],
            )
          : NotificationListener<ScrollNotification>(
              onNotification: (n) {
                if (n.metrics.pixels > n.metrics.maxScrollExtent - 400) _load();
                return false;
              },
              child: widget.grid != null ? _grid() : ListView.separated(
                padding: widget.cards ? widget.padding : widget.padding.copyWith(left: 0, right: 0),
                itemCount: head + _items.length + (_page < _lastPage ? 1 : 0),
                separatorBuilder: (_, _) => widget.cards ? const SizedBox(height: 8) : const Divider(height: 1),
                itemBuilder: (context, n) {
                  if (n < head) return widget.header!;
                  final i = n - head;
                  if (i >= _items.length) {
                    if (!_loading && _error == null) WidgetsBinding.instance.addPostFrameCallback((_) => _load());
                    return Padding(
                      padding: const EdgeInsets.all(16),
                      child: Center(
                        child: _error != null
                            ? TextButton(onPressed: _load, child: Text(errorText(context, _error!)))
                            : const CircularProgressIndicator(),
                      ),
                    );
                  }
                  final row = widget.itemBuilder(context, _items[i]);
                  return FadeSlideIn(
                    key: ValueKey('$_generation-$i'),
                    index: i < 12 ? i : 0,
                    child: widget.cards ? RowCard(child: row) : row,
                  );
                },
              ),
            ),
    );
  }
}

/// The card a list row sits on.
class RowCard extends StatelessWidget {
  const RowCard({super.key, required this.child});
  final Widget child;

  @override
  Widget build(BuildContext context) {
    final dark = Theme.of(context).brightness == Brightness.dark;
    return Material(
      color: dark ? const Color(0xFF1C1917) : Colors.white,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(16),
        side: BorderSide(color: dark ? const Color(0xFF2E2A26) : const Color(0xFFEDE6DF)),
      ),
      clipBehavior: Clip.antiAlias,
      child: child,
    );
  }
}
