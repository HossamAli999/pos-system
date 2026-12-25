import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/lookups.dart';
import '../../core/providers.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/fields.dart';
import '../inventory/item_picker.dart';
import '../pos/pos_screen.dart';
import 'crm_data.dart';

class _Wanted {
  _Wanted(this.item);
  final StockItem item;
  final qty = TextEditingController(text: '1');
  final price = TextEditingController();
}

/// A new lead, or [lead] to change its details (its products are set when it
/// is added, as on the portal).
class LeadForm extends ConsumerStatefulWidget {
  const LeadForm({super.key, this.lead, this.pipelineId});
  final Map<String, dynamic>? lead;
  final int? pipelineId;

  @override
  ConsumerState<LeadForm> createState() => _LeadFormState();
}

class _LeadFormState extends ConsumerState<LeadForm> {
  late final _name = TextEditingController(text: '${widget.lead?['name'] ?? ''}');
  late final _company = TextEditingController(text: '${widget.lead?['company_name'] ?? ''}');
  late final _phone = TextEditingController(text: '${widget.lead?['phone'] ?? ''}');
  late final _email = TextEditingController(text: '${widget.lead?['email'] ?? ''}');
  late final _value = TextEditingController(text: widget.lead?['expected_value'] == null ? '' : plain(toDouble(widget.lead!['expected_value'])));
  late int? _source = widget.lead?['source_id'] as int?;
  late int? _user = widget.lead?['assigned_to'] as int?;
  late DateTime? _close = Fmt.parse(widget.lead?['expected_close_date']);
  int? _stage;
  final _items = <_Wanted>[];
  bool _busy = false;

  @override
  void dispose() {
    for (final c in [_name, _company, _phone, _email, _value]) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _save() async {
    if (_name.text.trim().isEmpty) {
      showError(context, context.tr('name_required'));
      return;
    }
    if (_items.any((i) => (parseNumber(i.qty.text) ?? 0) <= 0)) {
      showError(context, context.tr('invalid_number'));
      return;
    }
    setState(() => _busy = true);
    try {
      final api = ref.read(apiProvider);
      final body = {
        'name': _name.text.trim(),
        'company_name': _company.text.trim(),
        'phone': _phone.text.trim(),
        'email': _email.text.trim(),
        'expected_value': parseNumber(_value.text),
        'source_id': _source,
        'assigned_to': _user,
        'expected_close_date': _close == null ? null : Fmt.apiDate(_close!),
      };
      if (widget.lead != null) {
        await api.put('/crm/leads/${widget.lead!['id']}', body);
      } else {
        await api.post('/crm/leads', {
          ...body,
          'pipeline_id': widget.pipelineId,
          'stage_id': _stage,
          'products': [
            for (final i in _items) {'variation_id': i.item.variationId, 'quantity': parseNumber(i.qty.text), 'unit_price': parseNumber(i.price.text) ?? 0},
          ],
        });
      }
      if (mounted) Navigator.pop(context, true);
    } catch (e) {
      if (mounted) showError(context, e);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final board = ref.watch(crmBoardProvider).value ?? const <String, dynamic>{};
    final location = ref.watch(currentLocationProvider);
    final pipeline = listOf(board, 'pipelines').where((p) => p['id'] == widget.pipelineId).firstOrNull;
    final stages = pipeline == null ? <Map<String, dynamic>>[] : listOf(pipeline, 'stages');
    const gap = SizedBox(height: 12);
    return Scaffold(
      appBar: AppBar(title: Text(context.tr(widget.lead == null ? 'add_lead' : 'edit_lead'))),
      body: ListView(padding: const EdgeInsets.all(12), children: [
        Section(
          child: Column(children: [
            TextField(controller: _name, textCapitalization: TextCapitalization.words, decoration: InputDecoration(labelText: context.tr('name'))),
            gap,
            TextField(controller: _company, decoration: InputDecoration(labelText: context.tr('company'))),
            gap,
            TextField(controller: _phone, keyboardType: TextInputType.phone, decoration: InputDecoration(labelText: context.tr('mobile'))),
            gap,
            TextField(controller: _email, keyboardType: TextInputType.emailAddress, decoration: InputDecoration(labelText: context.tr('email'))),
          ]),
        ),
        Section(
          child: Column(children: [
            if (widget.lead == null && stages.isNotEmpty) ...[
              PickField(label: context.tr('stage'), items: stages, value: _stage ?? stages.first['id'] as int, onChanged: (v) => setState(() => _stage = v)),
              gap,
            ],
            TextField(
              controller: _value,
              keyboardType: const TextInputType.numberWithOptions(decimal: true),
              decoration: InputDecoration(labelText: context.tr('expected_value')),
            ),
            gap,
            DateField(label: context.tr('expected_close'), value: _close, clearable: true, onChanged: (v) => setState(() => _close = v)),
            gap,
            PickField(label: context.tr('assigned_to'), items: listOf(board, 'users'), value: _user, none: context.tr('unassigned'), onChanged: (v) => setState(() => _user = v)),
            gap,
            PickField(label: context.tr('source'), items: listOf(board, 'sources'), value: _source, none: context.tr('none'), onChanged: (v) => setState(() => _source = v)),
          ]),
        ),
        if (widget.lead == null)
          Section(
            title: context.tr('interested_in'),
            trailing: TextButton.icon(
              icon: const Icon(Icons.add),
              label: Text(context.tr('add_item')),
              onPressed: location == null
                  ? null
                  : () async {
                      final it = await pickItem(context, locationId: location);
                      if (it != null) setState(() => _items.add(_Wanted(it)));
                    },
            ),
            child: Column(children: [
              for (final i in _items)
                Padding(
                  key: ObjectKey(i),
                  padding: const EdgeInsets.only(bottom: 14),
                  child: Column(children: [
                    Row(children: [
                      Expanded(child: Text(i.item.name, style: const TextStyle(fontWeight: FontWeight.w700))),
                      IconButton(icon: const Icon(Icons.close), tooltip: context.tr('delete'), onPressed: () => setState(() => _items.remove(i))),
                    ]),
                    Row(children: [
                      Expanded(
                        child: TextField(
                            controller: i.qty,
                            keyboardType: const TextInputType.numberWithOptions(decimal: true),
                            decoration: InputDecoration(labelText: context.tr('qty'))),
                      ),
                      const SizedBox(width: 10),
                      Expanded(
                        child: TextField(
                            controller: i.price,
                            keyboardType: const TextInputType.numberWithOptions(decimal: true),
                            decoration: InputDecoration(labelText: context.tr('price'))),
                      ),
                    ]),
                  ]),
                ),
            ]),
          ),
        const SizedBox(height: 8),
        SaveButton(busy: _busy, onPressed: _save),
      ]),
    );
  }
}
