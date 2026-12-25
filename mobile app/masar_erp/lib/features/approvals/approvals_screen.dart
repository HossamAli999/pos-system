import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/lookups.dart';
import '../../core/providers.dart';
import '../../core/theme.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/fields.dart';
import '../../core/widgets/motion.dart';

final approvalsProvider = FutureProvider.autoDispose<List<Map<String, dynamic>>>((ref) async => listOf(await ref.watch(apiProvider).get('/approvals'), 'data'));

/// What waits for this user's decision, across every module with a workflow.
class ApprovalsScreen extends ConsumerWidget {
  const ApprovalsScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final value = ref.watch(approvalsProvider);
    return Scaffold(
      appBar: AppBar(title: Text(context.tr('approvals'))),
      body: AsyncBody(
        value: value,
        onRetry: () => ref.invalidate(approvalsProvider),
        data: (rows) => RefreshIndicator(
          onRefresh: () async => ref.invalidate(approvalsProvider),
          child: rows.isEmpty
              ? ListView(children: [const SizedBox(height: 80), EmptyState(icon: Icons.task_alt, message: context.tr('no_approvals'))])
              : ListView(padding: const EdgeInsets.fromLTRB(12, 4, 12, 24), children: [
                  for (final (i, r) in rows.indexed)
                    FadeSlideIn(key: ValueKey(r['id']), index: i < 12 ? i : 0, child: _ApprovalCard(row: r)),
                ]),
        ),
      ),
    );
  }
}

class _ApprovalCard extends ConsumerStatefulWidget {
  const _ApprovalCard({required this.row});
  final Map<String, dynamic> row;

  @override
  ConsumerState<_ApprovalCard> createState() => _ApprovalCardState();
}

class _ApprovalCardState extends ConsumerState<_ApprovalCard> {
  bool _busy = false;

  Future<void> _decide(String action) async {
    final comment = TextEditingController();
    final reject = action == 'rejected';
    final ok = await formSheet<bool>(
      context,
      title: '${context.tr(reject ? 'reject' : 'approve')}: ${widget.row['title']}',
      children: (c, _) => [
        TextField(controller: comment, maxLines: 3, minLines: 2, decoration: InputDecoration(labelText: context.tr(reject ? 'reject_reason' : 'comment_optional'))),
        const SizedBox(height: 14),
        FilledButton(
          style: reject ? FilledButton.styleFrom(backgroundColor: Brand.danger) : null,
          onPressed: () => Navigator.pop(c, true),
          child: Text(context.tr(reject ? 'reject' : 'approve')),
        ),
      ],
    );
    if (ok != true || !mounted) return;
    setState(() => _busy = true);
    try {
      final res = await ref.read(apiProvider).post('/approvals/${widget.row['id']}/decide', {'action': action, 'comment': comment.text});
      if (mounted) showDone(context, '${res['message']}');
      ref.invalidate(approvalsProvider);
    } catch (e) {
      if (mounted) showError(context, e);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final fmt = ref.watch(fmtProvider);
    final r = widget.row;
    final muted = Theme.of(context).colorScheme.onSurfaceVariant;
    final canApprove = r['can_approve'] == true;
    return Section(
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text('${r['title']}', style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 17)),
              Text('${r['workflow']}', style: TextStyle(color: muted)),
            ]),
          ),
          if (toDouble(r['steps']) > 1) StatusChip('pending', label: context.tr('step_of', {'n': r['step'], 'total': r['steps']})),
        ]),
        const Divider(height: 24),
        for (final d in listOf(r, 'details')) InfoRow('${d['label']}', d['date'] != null ? fmt.date(Fmt.parse(d['date'])) : '${d['value']}'),
        const SizedBox(height: 8),
        Text('${context.tr('requested_by', {'name': r['requested_by']})}  ·  ${fmt.dateTime(Fmt.parse(r['requested_at']))}', style: TextStyle(color: muted, fontSize: 13)),
        for (final h in listOf(r, 'history'))
          Padding(
            padding: const EdgeInsets.only(top: 6),
            child: Row(children: [
              Icon(h['action'] == 'approved' ? Icons.check_circle : Icons.cancel,
                  size: 16, color: Brand.tone(context, h['action'] == 'approved' ? Brand.success : Brand.danger)),
              const SizedBox(width: 6),
              Expanded(
                child: Text(['${h['by']}: ${h['action_label']}', if ('${h['comment'] ?? ''}'.isNotEmpty) '«${h['comment']}»'].join('  '),
                    style: const TextStyle(fontSize: 13)),
              ),
            ]),
          ),
        const SizedBox(height: 14),
        if (!canApprove) Padding(padding: const EdgeInsets.only(bottom: 10), child: Text('${r['blocked']}', style: TextStyle(color: muted))),
        Row(children: [
          if (canApprove) ...[
            Expanded(child: FilledButton(onPressed: _busy ? null : () => _decide('approved'), child: Text(context.tr('approve')))),
            const SizedBox(width: 8),
          ],
          Expanded(
            child: OutlinedButton(
              style: OutlinedButton.styleFrom(minimumSize: const Size(64, 50), foregroundColor: Brand.tone(context, Brand.danger)),
              onPressed: _busy ? null : () => _decide('rejected'),
              child: Text(context.tr('reject')),
            ),
          ),
        ]),
      ]),
    );
  }
}
