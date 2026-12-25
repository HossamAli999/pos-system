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
import '../../core/widgets/paged_list.dart';
import '../../core/widgets/record_list.dart';
import '../pos/pos_screen.dart';
import 'projects_screen.dart';

/// A project with its task board, one column at a time. Every change comes
/// back with the project as it now stands.
class ProjectScreen extends ConsumerStatefulWidget {
  const ProjectScreen({super.key, required this.id});
  final int id;

  @override
  ConsumerState<ProjectScreen> createState() => _ProjectScreenState();
}

class _ProjectScreenState extends ConsumerState<ProjectScreen> {
  AsyncValue<Map<String, dynamic>> _project = const AsyncLoading();
  String? _status;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final v = await AsyncValue.guard(() async => (await ref.read(apiProvider).get('/projects/${widget.id}'))['data'] as Map<String, dynamic>);
    if (mounted) setState(() => _project = v);
  }

  /// Sends a change and shows the project it returns. False when refused.
  Future<bool> _change(Future<Map<String, dynamic>> Function() call) async {
    try {
      final res = await call();
      if (mounted) setState(() => _project = AsyncData(res['data'] as Map<String, dynamic>));
      return true;
    } catch (e) {
      if (mounted) showError(context, e);
      return false;
    }
  }

  Future<void> _addTask(Map<String, dynamic> p) async {
    final title = TextEditingController();
    final description = TextEditingController();
    int? user;
    DateTime? due;
    final ok = await formSheet<bool>(context, title: context.tr('add_task'), children: (c, setState) => [
          TextField(controller: title, autofocus: true, decoration: InputDecoration(labelText: context.tr('task_title'))),
          const SizedBox(height: 12),
          PickField(label: context.tr('assigned_to'), items: listOf(p, 'users'), value: user, none: context.tr('unassigned'), onChanged: (v) => setState(() => user = v)),
          const SizedBox(height: 12),
          DateField(label: context.tr('due_date'), value: due, clearable: true, onChanged: (v) => setState(() => due = v)),
          const SizedBox(height: 12),
          TextField(controller: description, maxLines: 4, minLines: 2, decoration: InputDecoration(labelText: context.tr('description'))),
          const SizedBox(height: 16),
          FilledButton(
            onPressed: () => title.text.trim().isEmpty ? showError(context, context.tr('subject_required')) : Navigator.pop(c, true),
            child: Text(context.tr('save')),
          ),
        ]);
    if (ok != true) return;
    final api = ref.read(apiProvider);
    if (await _change(() => api.post('/projects/${widget.id}/tasks', {
          'title': title.text.trim(),
          'description': description.text.trim(),
          'assigned_to': user,
          'due_date': due == null ? null : Fmt.apiDate(due!),
        }))) {
      setState(() => _status = 'todo');
    }
  }

  void _openTask(int taskId) => showModalBottomSheet<void>(
        context: context,
        isScrollControlled: true,
        useSafeArea: true,
        builder: (_) => StatefulBuilder(
          builder: (c, setSheet) {
            final p = _project.value!;
            final task = listOf(p, 'tasks').where((t) => t['id'] == taskId).firstOrNull;
            if (task == null) return const SizedBox.shrink();
            return _TaskSheet(
              task: task,
              statuses: listOf(p, 'statuses'),
              canEdit: ref.read(meProvider).can('project.update'),
              change: (call) async {
                final ok = await _change(call);
                if (ok && c.mounted) setSheet(() {});
                return ok;
              },
            );
          },
        ),
      );

  @override
  Widget build(BuildContext context) {
    final me = ref.watch(meProvider);
    final canEdit = me.can('project.update');
    return Scaffold(
      appBar: AppBar(
        title: Text(context.tr('projects')),
        actions: [
          if (canEdit && _project.hasValue)
            IconButton(
              icon: const Icon(Icons.edit_outlined),
              tooltip: context.tr('edit_project'),
              onPressed: () async {
                if (await openForm(context, ProjectForm(project: _project.value)) == true) _load();
              },
            ),
        ],
      ),
      floatingActionButton: canEdit && _project.hasValue
          ? FloatingActionButton.extended(icon: const Icon(Icons.add_task), label: Text(context.tr('add_task')), onPressed: () => _addTask(_project.value!))
          : null,
      body: AsyncBody(
        value: _project,
        onRetry: _load,
        data: (p) {
          final tasks = listOf(p, 'tasks'), statuses = listOf(p, 'statuses');
          int count(String s) => tasks.where((t) => t['status'] == s).length;
          // opens on the first column that has work in it
          final status = _status ?? '${statuses.where((s) => count('${s['key']}') > 0).firstOrNull?['key'] ?? 'todo'}';
          final shown = tasks.where((t) => t['status'] == status).toList();
          final description = '${p['description'] ?? ''}';
          return RefreshIndicator(
            onRefresh: _load,
            child: ListView(padding: const EdgeInsets.fromLTRB(0, 4, 0, 96), children: [
              Padding(
                padding: const EdgeInsets.symmetric(horizontal: 12),
                child: Section(
                  child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                    ProjectSummary(project: p, large: true),
                    if (toDouble(p['hours']) > 0) InfoRow(context.tr('time_spent'), context.tr('hours_short', {'n': ref.watch(fmtProvider).qty(toDouble(p['hours']))}), bold: true),
                    if (description.isNotEmpty) Padding(padding: const EdgeInsets.only(top: 10), child: Text(description)),
                  ]),
                ),
              ),
              FilterChips(
                options: [for (final s in statuses) ('${s['key']}', '${s['label']}  ${count('${s['key']}')}')],
                value: status,
                onChanged: (v) => setState(() => _status = v),
              ),
              const SizedBox(height: 4),
              if (shown.isEmpty)
                Padding(padding: const EdgeInsets.only(top: 24), child: EmptyState(icon: Icons.checklist, message: context.tr('no_tasks')))
              else
                for (final (i, t) in shown.indexed)
                  Padding(
                    padding: const EdgeInsets.fromLTRB(12, 0, 12, 8),
                    child: FadeSlideIn(
                      key: ValueKey('$status-${t['id']}'),
                      index: i < 12 ? i : 0,
                      child: RowCard(child: _TaskTile(task: t, onTap: () => _openTask(t['id'] as int))),
                    ),
                  ),
            ]),
          );
        },
      ),
    );
  }
}

