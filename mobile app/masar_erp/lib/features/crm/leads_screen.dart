import 'dart:async';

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
import '../../core/widgets/motion.dart';
import '../../core/widgets/paged_list.dart';
import '../../core/widgets/record_list.dart';
import 'crm_data.dart';
import 'lead_form.dart';

/// The pipeline as a strip of stages (how many leads and what they are worth
/// in each), and the chosen stage's leads under it.
class LeadsScreen extends ConsumerStatefulWidget {
  const LeadsScreen({super.key, this.addNow = false});
  final bool addNow;

  @override
  ConsumerState<LeadsScreen> createState() => _LeadsScreenState();
}

class _LeadsScreenState extends ConsumerState<LeadsScreen> {
  int? _pipeline;
  int? _stage;
  String _q = '';
  int _reload = 0;
  Timer? _t;
  late bool _addNow = widget.addNow;

  @override
  void dispose() {
    _t?.cancel();
    super.dispose();
  }

  void _refresh() {
    ref.invalidate(crmBoardProvider);
    setState(() => _reload++);
  }

  Future<void> _add(int? pipeline) async {
    if (await openForm(context, LeadForm(pipelineId: pipeline)) == true && mounted) _refresh();
  }

  @override
  Widget build(BuildContext context) {
    final me = ref.watch(meProvider);
    final api = ref.watch(apiProvider);
    final board = ref.watch(crmBoardProvider);
    final pipelines = board.hasValue ? listOf(board.value!, 'pipelines') : <Map<String, dynamic>>[];
    final pipelineId = _pipeline ?? board.value?['default_pipeline_id'] ?? pipelines.firstOrNull?['id'];
    final pipeline = pipelines.where((p) => p['id'] == pipelineId).firstOrNull;
    final stages = pipeline == null ? <Map<String, dynamic>>[] : listOf(pipeline, 'stages');
    // the form needs the pipeline, so it waits for the board
    if (_addNow && me.can('crm_lead.create') && stages.isNotEmpty) {
      _addNow = false;
      WidgetsBinding.instance.addPostFrameCallback((_) => _add(pipelineId as int?));
    }
    return Scaffold(
      appBar: AppBar(
        title: Text(context.tr('leads')),
        actions: [
          if (me.can('crm_activity.manage'))
            IconButton(icon: const Icon(Icons.event_available_outlined), tooltip: context.tr('follow_ups'), onPressed: () => context.push('/follow-ups')),
          if (pipelines.length > 1)
            PopupMenuButton<int>(
              tooltip: context.tr('pipeline'),
              icon: const Icon(Icons.filter_alt_outlined),
              initialValue: pipelineId as int?,
              onSelected: (v) => setState(() {
                _pipeline = v;
                _stage = null;
              }),
              itemBuilder: (_) => [for (final p in pipelines) PopupMenuItem(value: p['id'] as int, child: Text('${p['name']}'))],
            ),
        ],
      ),
      floatingActionButton: me.can('crm_lead.create') && stages.isNotEmpty
          ? FloatingActionButton.extended(
              icon: const Icon(Icons.person_add_alt),
              label: Text(context.tr('add_lead')),
              onPressed: () => _add(pipelineId as int?),
            )
          : null,
      body: AsyncBody(
        value: board,
        onRetry: () => ref.invalidate(crmBoardProvider),
        data: (_) => pipelines.every((p) => listOf(p, 'stages').isEmpty)
            ? EmptyState(icon: Icons.filter_alt_outlined, message: context.tr('no_pipeline'))
            : Column(children: [
                _Stages(stages: stages, selected: _stage, onSelect: (id) => setState(() => _stage = _stage == id ? null : id)),
                Padding(
                  padding: const EdgeInsets.fromLTRB(12, 4, 12, 6),
                  child: TextField(
                    decoration: InputDecoration(prefixIcon: const Icon(Icons.search), hintText: context.tr('search_leads')),
                    onChanged: (v) {
                      _t?.cancel();
                      _t = Timer(const Duration(milliseconds: 350), () => setState(() => _q = v.trim()));
                    },
                  ),
                ),
                Expanded(
                  child: PagedList<Map<String, dynamic>>(
                    filterKey: '$pipelineId|$_stage|$_q|$_reload',
                    fetch: (page) async => PageResult.fromJson(
                        await api.get('/crm/leads', query: {'pipeline_id': pipelineId, 'stage_id': _stage, 'q': _q, 'page': page}), (j) => j),
                    empty: EmptyState(icon: Icons.person_search_outlined, message: context.tr('no_leads')),
                    itemBuilder: (context, l) => _LeadTile(
                      lead: l,
                      onTap: () async {
                        await context.push('/lead/${l['id']}');
                        if (mounted) _refresh();
                      },
                    ),
                  ),
                ),
              ]),
      ),
    );
  }
}

