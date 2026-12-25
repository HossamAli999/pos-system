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
import '../pos/pos_screen.dart';

final accountsProvider = FutureProvider.autoDispose<Map<String, dynamic>>((ref) => ref.watch(apiProvider).get('/accounts'));

/// Payment accounts with their balances; a fund transfer from here, a deposit
/// and the account's movements from each account.
class AccountsScreen extends ConsumerWidget {
  const AccountsScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final value = ref.watch(accountsProvider);
    final accounts = value.hasValue ? (value.value!['data'] as List).cast<Map<String, dynamic>>() : <Map<String, dynamic>>[];
    return Scaffold(
      appBar: AppBar(title: Text(context.tr('payment_accounts')), actions: [
        IconButton(icon: const Icon(Icons.category_outlined), tooltip: context.tr('account_types'), onPressed: () => context.push('/records/account-types')),
      ]),
      floatingActionButton: accounts.length < 2
          ? null
          : FloatingActionButton.extended(
              icon: const Icon(Icons.swap_horiz),
              label: Text(context.tr('fund_transfer')),
              onPressed: () async {
                if (await moveMoney(context, ref, accounts: accounts)) ref.invalidate(accountsProvider);
              },
            ),
      body: AsyncBody(
        value: value,
        onRetry: () => ref.invalidate(accountsProvider),
        data: (d) {
          if (accounts.isEmpty) return EmptyState(icon: Icons.account_balance_outlined, message: context.tr('no_accounts'));
          return RefreshIndicator(
            onRefresh: () async => ref.invalidate(accountsProvider),
            child: ListView(padding: const EdgeInsets.fromLTRB(12, 12, 12, 88), children: [
              Section(
                child: Row(children: [
                  Expanded(child: Text(context.tr('total_balance'), style: Theme.of(context).textTheme.titleMedium)),
                  Text(fmt.money(toDouble(d['total'])), style: Theme.of(context).textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w800)),
                ]),
              ),
              for (final a in accounts)
                Card(
                  margin: const EdgeInsets.only(top: 8),
                  child: ListTile(
                    leading: CircleAvatar(backgroundColor: Brand.tint(context), child: Icon(Icons.account_balance_wallet_outlined, color: Theme.of(context).colorScheme.primary)),
                    title: Text('${a['name']}', style: const TextStyle(fontWeight: FontWeight.w700)),
                    subtitle: Text([a['account_number'], a['account_type']].where((e) => (e ?? '') != '').join('  ·  ')),
                    trailing: Text(fmt.money(toDouble(a['balance'])),
                        style: TextStyle(fontWeight: FontWeight.w800, color: toDouble(a['balance']) < 0 ? Brand.tone(context, Brand.danger) : null)),
                    onTap: () async {
                      await Navigator.of(context).push(MaterialPageRoute(builder: (_) => AccountScreen(id: a['id'] as int, accounts: accounts)));
                      ref.invalidate(accountsProvider);
                    },
                  ),
                ),
            ]),
          );
        },
      ),
    );
  }
}

/// A fund transfer (from → to) or, with [depositTo], a deposit into that
/// account, optionally from another. True when saved.
Future<bool> moveMoney(BuildContext context, WidgetRef ref, {required List<Map<String, dynamic>> accounts, int? depositTo, int? from}) async {
  int? fromId = from;
  int? toId = depositTo;
  final amount = TextEditingController();
  final note = TextEditingController();
  final deposit = depositTo != null;
  final ok = await showModalBottomSheet<bool>(
    context: context,
    isScrollControlled: true,
    builder: (c) => StatefulBuilder(
      builder: (c, setState) => Padding(
        padding: EdgeInsets.fromLTRB(16, 16, 16, 16 + MediaQuery.of(c).viewInsets.bottom),
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Text(context.tr(deposit ? 'deposit' : 'fund_transfer'), style: Theme.of(c).textTheme.titleLarge),
          const SizedBox(height: 12),
          DropdownButtonFormField<int?>(
            initialValue: fromId,
            isExpanded: true,
            decoration: InputDecoration(labelText: context.tr(deposit ? 'from_account_optional' : 'from_account')),
            items: [
              if (deposit) DropdownMenuItem(value: null, child: Text(context.tr('none'))),
              for (final a in accounts)
                if (a['id'] != toId) DropdownMenuItem(value: a['id'] as int, child: Text('${a['name']}')),
            ],
            onChanged: (v) => setState(() => fromId = v),
          ),
          if (!deposit) ...[
            const SizedBox(height: 10),
            DropdownButtonFormField<int>(
              initialValue: toId,
              isExpanded: true,
              decoration: InputDecoration(labelText: context.tr('to_account')),
              items: [
                for (final a in accounts)
                  if (a['id'] != fromId) DropdownMenuItem(value: a['id'] as int, child: Text('${a['name']}')),
              ],
              onChanged: (v) => setState(() => toId = v),
            ),
          ],
          const SizedBox(height: 10),
          TextField(
            controller: amount,
            keyboardType: const TextInputType.numberWithOptions(decimal: true),
            decoration: InputDecoration(labelText: context.tr('amount')),
          ),
          const SizedBox(height: 10),
          TextField(controller: note, decoration: InputDecoration(labelText: context.tr('note'))),
          const SizedBox(height: 16),
          FilledButton(onPressed: () => Navigator.pop(c, true), child: Text(context.tr('save'))),
        ]),
      ),
    ),
  );
  if (ok != true || !context.mounted) return false;
  final value = parseNumber(amount.text) ?? 0;
  if (value <= 0 || toId == null || (!deposit && fromId == null)) {
    showError(context, context.tr('transfer_incomplete'));
    return false;
  }
  try {
    final api = ref.read(apiProvider);
    deposit
        ? await api.post('/accounts/deposit', {'account_id': toId, 'from_account': fromId, 'amount': value, 'note': note.text})
        : await api.post('/accounts/transfer', {'from_account': fromId, 'to_account': toId, 'amount': value, 'note': note.text});
    if (context.mounted) showDone(context, context.tr('saved'));
    return true;
  } catch (e) {
    if (context.mounted) showError(context, e);
    return false;
  }
}

