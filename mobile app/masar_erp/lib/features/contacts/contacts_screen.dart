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
                final created = await showModalBottomSheet<bool>(
                  context: context,
                  isScrollControlled: true,
                  builder: (_) => _NewContact(type: widget.type),
                );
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
                subtitle: Text([c['mobile'], c['contact_id']].whereType<String>().join('  ·  ')),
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

class _NewContact extends ConsumerStatefulWidget {
  const _NewContact({required this.type});
  final String type;

  @override
  ConsumerState<_NewContact> createState() => _NewContactState();
}

class _NewContactState extends ConsumerState<_NewContact> {
  final _form = GlobalKey<FormState>();
  final _name = TextEditingController();
  final _business = TextEditingController();
  final _mobile = TextEditingController();
  final _email = TextEditingController();
  final _city = TextEditingController();
  final _address = TextEditingController();
  final _tax = TextEditingController();
  bool _busy = false;

  Future<void> _save() async {
    if (!_form.currentState!.validate()) return;
    setState(() => _busy = true);
    try {
      await ref.read(apiProvider).post('/contacts', {
        'type': widget.type,
        'name': _name.text.trim(),
        if (_business.text.trim().isNotEmpty) 'supplier_business_name': _business.text.trim(),
        'mobile': _mobile.text.trim(),
        if (_email.text.trim().isNotEmpty) 'email': _email.text.trim(),
        if (_city.text.trim().isNotEmpty) 'city': _city.text.trim(),
        if (_address.text.trim().isNotEmpty) 'address_line_1': _address.text.trim(),
        if (_tax.text.trim().isNotEmpty) 'tax_number': _tax.text.trim(),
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
    String? req(String? v) => (v ?? '').trim().isEmpty ? context.tr('required') : null;
    return Padding(
      padding: EdgeInsets.fromLTRB(16, 16, 16, 16 + MediaQuery.of(context).viewInsets.bottom),
      child: Form(
        key: _form,
        child: SingleChildScrollView(
          child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            Text(context.tr('add_contact'), style: Theme.of(context).textTheme.titleLarge),
            const SizedBox(height: 12),
            TextFormField(controller: _name, decoration: InputDecoration(labelText: context.tr('name')), validator: widget.type == 'customer' ? req : null),
            if (widget.type == 'supplier') ...[
              const SizedBox(height: 10),
              TextFormField(controller: _business, decoration: InputDecoration(labelText: context.tr('business_name'))),
            ],
            const SizedBox(height: 10),
            TextFormField(controller: _mobile, keyboardType: TextInputType.phone, decoration: InputDecoration(labelText: context.tr('mobile')), validator: req),
            const SizedBox(height: 10),
            TextFormField(controller: _email, keyboardType: TextInputType.emailAddress, decoration: InputDecoration(labelText: context.tr('email'))),
            const SizedBox(height: 10),
            Row(children: [
              Expanded(child: TextFormField(controller: _city, decoration: InputDecoration(labelText: context.tr('city')))),
              const SizedBox(width: 8),
              Expanded(child: TextFormField(controller: _tax, decoration: InputDecoration(labelText: context.tr('tax_number')))),
            ]),
            const SizedBox(height: 10),
            TextFormField(controller: _address, decoration: InputDecoration(labelText: context.tr('address'))),
            const SizedBox(height: 16),
            FilledButton(onPressed: _busy ? null : _save, child: Text(context.tr('save'))),
          ]),
        ),
      ),
    );
  }
}