/// Stage colours: the logo's orange deepening along the way, green when won, grey when lost.
Color stageColor(Map<String, dynamic> s, int i, int count) {
  if (s['is_won'] == true) return Brand.success;
  if (s['is_lost'] == true) return Brand.ink300;
  return Color.lerp(const Color(0xFFF2B184), Brand.brand600, count < 2 ? 1 : i / (count - 1))!;
}

class _Stages extends ConsumerWidget {
  const _Stages({required this.stages, required this.selected, required this.onSelect});
  final List<Map<String, dynamic>> stages;
  final int? selected;
  final ValueChanged<int> onSelect;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final scheme = Theme.of(context).colorScheme;
    final open = stages.where((s) => s['is_won'] != true && s['is_lost'] != true).length;
    return SizedBox(
      height: 106,
      child: ListView.separated(
        scrollDirection: Axis.horizontal,
        padding: const EdgeInsets.fromLTRB(12, 4, 12, 8),
        itemCount: stages.length,
        separatorBuilder: (_, _) => const SizedBox(width: 8),
        itemBuilder: (context, i) {
          final s = stages[i];
          final on = selected == s['id'];
          final color = stageColor(s, i, open);
          return Pressable(
            onTap: () => onSelect(s['id'] as int),
            child: AnimatedContainer(
              duration: reduceMotion(context) ? Duration.zero : const Duration(milliseconds: 220),
              width: 136,
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(
                color: on ? color.withValues(alpha: 0.14) : Theme.of(context).cardTheme.color,
                borderRadius: BorderRadius.circular(16),
                border: Border.all(color: on ? color : scheme.outlineVariant.withValues(alpha: 0.5), width: on ? 1.6 : 1),
              ),
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Container(height: 4, width: 28, decoration: BoxDecoration(color: color, borderRadius: BorderRadius.circular(4))),
                const SizedBox(height: 8),
                Row(children: [
                  Expanded(child: Text('${s['name']}', maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontWeight: FontWeight.w700))),
                  Text('${s['leads']}', style: const TextStyle(fontWeight: FontWeight.w900, fontSize: 18)),
                ]),
                const Spacer(),
                Text(fmt.money(toDouble(s['value'])),
                    maxLines: 1, overflow: TextOverflow.ellipsis, style: Theme.of(context).textTheme.bodySmall?.copyWith(color: scheme.onSurfaceVariant)),
              ]),
            ),
          );
        },
      ),
    );
  }
}

class _LeadTile extends ConsumerWidget {
  const _LeadTile({required this.lead, required this.onTap});
  final Map<String, dynamic> lead;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final name = '${lead['name']}';
    return ListTile(
      onTap: onTap,
      leading: CircleAvatar(
        backgroundColor: Brand.tint(context),
        child: Text(name.isEmpty ? '' : name.characters.first.toUpperCase(), style: TextStyle(color: Theme.of(context).colorScheme.primary, fontWeight: FontWeight.w800)),
      ),
      title: Text(name, style: const TextStyle(fontWeight: FontWeight.w700)),
      subtitle: Text([
        if ('${lead['company_name'] ?? ''}'.isNotEmpty) '${lead['company_name']}',
        '${lead['assigned_to_name'] ?? context.tr('unassigned')}',
      ].join('  ·  '), maxLines: 1, overflow: TextOverflow.ellipsis),
      trailing: TileEnd(children: [
        if (lead['expected_value'] != null) Text(fmt.money(toDouble(lead['expected_value'])), style: const TextStyle(fontWeight: FontWeight.w800)),
        const SizedBox(height: 4),
        StatusChip(lead['status'] == 'open' ? '' : '${lead['status']}', label: '${lead['stage'] ?? lead['status_label']}'),
      ]),
    );
  }
}