class AccountScreen extends ConsumerStatefulWidget {
  const AccountScreen({super.key, required this.id, required this.accounts});
  final int id;
  final List<Map<String, dynamic>> accounts;

  @override
  ConsumerState<AccountScreen> createState() => _AccountScreenState();
}

class _AccountScreenState extends ConsumerState<AccountScreen> {
  int _reload = 0;
  Map<String, dynamic>? _account;

  @override
  Widget build(BuildContext context) {
    final api = ref.watch(apiProvider);
    final fmt = ref.watch(fmtProvider);
    final name = _account?['name'] ?? widget.accounts.where((a) => a['id'] == widget.id).firstOrNull?['name'] ?? '';
    final open = _account?['is_closed'] != true;
    return Scaffold(
      appBar: AppBar(title: Text('$name')),
      floatingActionButton: !open
          ? null
          : FloatingActionButton.extended(
              icon: const Icon(Icons.add),
              label: Text(context.tr('deposit')),
              onPressed: () async {
                if (await moveMoney(context, ref, accounts: widget.accounts, depositTo: widget.id)) setState(() => _reload++);
              },
            ),
      body: Column(children: [
        if (_account != null)
          Padding(
            padding: const EdgeInsets.all(12),
            child: Section(
              child: Row(children: [
                Expanded(child: Text(context.tr('balance'), style: Theme.of(context).textTheme.titleMedium)),
                Text(fmt.money(toDouble(_account!['balance'])),
                    style: Theme.of(context).textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w800)),
              ]),
            ),
          ),
        Expanded(
          child: PagedList<Map<String, dynamic>>(
            filterKey: '$_reload',
            fetch: (page) async {
              final res = await api.get('/accounts/${widget.id}', query: {'page': page});
              if (page == 1) {
                WidgetsBinding.instance.addPostFrameCallback((_) {
                  if (mounted) setState(() => _account = (res['account'] as Map).cast<String, dynamic>());
                });
              }
              return PageResult.fromJson(res, (j) => j);
            },
            empty: EmptyState(icon: Icons.receipt_long_outlined, message: context.tr('no_movements')),
            itemBuilder: (context, r) {
              final credit = r['type'] == 'credit';
              return ListTile(
                leading: Icon(credit ? Icons.south_west : Icons.north_east, color: credit ? Brand.tone(context, Brand.success) : Brand.tone(context, Brand.danger)),
                title: Text('${r['description']}'),
                subtitle: Text([
                  fmt.dateTime(Fmt.parse(r['operation_date'])),
                  if (r['reference'] != null) '${r['reference']}',
                  if (r['contact'] != null) '${r['contact']}',
                  if ((r['note'] ?? '').toString().isNotEmpty) '${r['note']}',
                ].join('  ·  ')),
                trailing: TileEnd(children: [
                  Text('${credit ? '+' : '−'}${fmt.money(toDouble(r['amount']))}',
                      style: TextStyle(fontWeight: FontWeight.w800, color: credit ? Brand.tone(context, Brand.success) : Brand.tone(context, Brand.danger))),
                  Text(fmt.money(toDouble(r['balance'])), style: Theme.of(context).textTheme.bodySmall),
                ]),
              );
            },
          ),
        ),
      ]),
    );
  }
}
