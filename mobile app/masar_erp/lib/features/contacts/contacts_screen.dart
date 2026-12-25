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
import '../../core/widgets/paged_list.dart';
import '../../core/widgets/record_list.dart';
import 'contact_form.dart';

/// Customers or suppliers, searchable; adding one.
class ContactsScreen extends ConsumerStatefulWidget {
  const ContactsScreen({super.key, required this.type});
  final String type;

  @override
  ConsumerState<ContactsScreen> createState() => _ContactsScreenState();
}

class _ContactsScreenState extends ConsumerState<ContactsScreen> {
  String _q = '';
  int _reload = 0;
  Timer? _t;

  @override
  void dispose() {
    _t?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final api = ref.watch(apiProvider);
    final fmt = ref.watch(fmtProvider);
    final me = ref.watch(meProvider);
    final title = context.tr(widget.type == 'supplier' ? 'suppliers' : 'customers');

    return Scaffold(
      appBar: AppBar(title: Text(title)),
      floatingActionButton: me.can('${widget.type}.create')
          ? FloatingActionButton.extended(
              icon: const Icon(Icons.person_add_alt),
              label: Text(context.tr('add_contact')),
              onPressed: () async {
                final created = await openForm(context, ContactForm(type: widget.type));
                if (created == true) setState(() => _reload++);
              },
            )
          : null,
      body: Column(children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(12, 8, 12, 4),
          child: TextField(
            decoration: InputDecoration(prefixIcon: const Icon(Icons.search), hintText: context.tr('search_contacts')),
            onChanged: (v) {
              _t?.cancel();
              _t = Timer(const Duration(milliseconds: 350), () => setState(() => _q = v.trim()));
            },
          ),
        ),
        Expanded(
          child: PagedList<Map<String, dynamic>>(
            filterKey: '$_q|$_reload',
            fetch: (page) async => PageResult.fromJson(
              await api.get('/contacts', query: {'type': widget.type, 'search': _q, 'page': page}),
              (j) => j,
            ),
            empty: EmptyState(icon: Icons.group_outlined, message: context.tr('no_results')),
            itemBuilder: (context, c) {
              final name = '${c['name'] ?? c['supplier_business_name'] ?? ''}';
              return ListTile(
                leading: CircleAvatar(
                  backgroundColor: Brand.tint(context),
                  child: Text(name.isEmpty ? '?' : name.characters.first, style: const TextStyle(color: Brand.brand600, fontWeight: FontWeight.w700)),
                ),
                title: Text(name),
                subtitle: Text(bidi([c['mobile'], c['contact_id']].whereType<String>().join('  ·  '))),
                trailing: toDouble(c['balance']) != 0 ? Text(fmt.money(toDouble(c['balance']))) : null,
                onTap: () => context.push('/contact/${c['id']}'),
              );
            },
          ),
        ),
      ]),
    );
  }
}
