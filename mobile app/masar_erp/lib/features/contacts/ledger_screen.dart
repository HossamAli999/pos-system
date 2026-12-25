import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/lookups.dart';
import '../../core/providers.dart';
import '../../core/theme.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/fields.dart';
import '../../core/widgets/paged_list.dart';
import '../home/home_screen.dart';
import 'contact_screen.dart';

typedef _Query = ({int id, String start, String end});

final _ledgerProvider = FutureProvider.autoDispose.family<Map<String, dynamic>, _Query>((ref, q) async =>
    (await ref.watch(apiProvider).get('/contacts/${q.id}/ledger', query: {'start_date': q.start, 'end_date': q.end}))['data'] as Map<String, dynamic>);

/// A contact's statement: every sale, purchase, return and payment in a
/// period with the balance after each, as the portal's ledger works it out.
class LedgerScreen extends ConsumerStatefulWidget {
  const LedgerScreen({super.key, required this.id});
  final int id;

  @override
  ConsumerState<LedgerScreen> createState() => _LedgerScreenState();
}

class _LedgerScreenState extends ConsumerState<LedgerScreen> {
  String _period = 'year';
  late DateTimeRange _range = _rangeFor('year');

  DateTimeRange _rangeFor(String p) {
    final (start, end) = rangeOf(p == 'month' ? Period.month : Period.year);
    return DateTimeRange(start: p == 'all' ? DateTime(2000) : start, end: end);
  }

  Future<void> _choose(String p) async {
    var range = p == 'custom' ? null : _rangeFor(p);
    range ??= await showDateRangePicker(
      context: context,
      initialDateRange: _period == 'all' ? null : _range,
      firstDate: DateTime(2000),
      lastDate: DateTime.now().add(const Duration(days: 365)),
    );
    if (range != null && mounted) {
      setState(() {
        _period = p;
        _range = range!;
      });
    }
  }

  void _open(Map<String, dynamic> r) {
    final id = r['transaction_id'];
    if (id == null) return;
    if (r['kind'] == 'sell') context.push('/sales/$id');
    if (r['kind'] == 'purchase') context.push('/purchases/$id');
  }

  @override
  Widget build(BuildContext context) {
    final fmt = ref.watch(fmtProvider);
    final contact = ref.watch(contactProvider(widget.id)).value;
    final query = (id: widget.id, start: Fmt.apiDate(_range.start), end: Fmt.apiDate(_range.end));
    final value = ref.watch(_ledgerProvider(query));
    return Scaffold(
      appBar: AppBar(
        title: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(context.tr('ledger')),
          Text('${contact?['name'] ?? contact?['supplier_business_name'] ?? ''}', style: Theme.of(context).textTheme.bodySmall),
        ]),
        actions: [
          IconButton(
            icon: const Icon(Icons.print_outlined),
            tooltip: context.tr('ledger_print'),
            onPressed: () => context.push('/portal?path=${Uri.encodeQueryComponent('/contacts/${widget.id}?view=ledger')}'),
          ),
        ],
      ),
      body: Column(children: [
        FilterChips(
          options: [
            for (final (p, label) in [('month', 'this_month'), ('year', 'this_year'), ('all', 'all_time')]) (p, context.tr(label)),
            ('custom', _period == 'custom' ? '${fmt.date(_range.start)} – ${fmt.date(_range.end)}' : context.tr('choose_dates')),
          ],
          value: _period,
          onChanged: _choose,
        ),
        Expanded(
          child: AsyncBody(
            value: value,
            onRetry: () => ref.invalidate(_ledgerProvider(query)),
            data: (l) {
              final rows = listOf(l, 'rows');
              return RefreshIndicator(
                onRefresh: () async => ref.invalidate(_ledgerProvider(query)),
                child: ListView.builder(
                  padding: const EdgeInsets.fromLTRB(12, 4, 12, 24),
                  itemCount: rows.length + 1,
                  itemBuilder: (context, i) => i == 0
                      ? _Summary(ledger: l, type: '${contact?['type'] ?? ''}')
                      : Padding(padding: const EdgeInsets.only(bottom: 8), child: RowCard(child: _Row(row: rows[i - 1], onTap: () => _open(rows[i - 1])))),
                ),
              );
            },
          ),
        ),
      ]),
    );
  }
}

class _Summary extends ConsumerWidget {
  const _Summary({required this.ledger, required this.type});
  final Map<String, dynamic> ledger;
  final String type;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final due = toDouble(ledger['balance_due']);
    final label = due.abs() < 0.005
        ? 'settled'
        : type == 'customer'
            ? (due > 0 ? 'owes_us' : 'we_owe')
            : type == 'supplier'
                ? (due > 0 ? 'we_owe' : 'owes_us')
                : 'balance_due';
    Widget row(String key, String name, {bool always = true}) =>
        always || toDouble(ledger[key]) != 0 ? InfoRow(context.tr(name), fmt.money(toDouble(ledger[key]))) : const SizedBox.shrink();
    return Section(
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Text(context.tr(label), style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant)),
        Text(fmt.money(label == 'balance_due' ? due : due.abs()), style: Theme.of(context).textTheme.headlineMedium?.copyWith(fontWeight: FontWeight.w900)),
        const Divider(height: 24),
        row('beginning_balance', 'opening_balance'),
        row('total_invoice', 'total_sales', always: type != 'supplier'),
        row('total_purchase', 'total_purchases', always: type != 'customer'),
        row('total_paid', 'paid'),
        row('ledger_discount', 'discount', always: false),
      ]),
    );
  }
}

class _Row extends ConsumerWidget {
  const _Row({required this.row, required this.onTap});
  final Map<String, dynamic> row;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final muted = Theme.of(context).colorScheme.onSurfaceVariant;
    final debit = toDouble(row['debit']), credit = toDouble(row['credit']), balance = toDouble(row['balance']);
    String side(double v) => context.tr(v > 0 ? 'debit' : 'credit');
    final note = '${row['note'] ?? ''}';
    final opens = row['transaction_id'] != null && (row['kind'] == 'sell' || row['kind'] == 'purchase');
    return ListTile(
      onTap: opens ? onTap : null,
      title: Text(['${row['type']}', if ('${row['ref_no'] ?? ''}'.isNotEmpty) '${row['ref_no']}'].join('  '),
          style: const TextStyle(fontWeight: FontWeight.w700)),
      subtitle: Text([
        [fmt.date(Fmt.parse(row['date'])), if ('${row['method'] ?? ''}'.isNotEmpty) '${row['method']}'].join('  ·  '),
        if (note.isNotEmpty) note,
      ].join('\n')),
      trailing: TileEnd(children: [
        if (debit != 0 || credit != 0)
          Text('${fmt.money(debit != 0 ? debit : credit)}  ${side(debit - credit)}',
              style: TextStyle(fontWeight: FontWeight.w800, color: credit > 0 ? Brand.tone(context, Brand.success) : null)),
        const SizedBox(height: 4),
        Text('${context.tr('balance')}: ${fmt.money(balance.abs())}${balance.abs() < 0.005 ? '' : ' ${side(balance)}'}', style: TextStyle(fontSize: 12.5, color: muted)),
      ]),
    );
  }
}
