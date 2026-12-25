import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/providers.dart';
import '../../core/theme.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/fields.dart';
import '../../core/widgets/record_list.dart';
import '../contacts/contact_picker.dart';

class ProjectsScreen extends ConsumerStatefulWidget {
  const ProjectsScreen({super.key, this.addNow = false});
  final bool addNow;

  @override
  ConsumerState<ProjectsScreen> createState() => _ProjectsScreenState();
}

class _ProjectsScreenState extends ConsumerState<ProjectsScreen> {
  String _status = '';

  @override
  Widget build(BuildContext context) {
    final me = ref.watch(meProvider);
    return RecordListScreen(
      title: context.tr('projects'),
      path: '/projects',
      searchHint: context.tr('search_projects'),
      emptyIcon: Icons.folder_open_outlined,
      addLabel: context.tr('add_project'),
      addNow: widget.addNow,
      onAdd: me.can('project.create') ? (c) => openForm(c, const ProjectForm()) : null,
      filters: {'status': _status},
      filterBar: FilterChips(
        options: [('', context.tr('all')), for (final s in ['active', 'on_hold', 'completed', 'cancelled']) (s, context.tr(s))],
        value: _status,
        onChanged: (v) => setState(() => _status = v),
      ),
      itemBuilder: (context, p, reload) => InkWell(
        onTap: () async {
          await context.push('/projects/${p['id']}');
          reload();
        },
        child: Padding(padding: const EdgeInsets.all(16), child: ProjectSummary(project: p)),
      ),
    );
  }
}

/// A project's name, client, dates and how far its tasks have got.
class ProjectSummary extends ConsumerWidget {
  const ProjectSummary({super.key, required this.project, this.large = false});
  final Map<String, dynamic> project;
  final bool large;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final p = project;
    final total = toDouble(p['tasks_count']).toInt(), done = toDouble(p['done_count']).toInt(), late = toDouble(p['late_count']).toInt();
    final muted = Theme.of(context).colorScheme.onSurfaceVariant;
    final dates = [p['start_date'], p['end_date']].where((d) => d != null).map((d) => fmt.date(Fmt.parse(d))).join(' – ');
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Expanded(child: Text('${p['name']}', style: TextStyle(fontWeight: FontWeight.w800, fontSize: large ? 22 : 16))),
        const SizedBox(width: 8),
        StatusChip('${p['status']}', label: '${p['status_label']}'),
      ]),
      if (p['contact'] != null) Text('${p['contact']}', style: TextStyle(color: muted)),
      const SizedBox(height: 12),
      ProgressBar(value: total == 0 ? 0 : done / total),
      const SizedBox(height: 8),
      Row(children: [
        Expanded(
          child: Text.rich(TextSpan(children: [
            TextSpan(text: total == 0 ? context.tr('no_tasks_yet') : context.tr('tasks_done', {'n': done, 'total': total})),
            if (late > 0) TextSpan(text: '   ${context.tr('late_tasks', {'n': late})}', style: TextStyle(color: Brand.tone(context, Brand.danger), fontWeight: FontWeight.w700)),
          ]), style: TextStyle(color: muted, fontSize: 13)),
        ),
        if (dates.isNotEmpty) Text(dates, style: TextStyle(color: muted, fontSize: 13)),
      ]),
    ]);
  }
}

class ProjectForm extends ConsumerStatefulWidget {
  const ProjectForm({super.key, this.project});
  final Map<String, dynamic>? project;

  @override
  ConsumerState<ProjectForm> createState() => _ProjectFormState();
}

class _ProjectFormState extends ConsumerState<ProjectForm> {
  late final _name = TextEditingController(text: '${widget.project?['name'] ?? ''}');
  late final _description = TextEditingController(text: '${widget.project?['description'] ?? ''}');
  late DateTime? _start = Fmt.parse(widget.project?['start_date']);
  late DateTime? _end = Fmt.parse(widget.project?['end_date']);
  late int? _contact = widget.project?['contact_id'] as int?;
  late String? _contactName = widget.project?['contact'] as String?;
  late String _status = '${widget.project?['status'] ?? 'active'}';
  bool _busy = false;

  @override
  void dispose() {
    _name.dispose();
    _description.dispose();
    super.dispose();
  }

  Future<void> _save() async {
    if (_name.text.trim().isEmpty) {
      showError(context, context.tr('name_required'));
      return;
    }
    if (_start != null && _end != null && _end!.isBefore(_start!)) {
      showError(context, context.tr('dates_reversed'));
      return;
    }
    setState(() => _busy = true);
    try {
      final body = {
        'name': _name.text.trim(),
        'description': _description.text.trim(),
        'contact_id': _contact,
        'start_date': _start == null ? null : Fmt.apiDate(_start!),
        'end_date': _end == null ? null : Fmt.apiDate(_end!),
      };
      final api = ref.read(apiProvider);
      widget.project == null ? await api.post('/projects', body) : await api.put('/projects/${widget.project!['id']}', {...body, 'status': _status});
      if (mounted) Navigator.pop(context, true);
    } catch (e) {
      if (mounted) showError(context, e);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    const gap = SizedBox(height: 12);
    return Scaffold(
      appBar: AppBar(title: Text(context.tr(widget.project == null ? 'add_project' : 'edit_project'))),
      body: ListView(padding: const EdgeInsets.all(12), children: [
        Section(
          child: Column(children: [
            TextField(controller: _name, decoration: InputDecoration(labelText: context.tr('project_name'))),
            gap,
            InkWell(
              borderRadius: BorderRadius.circular(14),
              onTap: () async {
                final c = await pickContact(context);
                if (c != null) {
                  setState(() {
                    _contact = c['id'] as int;
                    _contactName = '${c['name'] ?? c['supplier_business_name'] ?? ''}';
                  });
                }
              },
              child: InputDecorator(
                isEmpty: _contact == null,
                decoration: InputDecoration(
                  labelText: context.tr('client'),
                  suffixIcon: _contact == null
                      ? const Icon(Icons.person_search_outlined)
                      : IconButton(icon: const Icon(Icons.close, size: 18), tooltip: context.tr('clear'), onPressed: () => setState(() => _contact = null)),
                ),
                child: _contact == null ? null : Text(_contactName ?? ''),
              ),
            ),
            gap,
            Row(children: [
              Expanded(child: DateField(label: context.tr('start_date'), value: _start, clearable: true, onChanged: (v) => setState(() => _start = v))),
              const SizedBox(width: 10),
              Expanded(child: DateField(label: context.tr('end_date'), value: _end, clearable: true, first: _start, onChanged: (v) => setState(() => _end = v))),
            ]),
            if (widget.project != null) ...[
              gap,
              DropdownButtonFormField<String>(
                initialValue: _status,
                decoration: InputDecoration(labelText: context.tr('status')),
                items: [for (final s in ['active', 'on_hold', 'completed', 'cancelled']) DropdownMenuItem(value: s, child: Text(context.tr(s)))],
                onChanged: (v) => setState(() => _status = v ?? _status),
              ),
            ],
            gap,
            TextField(controller: _description, maxLines: 5, minLines: 3, decoration: InputDecoration(labelText: context.tr('description'), alignLabelWithHint: true)),
          ]),
        ),
        SaveButton(busy: _busy, onPressed: _save),
      ]),
    );
  }
}
