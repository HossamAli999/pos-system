import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/providers.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/motion_art.dart';
import '../pos/pos_providers.dart';
import '../pos/pos_screen.dart';
import 'open_register.dart';

/// The open register's takings by payment method, and closing it.
class RegisterScreen extends ConsumerWidget {
  const RegisterScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final me = ref.watch(meProvider);
    return Scaffold(
      appBar: AppBar(title: Text(context.tr('register'))),
      body: AsyncBody(
        value: ref.watch(registerProvider),
        onRetry: () => ref.invalidate(registerProvider),
        data: (r) {
          if (r == null) return const OpenRegister();
          String m(String k) => fmt.money(toDouble(r[k]));
          return RefreshIndicator(
            onRefresh: () async => ref.invalidate(registerProvider),
            child: ListView(padding: const EdgeInsets.all(12), children: [
              const Center(child: TillArt(open: true)),
              const SizedBox(height: 12),
              Section(
                title: '${r['location_name'] ?? ''}',
                child: Text(context.tr('register_opened_at', {'time': fmt.dateTime(Fmt.parse(r['open_time']))})),
              ),
              Section(
                child: Column(children: [
                  InfoRow(context.tr('opening_cash'), m('cash_in_hand')),
                  InfoRow(context.tr('cash'), m('total_cash')),
                  InfoRow(context.tr('card'), m('total_card')),
                  InfoRow(context.tr('cheque'), m('total_cheque')),
                  InfoRow(context.tr('bank_transfer'), m('total_bank_transfer')),
                  InfoRow(context.tr('other'), m('total_other')),
                  const Divider(),
                  InfoRow(context.tr('total_sales'), m('total_sale'), bold: true),
                  InfoRow(context.tr('refunds'), m('total_refund')),
                  InfoRow(context.tr('expenses'), m('total_expense')),
                  const Divider(),
                  InfoRow(context.tr('expected_cash'), m('expected_cash'), bold: true),
                ]),
              ),
              const SizedBox(height: 8),
              if (me.can('close_cash_register'))
                FilledButton.icon(
                  icon: const Icon(Icons.lock_outline),
                  label: Text(context.tr('close_register')),
                  onPressed: () => _close(context, ref, toDouble(r['expected_cash'])),
                ),
            ]),
          );
        },
      ),
    );
  }

  Future<void> _close(BuildContext context, WidgetRef ref, double expected) async {
    final amount = TextEditingController(text: plain(expected));
    final cards = TextEditingController(text: '0');
    final cheques = TextEditingController(text: '0');
    final note = TextEditingController();
    final ok = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      builder: (c) => Padding(
        padding: EdgeInsets.fromLTRB(16, 16, 16, 16 + MediaQuery.of(c).viewInsets.bottom),
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Text(context.tr('close_register'), style: Theme.of(c).textTheme.titleLarge),
          const SizedBox(height: 12),
          TextField(controller: amount, keyboardType: const TextInputType.numberWithOptions(decimal: true), decoration: InputDecoration(labelText: context.tr('counted_cash'))),
          const SizedBox(height: 10),
          Row(children: [
            Expanded(child: TextField(controller: cards, keyboardType: TextInputType.number, decoration: InputDecoration(labelText: context.tr('total_card')))),
            const SizedBox(width: 8),
            Expanded(child: TextField(controller: cheques, keyboardType: TextInputType.number, decoration: InputDecoration(labelText: context.tr('total_cheques')))),
          ]),
          const SizedBox(height: 10),
          TextField(controller: note, maxLines: 2, decoration: InputDecoration(labelText: context.tr('closing_note'))),
          const SizedBox(height: 16),
          FilledButton(onPressed: () => Navigator.pop(c, true), child: Text(context.tr('close_register'))),
        ]),
      ),
    );
    if (ok != true || !context.mounted) return;
    try {
      final res = await ref.read(apiProvider).post('/cash-register/close', {
        'closing_amount': parseNumber(amount.text) ?? 0,
        'total_card_slips': int.tryParse(cards.text) ?? 0,
        'total_cheques': int.tryParse(cheques.text) ?? 0,
        'closing_note': note.text,
      });
      ref.invalidate(registerProvider);
      if (context.mounted) showDone(context, '${res['message'] ?? context.tr('register_closed_msg')}');
    } catch (e) {
      if (context.mounted) showError(context, e);
    }
  }
}
