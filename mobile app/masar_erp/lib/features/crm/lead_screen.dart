import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/lookups.dart';
import '../../core/providers.dart';
import '../../core/theme.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/fields.dart';
import '../../core/widgets/motion.dart';
import '../../core/widgets/record_list.dart';
import '../inventory/item_picker.dart';
import 'activity_sheet.dart';
import 'crm_data.dart';
import 'lead_form.dart';
import 'leads_screen.dart';

/// One lead: where it stands, how to reach them, what happens next, and
/// turning it into a customer or a quotation.
class LeadScreen extends ConsumerStatefulWidget {
  const LeadScreen({super.key, required this.id});
  final int id;

  @override
  ConsumerState<LeadScreen> createState() => _LeadScreenState();
}

class _LeadScreenState extends ConsumerState<LeadScreen> {
  bool _busy = false;

  void _refresh() => ref.invalidate(leadProvider(widget.id));

  Future<Map<String, dynamic>?> _post(String path, [Object? body]) async {
    setState(() => _busy = true);
    try {
      final res = await ref.read(apiProvider).post(path, body);
      _refresh();
      return res;
    } catch (e) {
      if (mounted) showError(context, e);
      return null;
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _move(Map<String, dynamic> stage) async {
    if (await _post('/crm/leads/${widget.id}/stage', {'stage_id': stage['id']}) != null && mounted) {
      showDone(context, context.tr('stage_moved', {'stage': stage['name']}));
    }
  }

  Future<void> _toQuotation() async {
    int? location = ref.read(currentLocationProvider);
    final ok = await formSheet<bool>(context, title: context.tr('convert_quotation'), children: (c, setState) => [
          LocationField(value: location, onChanged: (v) => setState(() => location = v)),
          const SizedBox(height: 14),
          FilledButton(onPressed: () => Navigator.pop(c, true), child: Text(context.tr('convert_quotation'))),
        ]);
    if (ok != true || location == null) return;
    final res = await _post('/crm/leads/${widget.id}/convert-to-quotation', {'location_id': location});
    if (res != null && mounted) context.push('/sales/${(res['data'] as Map)['sale_id']}');
  }

  @override
  Widget build(BuildContext context) {
    final me = ref.watch(meProvider);
    final fmt = ref.watch(fmtProvider);
    final value = ref.watch(leadProvider(widget.id));
    final canEdit = me.can('crm_lead.update');
    final canFollow = me.can('crm_activity.manage');
    return Scaffold(
      appBar: AppBar(
        title: Text('${value.value?['lead_number'] ?? ''}'),
        actions: [
          if (canEdit && value.hasValue)
            IconButton(
              icon: const Icon(Icons.edit_outlined),
              tooltip: context.tr('edit_lead'),
              onPressed: () async {
                if (await openForm(context, LeadForm(lead: value.value)) == true) _refresh();
              },
            ),
        ],
      ),
      body: AsyncBody(
        value: value,
        onRetry: _refresh,
        data: (l) {
          final phone = '${l['phone'] ?? ''}', email = '${l['email'] ?? ''}', company = '${l['company_name'] ?? ''}';
          final activities = listOf(l, 'activities'), products = listOf(l, 'products'), history = listOf(l, 'history');
          return RefreshIndicator(
            onRefresh: () async => _refresh(),
            child: ListView(padding: const EdgeInsets.fromLTRB(12, 4, 12, 24), children: [
              Section(
                child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                  Text('${l['name']}', style: Theme.of(context).textTheme.headlineSmall?.copyWith(fontWeight: FontWeight.w900)),
                  if (company.isNotEmpty) Text(company, style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant)),
                  if (l['expected_value'] != null)
                    Padding(
                      padding: const EdgeInsets.only(top: 10),
                      child: Text(fmt.money(toDouble(l['expected_value'])),
                          style: Theme.of(context).textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w800, color: Theme.of(context).colorScheme.primary)),
                    ),
                  if (phone.isNotEmpty || email.isNotEmpty)
                    Padding(
                      padding: const EdgeInsets.only(top: 14),
                      child: Row(children: [
                        if (phone.isNotEmpty)
                          Expanded(
                            child: FilledButton.icon(icon: const Icon(Icons.call), label: FittedBox(fit: BoxFit.scaleDown, child: Text(phone, textDirection: TextDirection.ltr)), onPressed: () => callPhone(phone)),
                          ),
                        if (phone.isNotEmpty && email.isNotEmpty) const SizedBox(width: 8),
                        if (email.isNotEmpty)
                          Expanded(
                            child: OutlinedButton.icon(
                              style: OutlinedButton.styleFrom(minimumSize: const Size(64, 50)),
                              icon: const Icon(Icons.mail_outline),
                              label: Text(context.tr('email')),
                              onPressed: () => launchUrl(Uri.parse('mailto:$email')),
                            ),
                          ),
                      ]),
                    ),
                ]),
              ),
              Section(
                title: context.tr('stage'),
                child: _StagePath(stages: listOf(l, 'stages'), current: l['stage_id'] as int?, onTap: canEdit && !_busy ? _move : null),
              ),
              Section(
                title: context.tr('activities'),
                trailing: canFollow
                    ? TextButton.icon(
                        icon: const Icon(Icons.add),
                        label: Text(context.tr('add')),
                        onPressed: () async {
                          final users = listOf(ref.read(crmBoardProvider).value ?? const {}, 'users');
                          if (await addActivity(context, ref, leadId: widget.id, users: users)) _refresh();
                        },
                      )
                    : null,
                child: activities.isEmpty
                    ? Text(context.tr('no_activities'), style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant))
                    : Column(children: [
                        for (final a in activities)
                          ActivityRow(activity: a, onDone: canFollow && a['is_done'] != true ? () => _post('/crm/activities/${a['id']}/complete') : null),
                      ]),
              ),
              if (products.isNotEmpty)
                Section(
                  title: context.tr('interested_in'),
                  child: Column(children: [
                    for (final p in products)
                      InfoRow('${p['name']}', '${fmt.qty(toDouble(p['quantity']))} × ${fmt.money(toDouble(p['unit_price']))}'),
                  ]),
                ),
              Section(
                title: context.tr('details'),
                child: Column(children: [
                  InfoRow(context.tr('assigned_to'), '${l['assigned_to_name'] ?? context.tr('unassigned')}'),
                  if (l['source'] != null) InfoRow(context.tr('source'), '${l['source']}'),
                  if (l['expected_close_date'] != null) InfoRow(context.tr('expected_close'), fmt.date(Fmt.parse(l['expected_close_date']))),
                ]),
              ),
              if (canEdit || l['contact_id'] != null)
                Row(children: [
                  Expanded(
                    child: l['contact_id'] != null
                        ? OutlinedButton.icon(
                            style: OutlinedButton.styleFrom(minimumSize: const Size(64, 50)),
                            icon: const Icon(Icons.person_outline),
                            label: Text(context.tr('open_customer')),
                            onPressed: () => context.push('/contact/${l['contact_id']}'),
                          )
                        : OutlinedButton.icon(
                            style: OutlinedButton.styleFrom(minimumSize: const Size(64, 50)),
                            icon: const Icon(Icons.how_to_reg_outlined),
                            label: Text(context.tr('convert_customer')),
                            onPressed: _busy
                                ? null
                                : () async {
                                    final name = company.isNotEmpty ? company : '${l['name']}';
                                    if (!await confirm(context, context.tr('convert_customer_confirm', {'name': name}), yes: context.tr('convert_customer'))) return;
                                    if (await _post('/crm/leads/${widget.id}/convert-to-customer') != null && context.mounted) showDone(context, context.tr('converted'));
                                  },
                          ),
                  ),
                  if (canEdit && products.isNotEmpty) ...[
                    const SizedBox(width: 8),
                    Expanded(
                      child: FilledButton.icon(
                        icon: const Icon(Icons.request_quote_outlined),
                        label: Text(context.tr('convert_quotation')),
                        onPressed: _busy ? null : _toQuotation,
                      ),
                    ),
                  ],
                ]),
              if (history.isNotEmpty) ...[
                const SizedBox(height: 12),
                Section(
                  title: context.tr('stage_history'),
                  child: Column(children: [
                    for (final h in history) InfoRow('${h['stage']}', '${fmt.dateTime(Fmt.parse(h['at']))}\n${h['by']}'),
                  ]),
                ),
              ],
            ]),
          );
        },
      ),
    );
  }
}

