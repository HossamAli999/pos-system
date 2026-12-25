import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/providers.dart';
import '../../core/theme.dart';
import '../../core/widgets/common.dart';
import 'record_actions.dart';
import 'record_data.dart';
import 'record_form.dart';

/// One record: what it holds and what the user may do with it.
class RecordScreen extends ConsumerStatefulWidget {
  const RecordScreen({super.key, required this.module, required this.id});
  final String module;
  final int id;

  @override
  ConsumerState<RecordScreen> createState() => _RecordScreenState();
}

class _RecordScreenState extends ConsumerState<RecordScreen> {
  bool _busy = false;

  Future<void> _delete() async {
    setState(() => _busy = true);
    final gone = await deleteRecord(context, ref, widget.module, widget.id);
    if (!mounted) return;
    setState(() => _busy = false);
    if (gone) context.pop();
  }

  @override
  Widget build(BuildContext context) {
    final key = (widget.module, widget.id);
    final value = ref.watch(recordProvider(key));
    final r = value.value;
    return Scaffold(
      appBar: AppBar(
        title: Text('${r?['module'] ?? ''}'),
        actions: [
          if (r?['can_edit'] == true)
            IconButton(icon: const Icon(Icons.edit_outlined), tooltip: context.tr('edit'), onPressed: () => openRecordForm(context, widget.module, id: widget.id)),
          if (r?['can_delete'] == true) IconButton(icon: const Icon(Icons.delete_outline), tooltip: context.tr('delete'), onPressed: _busy ? null : _delete),
        ],
      ),
      body: AsyncBody(value: value, onRetry: () => ref.invalidate(recordProvider(key)), data: (r) => RecordBody(module: widget.module, record: r)),
    );
  }
}

class RecordBody extends ConsumerWidget {
  const RecordBody({super.key, required this.module, required this.record});
  final String module;
  final Json record;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final theme = Theme.of(context);
    return ListView(padding: const EdgeInsets.fromLTRB(12, 12, 12, 32), children: [
      Section(
        child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          CircleAvatar(radius: 24, backgroundColor: Brand.tint(context), child: Icon(recordIcon(record['icon'] as String?), color: theme.colorScheme.primary)),
          const SizedBox(width: 12),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(bidi('${record['title'] ?? ''}'), style: theme.textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w800)),
              if ('${record['subtitle'] ?? ''}'.isNotEmpty)
                Padding(padding: const EdgeInsets.only(top: 2), child: Text(bidi('${record['subtitle']}'), style: TextStyle(color: theme.colorScheme.onSurfaceVariant))),
              if (record['amount'] != null || record['tag'] != null || record['status'] != null)
                Padding(
                  padding: const EdgeInsets.only(top: 8),
                  child: Wrap(spacing: 10, runSpacing: 6, crossAxisAlignment: WrapCrossAlignment.center, children: [
                    if (record['amount'] != null)
                      Text(fmt.money(toDouble(record['amount'])), style: theme.textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w800, color: theme.colorScheme.primary)),
                    if (record['tag'] != null) Text(ltr('${record['tag']}'), style: theme.textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w800, color: theme.colorScheme.primary)),
                    if (record['status'] != null) ToneChip(record['status'] as Map),
                  ]),
                ),
            ]),
          ),
        ]),
      ),
      for (final s in rowsOf(record['sections'])) RecordSection(section: s),
      RecordActions(module: module, id: record['id'] as int, actions: rowsOf(record['actions'])),
    ]);
  }
}

/// Facts (label and value) or lines (what a document lists).
class RecordSection extends ConsumerWidget {
  const RecordSection({super.key, required this.section});
  final Json section;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final muted = TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant, fontSize: 13);
    final title = '${section['title'] ?? ''}';
    if (section['type'] == 'facts') {
      return Section(
        title: title.isEmpty ? null : title,
        child: Column(children: [
          for (final r in rowsOf(section['rows'])) InfoRow(bidi('${r['label']}'), showValue(fmt, r['value'], r['type'] as String?), bold: r['type'] == 'money'),
        ]),
      );
    }
    return Section(
      title: title.isEmpty ? null : title,
      child: Column(children: [
        for (final l in rowsOf(section['lines']))
          InkWell(
            onTap: l['route'] == null ? null : () => context.push('${l['route']}'),
            child: Padding(
              padding: const EdgeInsets.symmetric(vertical: 8),
              child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Expanded(
                  child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    Text(bidi('${l['title']}'), style: const TextStyle(fontWeight: FontWeight.w600)),
                    if (l['qty'] != null)
                      Text(ltr('${fmt.qty(toDouble(l['qty']))} ${l['unit'] ?? ''}${l['price'] == null ? '' : ' × ${fmt.money(toDouble(l['price']))}'}'), style: muted),
                    if ('${l['subtitle'] ?? ''}'.isNotEmpty) Text(bidi('${l['subtitle']}'), style: muted),
                  ]),
                ),
                const SizedBox(width: 12),
                Column(crossAxisAlignment: CrossAxisAlignment.end, children: [
                  if (l['value'] != null) Text(showValue(fmt, l['value'], l['type'] as String?), style: const TextStyle(fontWeight: FontWeight.w700)),
                  if (l['status'] != null) ToneChip(l['status'] as Map),
                ]),
              ]),
            ),
          ),
      ]),
    );
  }
}
