import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/l10n/strings.dart';
import '../../core/theme.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/fields.dart';
import '../../core/widgets/record_list.dart';
import 'record_data.dart';
import 'record_form.dart';

/// Asks, then deletes; true when the record is gone.
Future<bool> deleteRecord(BuildContext context, WidgetRef ref, String module, int id) async {
  if (!await confirm(context, context.tr('delete_confirm'), yes: context.tr('delete'), danger: true) || !context.mounted) return false;
  try {
    final res = await ref.read(apiProvider).delete('/records/$module/$id');
    if (!context.mounted) return false;
    showDone(context, '${res['message']}');
    ref.read(recordsRevisionProvider.notifier).changed();
    return true;
  } catch (e) {
    if (context.mounted) showError(context, e);
    return false;
  }
}

/// Runs a button the server described: opens a screen, a form, or asks and posts.
Future<void> runRecordAction(BuildContext context, WidgetRef ref, String module, int id, Json a) async {
  if (a['route'] != null) {
    await context.push('${a['route']}');
    return;
  }
  if (a['confirm'] != null && (!await confirm(context, '${a['confirm']}', yes: '${a['label']}', danger: a['style'] == 'danger') || !context.mounted)) return;
  final path = '/records/$module/$id/${a['key']}';
  final fields = rowsOf(a['fields']);
  if (fields.isNotEmpty) {
    await openForm(context, FieldsForm(title: '${a['label']}', fields: fields, saveLabel: '${a['label']}', onSave: (v) => ref.read(apiProvider).post(path, v)));
    return;
  }
  try {
    final res = await ref.read(apiProvider).post(path);
    if (!context.mounted) return;
    ref.read(recordsRevisionProvider.notifier).changed();
    showDone(context, '${res['message']}');
  } catch (e) {
    if (context.mounted) showError(context, e);
  }
}

/// The buttons under a record, the main one filled.
class RecordActions extends ConsumerStatefulWidget {
  const RecordActions({super.key, required this.module, required this.id, required this.actions});
  final String module;
  final int id;
  final List<Json> actions;

  @override
  ConsumerState<RecordActions> createState() => _RecordActionsState();
}

class _RecordActionsState extends ConsumerState<RecordActions> {
  bool _busy = false;

  Future<void> _run(Json a) async {
    setState(() => _busy = true);
    await runRecordAction(context, ref, widget.module, widget.id, a);
    if (mounted) setState(() => _busy = false);
  }

  @override
  Widget build(BuildContext context) => Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        for (final a in widget.actions)
          Padding(
            padding: const EdgeInsets.only(bottom: 10),
            child: a['style'] == 'primary'
                ? FilledButton.icon(
                    style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
                    icon: Icon(recordIcon(a['icon'] as String?)),
                    label: Text('${a['label']}'),
                    onPressed: _busy ? null : () => _run(a),
                  )
                : OutlinedButton.icon(
                    style: OutlinedButton.styleFrom(
                      minimumSize: const Size.fromHeight(52),
                      foregroundColor: a['style'] == 'danger' ? Brand.tone(context, Brand.danger) : null,
                    ),
                    icon: Icon(recordIcon(a['icon'] as String?)),
                    label: Text('${a['label']}'),
                    onPressed: _busy ? null : () => _run(a),
                  ),
          ),
      ]);
}