/// The pipeline as a path: stages behind the lead filled, a tap moves it.
class _StagePath extends StatelessWidget {
  const _StagePath({required this.stages, required this.current, this.onTap});
  final List<Map<String, dynamic>> stages;
  final int? current;
  final ValueChanged<Map<String, dynamic>>? onTap;

  @override
  Widget build(BuildContext context) {
    final at = stages.indexWhere((s) => s['id'] == current);
    final open = stages.where((s) => s['is_won'] != true && s['is_lost'] != true).length;
    final lost = at >= 0 && stages[at]['is_lost'] == true;
    final muted = Theme.of(context).colorScheme.onSurfaceVariant;
    return Column(children: [
      for (final (i, s) in stages.indexed)
        InkWell(
          borderRadius: BorderRadius.circular(12),
          onTap: onTap == null || i == at ? null : () => onTap!(s),
          child: ConstrainedBox(
            constraints: const BoxConstraints(minHeight: 48),
            child: Row(children: [
              Builder(builder: (context) {
                final passed = !lost && i < at && s['is_lost'] != true;
                final color = stageColor(s, i, open);
                return AnimatedContainer(
                  duration: reduceMotion(context) ? Duration.zero : const Duration(milliseconds: 300),
                  width: 26,
                  height: 26,
                  margin: const EdgeInsets.symmetric(horizontal: 4),
                  decoration: BoxDecoration(
                    shape: BoxShape.circle,
                    color: i == at ? color : (passed ? color.withValues(alpha: 0.35) : Colors.transparent),
                    border: Border.all(color: i == at || passed ? color : Theme.of(context).colorScheme.outlineVariant, width: 2),
                  ),
                  child: i == at ? Icon(s['is_lost'] == true ? Icons.close : Icons.check, size: 16, color: Colors.white) : null,
                );
              }),
              const SizedBox(width: 10),
              Expanded(child: Text('${s['name']}', style: TextStyle(fontWeight: i == at ? FontWeight.w800 : FontWeight.w500, color: i == at ? null : muted))),
              if (toDouble(s['probability']) > 0) Text('${toDouble(s['probability']).round()}%', style: TextStyle(color: muted, fontSize: 13)),
              const SizedBox(width: 6),
            ]),
          ),
        ),
    ]);
  }
}

