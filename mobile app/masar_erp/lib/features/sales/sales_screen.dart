import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/providers.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/paged_list.dart';
import '../records/record_data.dart';
import '../records/record_form.dart';

/// Sales, drafts and quotations, searchable, filtered by payment status.
class SalesScreen extends ConsumerStatefulWidget {
  const SalesScreen({super.key, this.status});
  final String? status;

  @override
  ConsumerState<SalesScreen> createState() => _SalesScreenState();
}

class _SalesScreenState extends ConsumerState<SalesScreen> {
  late String _status = widget.status ?? 'final';
  String? _payment;
  String _q = '';
  Timer? _t;

  @override
  void didUpdateWidget(covariant SalesScreen old) {
    super.didUpdateWidget(old);
    if (widget.status != null && widget.status != old.status) _status = widget.status!;
  }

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
    if (!me.canAny(['sell.view', 'direct_sell.view', 'direct_sell.access', 'view_own_sell_only'])) {
      return Scaffold(appBar: AppBar(title: Text(context.tr('sales'))), body: EmptyState(icon: Icons.lock_outline, message: context.tr('no_permission')));
    }

    return Scaffold(
      appBar: AppBar(title: Text(context.tr('sales')), actions: [
        if (me.can('direct_sell.access'))
          IconButton(icon: const Icon(Icons.add), tooltip: context.tr('add'), onPressed: () => openRecordForm(context, 'sells', query: {'status': _status})),
      ]),
      body: Column(children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(12, 8, 12, 4),
          child: TextField(
            decoration: InputDecoration(prefixIcon: const Icon(Icons.search), hintText: context.tr('search_sales')),
            onChanged: (v) {
              _t?.cancel();
              _t = Timer(const Duration(milliseconds: 350), () => setState(() => _q = v.trim()));
            },
          ),
        ),
        SingleChildScrollView(
          scrollDirection: Axis.horizontal,
          padding: const EdgeInsets.symmetric(horizontal: 12),
          child: Row(children: [
            for (final s in ['final', 'draft', 'quotation'])
              Padding(
                padding: const EdgeInsetsDirectional.only(end: 6),
                child: ChoiceChip(label: Text(context.tr(s == 'final' ? 'sales' : s)), selected: _status == s, onSelected: (_) => setState(() => _status = s)),
              ),
            if (_status == 'final') ...[
              const SizedBox(width: 8),
              for (final p in ['paid', 'partial', 'due'])
                Padding(
                  padding: const EdgeInsetsDirectional.only(end: 6),
                  child: FilterChip(label: Text(context.tr(p)), selected: _payment == p, onSelected: (v) => setState(() => _payment = v ? p : null)),
                ),
            ],
          ]),
        ),
        Expanded(
          child: PagedList<Map<String, dynamic>>(
            filterKey: '$_status|$_payment|$_q|${ref.watch(recordsRevisionProvider)}',
            fetch: (page) async => PageResult.fromJson(
              await api.get('/sells', query: {
                'status': _status,
                'q': _q,
                'page': page,
                'payment_status': ?(_status == 'final' ? _payment : null),
              }),
              (j) => j,
            ),
            empty: EmptyState(icon: Icons.receipt_long_outlined, message: context.tr('no_results')),
            itemBuilder: (context, s) => ListTile(
              title: Row(children: [
                Expanded(child: Text('${s['invoice_no']}', style: const TextStyle(fontWeight: FontWeight.w700))),
                Text(fmt.money(toDouble(s['final_total'])), style: const TextStyle(fontWeight: FontWeight.w700)),
              ]),
              subtitle: Padding(
                padding: const EdgeInsets.only(top: 4),
                child: Row(children: [
                  Expanded(child: Text('${s['contact_name'] ?? ''}  ·  ${fmt.dateTime(Fmt.parse(s['transaction_date']))}', overflow: TextOverflow.ellipsis)),
                  if (s['status'] == 'final' && s['payment_status'] != null) StatusChip('${s['payment_status']}'),
                ]),
              ),
              onTap: () => context.push('/sales/${s['id']}'),
            ),
          ),
        ),
      ]),
    );
  }
}
