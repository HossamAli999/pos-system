import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/l10n/strings.dart';
import '../../core/models/me.dart';
import '../../core/theme.dart';
import '../../core/widgets/motion.dart';
import '../../core/widgets/paged_list.dart';
import 'menu_icons.dart';
import 'native_routes.dart';

/// The portal's whole sidebar, item for item and as the user's permissions
/// allow, with a search across every page.
class MenuScreen extends ConsumerStatefulWidget {
  const MenuScreen({super.key});

  @override
  ConsumerState<MenuScreen> createState() => _MenuScreenState();
}

class _MenuScreenState extends ConsumerState<MenuScreen> {
  String _query = '';

  Iterable<(MenuNode, String?)> _leaves(List<MenuNode> nodes, [String? group]) sync* {
    for (final n in nodes) {
      if (n.children.isEmpty) {
        if (n.path != null) yield (n, group);
      } else {
        yield* _leaves(n.children, n.title);
      }
    }
  }

  Widget _card(Widget child) => Padding(padding: const EdgeInsets.only(bottom: 8), child: RowCard(child: child));

  void _open(MenuNode n) => context.push(routeForMenuPath(n.path!));

  @override
  Widget build(BuildContext context) {
    final me = ref.watch(meProvider);
    final q = _query.trim().toLowerCase();

    return Scaffold(
      appBar: AppBar(
        title: Text(context.tr('menu')),
        actions: [
          IconButton(icon: const Icon(Icons.settings_outlined), tooltip: context.tr('settings'), onPressed: () => context.push('/settings')),
        ],
      ),
      body: RefreshIndicator(
        onRefresh: () => ref.read(sessionProvider.notifier).refreshMe(),
        child: ListView(
          padding: const EdgeInsets.fromLTRB(12, 0, 12, 24),
          children: [
            _Header(me: me),
            Padding(
              padding: const EdgeInsets.fromLTRB(0, 8, 0, 12),
              child: TextField(
                decoration: InputDecoration(prefixIcon: const Icon(Icons.search), hintText: context.tr('search')),
                onChanged: (v) => setState(() => _query = v),
              ),
            ),
            if (q.isNotEmpty)
              ..._leaves(me.menu)
                  .where((e) => e.$1.title.toLowerCase().contains(q) || (e.$2 ?? '').toLowerCase().contains(q))
                  .map((e) => _card(_ItemTile(node: e.$1, subtitle: e.$2, onTap: () => _open(e.$1))))
            else
              for (final (i, n) in me.menu.indexed)
                FadeSlideIn(
                  index: i,
                  child: _card(n.children.isEmpty
                  ? _ItemTile(node: n, onTap: () => _open(n))
                  : ExpansionTile(
                      leading: _MenuIcon(menuIcon(n.icon)),
                      title: Text(n.title, style: const TextStyle(fontWeight: FontWeight.w700)),
                      shape: const Border(),
                      collapsedShape: const Border(),
                      childrenPadding: const EdgeInsetsDirectional.only(start: 16),
                      children: n.children.map((c) => _ItemTile(node: c, onTap: () => _open(c), dense: true)).toList(),
                    )),
                ),
          ],
        ),
      ),
    );
  }
}

class _Header extends StatelessWidget {
  const _Header({required this.me});
  final Me me;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.fromLTRB(4, 12, 4, 4),
      child: Row(children: [
        CircleAvatar(
          radius: 24,
          backgroundColor: Brand.tint(context),
          foregroundImage: me.business.logoUrl != null ? NetworkImage(me.business.logoUrl!) : null,
          child: Text(me.business.name.isNotEmpty ? me.business.name.characters.first : 'M',
              style: const TextStyle(color: Brand.brand600, fontWeight: FontWeight.w700)),
        ),
        const SizedBox(width: 12),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(me.business.name, style: Theme.of(context).textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w700)),
            Text(me.user.name, style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant)),
          ]),
        ),
      ]),
    );
  }
}

class _ItemTile extends StatelessWidget {
  const _ItemTile({required this.node, required this.onTap, this.subtitle, this.dense = false});
  final MenuNode node;
  final VoidCallback onTap;
  final String? subtitle;
  final bool dense;

  @override
  Widget build(BuildContext context) {
    return ListTile(
      dense: dense,
      leading: dense ? Icon(menuIcon(node.icon), size: 20) : _MenuIcon(menuIcon(node.icon)),
      title: Text(node.title, style: dense ? null : const TextStyle(fontWeight: FontWeight.w700)),
      subtitle: subtitle != null ? Text(subtitle!) : null,
      trailing: const Icon(Icons.chevron_right, size: 18),
      onTap: onTap,
    );
  }
}

class _MenuIcon extends StatelessWidget {
  const _MenuIcon(this.icon);
  final IconData icon;

  @override
  Widget build(BuildContext context) => Container(
        width: 40,
        height: 40,
        decoration: BoxDecoration(color: Brand.tint(context), borderRadius: BorderRadius.circular(12)),
        child: Icon(icon, size: 21, color: Theme.of(context).colorScheme.primary),
      );
}