/// A follow-up with its tick; [title] adds whose it is where lists are mixed.
class ActivityRow extends ConsumerWidget {
  const ActivityRow({super.key, required this.activity, this.onDone, this.onTap, this.title});
  final Map<String, dynamic> activity;
  final VoidCallback? onDone;
  final VoidCallback? onTap;
  final String? title;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final a = activity;
    final done = a['is_done'] == true;
    final muted = Theme.of(context).colorScheme.onSurfaceVariant;
    final phone = '${a['phone'] ?? ''}';
    return InkWell(
      onTap: onTap,
      borderRadius: BorderRadius.circular(12),
      child: Padding(
        padding: const EdgeInsets.symmetric(vertical: 4),
        child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          IconButton(
            icon: AnimatedSwitcher(
              duration: reduceMotion(context) ? Duration.zero : const Duration(milliseconds: 220),
              child: Icon(done ? Icons.check_circle : Icons.radio_button_unchecked, key: ValueKey(done), color: done ? Brand.tone(context, Brand.success) : muted),
            ),
            tooltip: context.tr('mark_done'),
            onPressed: onDone,
          ),
          Expanded(
            child: Padding(
              padding: const EdgeInsets.only(top: 10),
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text('${a['subject']}', style: TextStyle(fontWeight: FontWeight.w700, decoration: done ? TextDecoration.lineThrough : null, color: done ? muted : null)),
                if (title != null) Text(title!, style: TextStyle(color: muted)),
                if ('${a['description'] ?? ''}'.isNotEmpty) Text('${a['description']}', style: TextStyle(color: muted)),
                const SizedBox(height: 2),
                Row(children: [
                  Icon(activityIcon('${a['type']}'), size: 15, color: muted),
                  const SizedBox(width: 4),
                  Flexible(
                    child: Text(
                      ['${a['type_label']}', a['due_date'] == null ? context.tr('no_date') : fmt.dateTime(Fmt.parse(a['due_date']))].join('  ·  '),
                      style: TextStyle(fontSize: 13, color: a['overdue'] == true ? Brand.tone(context, Brand.danger) : muted),
                    ),
                  ),
                ]),
              ]),
            ),
          ),
          if (phone.isNotEmpty) IconButton(icon: Icon(Icons.call_outlined, color: Theme.of(context).colorScheme.primary), tooltip: context.tr('call'), onPressed: () => callPhone(phone)),
        ]),
      ),
    );
  }
}
