import 'package:material_ui/material_ui.dart';

import 'common.dart';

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
    this.separated = true,
    this.padding = const EdgeInsets.only(bottom: 88),
  });

  final Future<PageResult<T>> Function(int page) fetch;
  final Widget Function(BuildContext, T) itemBuilder;
  final Object? filterKey;
  final Widget? empty;
  final bool separated;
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

  @override
  Widget build(BuildContext context) {
    if (_items.isEmpty && _loading) return const Center(child: CircularProgressIndicator());
    if (_items.isEmpty && _error != null) return ErrorView(error: _error!, onRetry: () => _load(reset: true));

    return RefreshIndicator(
      onRefresh: () => _load(reset: true),
      child: _items.isEmpty
          ? ListView(children: [const SizedBox(height: 80), widget.empty ?? const EmptyState()])
          : NotificationListener<ScrollNotification>(
              onNotification: (n) {
                if (n.metrics.pixels > n.metrics.maxScrollExtent - 400) _load();
                return false;
              },
              child: ListView.separated(
                padding: widget.padding,
                itemCount: _items.length + (_page < _lastPage ? 1 : 0),
                separatorBuilder: (_, _) => widget.separated ? const Divider(height: 1) : const SizedBox.shrink(),
                itemBuilder: (context, i) {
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
                  return widget.itemBuilder(context, _items[i]);
                },
              ),
            ),
    );
  }
}
