import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/lookups.dart';
import '../../core/providers.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/record_list.dart';
import '../inventory/item_picker.dart';
import '../pos/pos_screen.dart';

class ExpensesScreen extends ConsumerWidget {
  const ExpensesScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final me = ref.watch(meProvider);
    return RecordListScreen(
      title: context.tr('expenses'),
      path: '/expenses',
      emptyIcon: Icons.receipt_long_outlined,
      addLabel: context.tr('add_expense'),
      onAdd: me.can('expense.add') ? (c) => openForm(c, const ExpenseForm()) : null,
      itemBuilder: (context, e, _) => ListTile(
        leading: CircleAvatar(child: Icon(e['type'] == 'expense_refund' ? Icons.undo : Icons.receipt_long_outlined)),
        title: Text('${e['category'] ?? context.tr('expense')}', style: const TextStyle(fontWeight: FontWeight.w700)),
        subtitle: Text([
          '${e['ref_no']}  ·  ${fmt.date(Fmt.parse(e['transaction_date']))}',
          if ((e['additional_notes'] ?? '').toString().isNotEmpty) '${e['additional_notes']}',
        ].join('\n'), maxLines: 2, overflow: TextOverflow.ellipsis),
        trailing: Column(mainAxisAlignment: MainAxisAlignment.center, crossAxisAlignment: CrossAxisAlignment.end, children: [
          Text(fmt.money(toDouble(e['final_total'])), style: const TextStyle(fontWeight: FontWeight.w700)),
          const SizedBox(height: 4),
          StatusChip('${e['payment_status']}'),
        ]),
      ),
    );
  }
}

class ExpenseForm extends ConsumerStatefulWidget {
  const ExpenseForm({super.key});

  @override
  ConsumerState<ExpenseForm> createState() => _ExpenseFormState();
}

class _ExpenseFormState extends ConsumerState<ExpenseForm> {
  int? _location;
  int? _category;
  String? _method;
  bool _refund = false;
  final _amount = TextEditingController();
  final _paid = TextEditingController();
  final _note = TextEditingController();
  bool _busy = false;

  Future<void> _save(List<Map<String, dynamic>> methods) async {
    final amount = parseNumber(_amount.text) ?? 0;
    if (_location == null || amount <= 0) {
      showError(context, context.tr('expense_incomplete'));
      return;
    }
    setState(() => _busy = true);
    try {
      final key = _method ?? (methods.isEmpty ? 'cash' : '${methods.first['key']}');
      final m = methods.where((x) => x['key'] == key).firstOrNull;
      await ref.read(apiProvider).post('/expenses', {
        'location_id': _location,
        'final_total': amount,
        'expense_category_id': _category,
        'is_refund': _refund,
        'additional_notes': _note.text,
        'payment': {'amount': parseNumber(_paid.text) ?? amount, 'method': key, 'account_id': m?['account_id']},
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
    _location ??= ref.watch(currentLocationProvider);
    final lookups = ref.watch(lookupsProvider(_location));
    final methods = lookups.hasValue ? listOf(lookups.value!, 'payment_methods') : <Map<String, dynamic>>[];
    final categories = lookups.hasValue ? listOf(lookups.value!, 'expense_categories') : <Map<String, dynamic>>[];
    return Scaffold(
      appBar: AppBar(title: Text(context.tr('add_expense'))),
      body: ListView(padding: const EdgeInsets.all(12), children: [
        Section(
          child: Column(children: [
            LocationField(value: _location, onChanged: (v) => setState(() => _location = v)),
            const SizedBox(height: 10),
            DropdownButtonFormField<int?>(
              initialValue: _category,
              isExpanded: true,
              decoration: InputDecoration(labelText: context.tr('category')),
              items: [
                DropdownMenuItem(value: null, child: Text(context.tr('none'))),
                for (final c in categories) DropdownMenuItem(value: c['id'] as int, child: Text('${c['name']}')),
              ],
              onChanged: (v) => setState(() => _category = v),
            ),
            const SizedBox(height: 10),
            TextField(
              controller: _amount,
              keyboardType: const TextInputType.numberWithOptions(decimal: true),
              decoration: InputDecoration(labelText: context.tr('amount')),
              style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w700),
            ),
            SwitchListTile(
              contentPadding: EdgeInsets.zero,
              title: Text(context.tr('is_refund')),
              value: _refund,
              onChanged: (v) => setState(() => _refund = v),
            ),
          ]),
        ),
        Section(
          title: context.tr('payments'),
          child: Row(children: [
            Expanded(child: MethodField(methods: methods, value: _method, onChanged: (v) => setState(() => _method = v))),
            const SizedBox(width: 8),
            Expanded(
              child: TextField(
                controller: _paid,
                keyboardType: const TextInputType.numberWithOptions(decimal: true),
                decoration: InputDecoration(labelText: context.tr('amount_paid'), hintText: context.tr('paid_in_full')),
              ),
            ),
          ]),
        ),
        Section(child: TextField(controller: _note, maxLines: 3, decoration: InputDecoration(labelText: context.tr('note')))),
        const SizedBox(height: 8),
        FilledButton(
          style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
          onPressed: _busy ? null : () => _save(methods),
          child: Text(context.tr('save')),
        ),
      ]),
    );
  }
}
