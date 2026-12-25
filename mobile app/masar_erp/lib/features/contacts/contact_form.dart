import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/fields.dart';
import '../pos/pos_screen.dart';

/// A new customer or supplier, or [contact] to change its details.
class ContactForm extends ConsumerStatefulWidget {
  const ContactForm({super.key, required this.type, this.contact});
  final String type;
  final Map<String, dynamic>? contact;

  @override
  ConsumerState<ContactForm> createState() => _ContactFormState();
}

class _ContactFormState extends ConsumerState<ContactForm> {
  static const _keys = ['name', 'supplier_business_name', 'mobile', 'email', 'tax_number', 'address_line_1', 'city', 'state', 'country', 'zip_code'];
  final _form = GlobalKey<FormState>();
  late final _c = {for (final k in _keys) k: TextEditingController(text: '${widget.contact?[k] ?? ''}')};
  late final _credit = TextEditingController(text: widget.contact?['credit_limit'] == null ? '' : plain(toDouble(widget.contact!['credit_limit'])));
  bool _busy = false;

  bool get _supplier => widget.type != 'customer';

  @override
  void dispose() {
    for (final c in _c.values) {
      c.dispose();
    }
    _credit.dispose();
    super.dispose();
  }

  Future<void> _save() async {
    if (!_form.currentState!.validate()) return;
    setState(() => _busy = true);
    try {
      final api = ref.read(apiProvider);
      final body = {for (final e in _c.entries) e.key: e.value.text.trim()};
      if (widget.contact == null) {
        await api.post('/contacts', {
          'type': widget.type,
          for (final e in body.entries)
            if (e.value.isNotEmpty) e.key: e.value,
        });
      } else {
        await api.put('/contacts/${widget.contact!['id']}', {...body, if (widget.type != 'supplier') 'credit_limit': parseNumber(_credit.text)});
      }
      if (mounted) Navigator.pop(context, true);
    } catch (e) {
      if (mounted) showError(context, e);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Widget _field(String key, String label, {TextInputType? type, FormFieldValidator<String>? validator}) => Padding(
        padding: const EdgeInsets.only(bottom: 12),
        child: TextFormField(controller: _c[key], keyboardType: type, decoration: InputDecoration(labelText: context.tr(label)), validator: validator),
      );

  Widget _pair(Widget a, Widget b) =>
      Row(crossAxisAlignment: CrossAxisAlignment.start, children: [Expanded(child: a), const SizedBox(width: 10), Expanded(child: b)]);

  @override
  Widget build(BuildContext context) {
    String? required(String? v) => (v ?? '').trim().isEmpty ? context.tr('required') : null;
    // a supplier may be known by its business alone
    String? named(String? v) => _supplier && _c['supplier_business_name']!.text.trim().isNotEmpty ? null : required(v);
    return Scaffold(
      appBar: AppBar(title: Text(context.tr(widget.contact == null ? 'add_contact' : 'edit_contact'))),
      body: Form(
        key: _form,
        child: ListView(padding: const EdgeInsets.all(12), children: [
          Section(
            padding: const EdgeInsets.fromLTRB(16, 16, 16, 4),
            child: Column(children: [
              if (_supplier) _field('supplier_business_name', 'business_name'),
              _field('name', 'name', validator: named),
              _field('mobile', 'mobile', type: TextInputType.phone, validator: required),
              _field('email', 'email', type: TextInputType.emailAddress),
              _field('tax_number', 'tax_number'),
            ]),
          ),
          Section(
            title: context.tr('address'),
            padding: const EdgeInsets.fromLTRB(16, 16, 16, 4),
            child: Column(children: [
              _field('address_line_1', 'street'),
              _pair(_field('city', 'city'), _field('state', 'state')),
              _pair(_field('country', 'country'), _field('zip_code', 'zip_code')),
            ]),
          ),
          if (widget.contact != null && widget.type != 'supplier')
            Section(
              child: TextFormField(
                controller: _credit,
                keyboardType: const TextInputType.numberWithOptions(decimal: true),
                decoration: InputDecoration(labelText: context.tr('credit_limit'), helperText: context.tr('credit_limit_hint')),
                validator: (v) => (v ?? '').trim().isNotEmpty && parseNumber(v!) == null ? context.tr('invalid_number') : null,
              ),
            ),
          SaveButton(busy: _busy, onPressed: _save),
        ]),
      ),
    );
  }
}