class _TaskTile extends ConsumerWidget {
  const _TaskTile({required this.task, required this.onTap});
  final Map<String, dynamic> task;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final comments = listOf(task, 'comments').length;
    final muted = Theme.of(context).colorScheme.onSurfaceVariant;
    return ListTile(
      onTap: onTap,
      title: Text('${task['title']}', style: const TextStyle(fontWeight: FontWeight.w700)),
      subtitle: Padding(
        padding: const EdgeInsets.only(top: 4),
        child: Wrap(spacing: 14, runSpacing: 4, children: [
          _Meta(Icons.person_outline, '${task['assigned_to_name'] ?? context.tr('unassigned')}', muted),
          if (task['due_date'] != null) _Meta(Icons.event_outlined, fmt.date(Fmt.parse(task['due_date'])), task['late'] == true ? Brand.tone(context, Brand.danger) : muted),
          if (comments > 0) _Meta(Icons.chat_bubble_outline, '$comments', muted),
          if (toDouble(task['hours']) > 0) _Meta(Icons.timer_outlined, context.tr('hours_short', {'n': fmt.qty(toDouble(task['hours']))}), muted),
        ]),
      ),
      trailing: const Icon(Icons.chevron_right),
    );
  }
}

class _Meta extends StatelessWidget {
  const _Meta(this.icon, this.text, this.color);
  final IconData icon;
  final String text;
  final Color color;

  @override
  Widget build(BuildContext context) => Row(mainAxisSize: MainAxisSize.min, children: [
        Icon(icon, size: 15, color: color),
        const SizedBox(width: 4),
        Text(text, style: TextStyle(color: color, fontSize: 13)),
      ]);
}

typedef _Change = Future<bool> Function(Future<Map<String, dynamic>> Function() call);

/// A task in full: move it along, talk about it, log time on it.
class _TaskSheet extends ConsumerStatefulWidget {
  const _TaskSheet({required this.task, required this.statuses, required this.canEdit, required this.change});
  final Map<String, dynamic> task;
  final List<Map<String, dynamic>> statuses;
  final bool canEdit;
  final _Change change;

  @override
  ConsumerState<_TaskSheet> createState() => _TaskSheetState();
}

class _TaskSheetState extends ConsumerState<_TaskSheet> {
  final _comment = TextEditingController();
  bool _busy = false;

  @override
  void dispose() {
    _comment.dispose();
    super.dispose();
  }

  Future<bool> _run(Future<Map<String, dynamic>> Function() call) async {
    if (_busy) return false;
    setState(() => _busy = true);
    final ok = await widget.change(call);
    if (mounted) setState(() => _busy = false);
    return ok;
  }

  Future<void> _logTime() async {
    final hours = TextEditingController();
    final notes = TextEditingController();
    DateTime day = DateTime.now();
    final ok = await formSheet<bool>(context, title: context.tr('log_time'), children: (c, setState) => [
          Row(children: [
            Expanded(
              child: TextField(
                controller: hours,
                autofocus: true,
                keyboardType: const TextInputType.numberWithOptions(decimal: true),
                decoration: InputDecoration(labelText: context.tr('hours')),
              ),
            ),
            const SizedBox(width: 10),
            Expanded(child: DateField(label: context.tr('date'), value: day, onChanged: (v) => setState(() => day = v ?? day))),
          ]),
          const SizedBox(height: 12),
          TextField(controller: notes, decoration: InputDecoration(labelText: context.tr('note'))),
          const SizedBox(height: 16),
          FilledButton(
            onPressed: () {
              final h = parseNumber(hours.text) ?? 0;
              h <= 0 || h > 24 ? showError(context, context.tr('hours_invalid')) : Navigator.pop(c, true);
            },
            child: Text(context.tr('save')),
          ),
        ]);
    if (ok != true) return;
    final api = ref.read(apiProvider);
    await _run(() => api.post('/project-tasks/${widget.task['id']}/time', {'hours': parseNumber(hours.text), 'log_date': Fmt.apiDate(day), 'notes': notes.text.trim()}));
  }

