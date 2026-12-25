import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/api/api_client.dart';
import '../../core/auth/session.dart';
import '../../core/l10n/strings.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/fields.dart';
import '../../core/widgets/record_list.dart';
import 'record_data.dart';
import 'record_fields.dart';

/// Adds a record of [module], or changes the one with [id].
class RecordForm extends ConsumerStatefulWidget {
  const RecordForm({super.key, required this.module, this.id, this.query = const {}});
  final String module;
  final int? id;
  final Map<String, String> query;

  @override
  ConsumerState<RecordForm> createState() => _RecordFormState();
}

class _RecordFormState extends ConsumerState<RecordForm> {
  late Future<Json> _form = _load();

  Future<Json> _load() async {
    final path = widget.id == null ? '/records/${widget.module}/new' : '/records/${widget.module}/${widget.id}/edit';
    return (await ref.read(apiProvider).get(path, query: widget.query))['data'] as Json;
  }

  @override
  Widget build(BuildContext context) => FutureBuilder<Json>(
        future: _form,
        builder: (context, s) {
          if (s.connectionState != ConnectionState.done || s.hasError) {
            return Scaffold(
              appBar: AppBar(),
              body: s.hasError ? ErrorView(error: s.error!, onRetry: () => setState(() => _form = _load())) : const Center(child: CircularProgressIndicator()),
            );
          }
          return FieldsForm(
            title: '${s.data!['title']}',
            fields: rowsOf(s.data!['fields']),
            onSave: (values) => widget.id == null
                ? ref.read(apiProvider).post('/records/${widget.module}', values)
                : ref.read(apiProvider).put('/records/${widget.module}/${widget.id}', values),
          );
        },
      );
}

/// A full screen form of server-described fields; pops true once saved.
class FieldsForm extends ConsumerStatefulWidget {
  const FieldsForm({super.key, required this.title, required this.fields, required this.onSave, this.saveLabel});
  final String title;
  final List<Json> fields;
  final Future<Map<String, dynamic>> Function(Json values) onSave;
  final String? saveLabel;

  @override
  ConsumerState<FieldsForm> createState() => _FieldsFormState();
}

class _FieldsFormState extends ConsumerState<FieldsForm> {
  late final Json _values = fieldValues(widget.fields);
  late final String _start = '$_values';
  Map<String, List<String>> _errors = const {};
  bool _busy = false;
  bool _saved = false;

  Future<void> _save() async {
    FocusScope.of(context).unfocus();
    setState(() {
      _busy = true;
      _errors = const {};
    });
    try {
      final res = await widget.onSave(_values);
      if (!mounted) return;
      ref.read(recordsRevisionProvider.notifier).changed();
      setState(() => _saved = true);
      if ('${res['message'] ?? ''}'.isNotEmpty) showDone(context, '${res['message']}');
      Navigator.pop(context, true);
    } catch (e) {
      if (!mounted) return;
      setState(() => _errors = e is ApiException ? e.errors : const {});
      showError(context, e);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => PopScope(
        canPop: _saved,
        onPopInvokedWithResult: (popped, _) async {
          if (popped) return;
          final leave = '$_values' == _start || await confirm(context, context.tr('discard_changes'), yes: context.tr('discard'), danger: true);
          if (!leave || !context.mounted) return;
          setState(() => _saved = true);
          WidgetsBinding.instance.addPostFrameCallback((_) {
            if (context.mounted) Navigator.pop(context, false);
          });
        },
        child: Scaffold(
          appBar: AppBar(title: Text(widget.title)),
          body: ListView(padding: const EdgeInsets.fromLTRB(12, 12, 12, 24), keyboardDismissBehavior: ScrollViewKeyboardDismissBehavior.onDrag, children: [
            Section(child: RecordFields(fields: widget.fields, values: _values, errors: _errors, onChanged: () => setState(() {}))),
          ]),
          bottomNavigationBar: SafeArea(
            minimum: const EdgeInsets.fromLTRB(12, 4, 12, 12),
            child: Padding(
              padding: EdgeInsets.only(bottom: MediaQuery.viewInsetsOf(context).bottom),
              child: SaveButton(busy: _busy, onPressed: _save, label: widget.saveLabel),
            ),
          ),
        ),
      );
}

Future<bool?> openRecordForm(BuildContext context, String module, {int? id, Map<String, String> query = const {}}) =>
    openForm(context, RecordForm(module: module, id: id, query: query));