  @override
  Widget build(BuildContext context) {
    final fmt = ref.watch(fmtProvider);
    final api = ref.watch(apiProvider);
    final t = widget.task;
    final comments = listOf(t, 'comments'), logs = listOf(t, 'time_logs');
    final muted = Theme.of(context).colorScheme.onSurfaceVariant;
    final heading = Theme.of(context).textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w800);
    return DraggableScrollableSheet(
      expand: false,
      initialChildSize: 0.75,
      minChildSize: 0.4,
      maxChildSize: 0.95,
      builder: (context, scroll) => Column(children: [
        Expanded(
          child: ListView(controller: scroll, padding: const EdgeInsets.fromLTRB(16, 0, 16, 16), children: [
            Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Expanded(child: Text('${t['title']}', style: Theme.of(context).textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w800))),
              if (widget.canEdit)
                IconButton(
                  icon: const Icon(Icons.delete_outline),
                  tooltip: context.tr('delete_task'),
                  onPressed: () async {
                    if (!await confirm(context, context.tr('delete_task_confirm'), yes: context.tr('delete'), danger: true)) return;
                    if (await _run(() => api.delete('/project-tasks/${t['id']}')) && context.mounted) Navigator.pop(context);
                  },
                ),
            ]),
            if ('${t['description'] ?? ''}'.isNotEmpty) Padding(padding: const EdgeInsets.only(top: 4), child: Text('${t['description']}')),
            const SizedBox(height: 12),
            if (widget.canEdit)
              Wrap(spacing: 8, runSpacing: 4, children: [
                for (final s in widget.statuses)
                  ChoiceChip(
                    label: Text('${s['label']}'),
                    selected: t['status'] == s['key'],
                    onSelected: (_) => t['status'] == s['key'] ? null : _run(() => api.post('/project-tasks/${t['id']}/status', {'status': s['key']})),
                  ),
              ])
            else
              Align(
                alignment: AlignmentDirectional.centerStart,
                child: StatusChip('${t['status']}', label: '${widget.statuses.where((s) => s['key'] == t['status']).firstOrNull?['label'] ?? t['status']}'),
              ),
            const SizedBox(height: 8),
            InfoRow(context.tr('assigned_to'), '${t['assigned_to_name'] ?? context.tr('unassigned')}'),
            if (t['due_date'] != null)
              InfoRow(context.tr('due_date'), fmt.date(Fmt.parse(t['due_date'])), valueColor: t['late'] == true ? Brand.tone(context, Brand.danger) : null),
            const Divider(height: 28),
            Row(children: [
              Expanded(child: Text(context.tr('time_spent'), style: heading)),
              Text(context.tr('hours_short', {'n': fmt.qty(toDouble(t['hours']))}), style: const TextStyle(fontWeight: FontWeight.w800)),
              const SizedBox(width: 8),
              TextButton.icon(icon: const Icon(Icons.timer_outlined), label: Text(context.tr('log_time')), onPressed: _busy ? null : _logTime),
            ]),
            for (final l in logs)
              InfoRow('${l['by']}  ·  ${fmt.date(Fmt.parse(l['date']))}${'${l['notes'] ?? ''}'.isEmpty ? '' : '\n${l['notes']}'}', context.tr('hours_short', {'n': fmt.qty(toDouble(l['hours']))})),
            const Divider(height: 28),
            Text(context.tr('comments'), style: heading),
            const SizedBox(height: 8),
            if (comments.isEmpty) Text(context.tr('no_comments'), style: TextStyle(color: muted)),
            for (final c in comments)
              Container(
                margin: const EdgeInsets.only(bottom: 8),
                padding: const EdgeInsets.all(12),
                decoration: BoxDecoration(color: Brand.tint(context), borderRadius: BorderRadius.circular(14)),
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Text('${c['comment']}'),
                  const SizedBox(height: 4),
                  Text('${c['by']}  ·  ${fmt.dateTime(Fmt.parse(c['at']))}', style: TextStyle(color: muted, fontSize: 12)),
                ]),
              ),
          ]),
        ),
        Padding(
          padding: EdgeInsets.fromLTRB(12, 8, 12, 12 + MediaQuery.of(context).viewInsets.bottom),
          child: Row(children: [
            Expanded(child: TextField(controller: _comment, minLines: 1, maxLines: 4, decoration: InputDecoration(hintText: context.tr('write_comment')))),
            const SizedBox(width: 8),
            IconButton.filled(
              icon: const Icon(Icons.send),
              tooltip: context.tr('write_comment'),
              onPressed: _busy
                  ? null
                  : () async {
                      final text = _comment.text.trim();
                      if (text.isEmpty) return;
                      if (await _run(() => api.post('/project-tasks/${t['id']}/comments', {'comment': text}))) _comment.clear();
                    },
            ),
          ]),
        ),
      ]),
    );
  }
}
