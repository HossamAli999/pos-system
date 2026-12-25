import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/providers.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/fields.dart';
import '../contacts/contact_picker.dart';
import '../inventory/item_picker.dart';
import '../pos/pos_screen.dart' show plain, parseNumber;
import 'record_data.dart';

/// Whether a field shows, given what the others hold now.
bool fieldShown(Json field, Json values) {
  final when = field['when'] as List?;
  if (when == null) return true;
  final v = values[when[0]];
  final now = v is bool ? (v ? '1' : '0') : '${v ?? ''}';
  return (when[1] as List).map((e) => '$e').contains(now);
}

List<String> _ids(dynamic value) => value is List ? value.map((e) => '$e').toList() : const [];

/// The values a form opens with.
Json fieldValues(List<Json> fields) => {for (final f in fields) f['key'] as String: f['value']};

/// Fields the server described, each drawn for its type. They write into
/// [values]; [onChanged] redraws what depends on them.
class RecordFields extends ConsumerWidget {
  const RecordFields({super.key, required this.fields, required this.values, required this.onChanged, this.errors = const {}});
  final List<Json> fields;
  final Json values;
  final VoidCallback onChanged;
  final Map<String, List<String>> errors;

  void _set(String key, dynamic v) {
    values[key] = v;
    onChanged();
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final shown = fields.where((f) => fieldShown(f, values)).toList();
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      for (final (i, f) in shown.indexed)
        Padding(
          key: ValueKey(f['key']),
          padding: EdgeInsets.only(top: i == 0 ? 0 : 12),
          child: IgnorePointer(
            ignoring: f['readonly'] == true,
            child: Opacity(opacity: f['readonly'] == true ? 0.6 : 1, child: _field(context, ref, f)),
          ),
        ),
    ]);
  }

  InputDecoration _decoration(Json f, {Widget? suffix}) => InputDecoration(
        labelText: '${f['label']}${f['required'] == true && '${f['label']}'.isNotEmpty ? ' *' : ''}',
        helperText: f['help'] as String?,
        helperMaxLines: 4,
        errorText: errors[f['key']]?.firstOrNull,
        errorMaxLines: 3,
        suffixIcon: suffix,
      );

  Widget _field(BuildContext context, WidgetRef ref, Json f) {
    final key = f['key'] as String;
    final value = values[key];
    switch (f['type']) {
      case 'switch':
        return SwitchListTile(
          contentPadding: EdgeInsets.zero,
          title: Text('${f['label']}'),
          subtitle: f['help'] == null ? null : Text('${f['help']}'),
          value: value == true,
          onChanged: (v) => _set(key, v),
        );
      case 'select':
        return _SelectField(field: f, decoration: _decoration(f), value: value, onChanged: (v) => _set(key, v));
      case 'choices':
        return InputDecorator(
          decoration: _decoration(f),
          child: Wrap(spacing: 8, runSpacing: 0, children: [
            for (final o in rowsOf(f['options']))
              FilterChip(
                label: Text('${o['name']}'),
                selected: _ids(value).contains('${o['id']}'),
                onSelected: (on) => _set(key, [
                  for (final x in value is List ? value : const [])
                    if ('$x' != '${o['id']}') x,
                  if (on) o['id'],
                ]),
              ),
          ]),
        );
      case 'date':
      case 'datetime':
        return _DateTimeField(
          decoration: _decoration(f, suffix: const Icon(Icons.calendar_today_outlined, size: 18)),
          value: Fmt.parse(value),
          time: f['type'] == 'datetime',
          clearable: f['required'] != true,
          onChanged: (d) => _set(key, d == null ? null : (f['type'] == 'date' ? Fmt.apiDate(d) : d.toIso8601String().substring(0, 16).replaceFirst('T', ' '))),
        );
      case 'time':
        return InkWell(
          borderRadius: BorderRadius.circular(14),
          onTap: () async {
            final p = '${value ?? '09:00'}'.split(':').map(int.parse).toList();
            final t = await showTimePicker(context: context, initialTime: TimeOfDay(hour: p[0], minute: p[1]));
            if (t != null) _set(key, '${t.hour.toString().padLeft(2, '0')}:${t.minute.toString().padLeft(2, '0')}');
          },
          child: InputDecorator(
            isEmpty: value == null,
            decoration: _decoration(f, suffix: const Icon(Icons.schedule, size: 18)),
            child: value == null ? null : Text(ltr('$value')),
          ),
        );
      case 'contact':
        return InkWell(
          borderRadius: BorderRadius.circular(14),
          onTap: () async {
            final c = await pickContact(context, type: '${f['contact_type'] ?? ''}');
            if (c == null) return;
            final business = '${c['supplier_business_name'] ?? ''}';
            f['name'] = business.isNotEmpty ? business : c['name'];
            _set(key, c['id']);
          },
          child: InputDecorator(
            isEmpty: value == null,
            decoration: _decoration(f,
                suffix: value != null && f['required'] != true
                    ? IconButton(icon: const Icon(Icons.close, size: 18), tooltip: context.tr('clear'), onPressed: () => _set(key, null))
                    : const Icon(Icons.search, size: 18)),
            child: value == null ? null : Text('${f['name'] ?? value}'),
          ),
        );
      case 'texts':
        return _TextsField(field: f, decoration: _decoration(f), rows: rowsOf(value), onChanged: (v) => _set(key, v));
      case 'lines':
        return _LinesField(field: f, error: errors[key]?.firstOrNull, rows: rowsOf(value), values: values, onChanged: (v) => _set(key, v));
      default:
        final number = f['type'] == 'number';
        final note = f['type'] == 'note';
        return _TextValue(
          // starts again when the value was changed by something else (another line opened)
          value: number ? (value == null ? '' : plain(toDouble(value))) : '${value ?? ''}',
          decoration: _decoration(f),
          number: number,
          maxLines: note ? 3 : 1,
          minLines: note ? 2 : 1,
          big: f['big'] == true,
          obscure: f['secret'] == true,
          keyboard: switch (f['keyboard']) {
            'email' => TextInputType.emailAddress,
            'phone' => TextInputType.phone,
            _ => number ? const TextInputType.numberWithOptions(decimal: true, signed: true) : (note ? TextInputType.multiline : TextInputType.text),
          },
          onChanged: (t) => values[key] = number ? (t.trim().isEmpty ? null : (parseNumber(t) ?? t)) : t,
          onDone: onChanged,
        );
    }
  }
}

class _TextValue extends StatefulWidget {
  const _TextValue({
    required this.value,
    required this.decoration,
    required this.keyboard,
    required this.onChanged,
    required this.onDone,
    this.number = false,
    this.big = false,
    this.obscure = false,
    this.maxLines = 1,
    this.minLines = 1,
  });
  final String value;
  final InputDecoration decoration;
  final TextInputType keyboard;
  final ValueChanged<String> onChanged;
  final VoidCallback onDone;
  final bool number;
  final bool big;
  final bool obscure;
  final int maxLines;
  final int minLines;

  @override
  State<_TextValue> createState() => _TextValueState();
}

class _TextValueState extends State<_TextValue> {
  late final _text = TextEditingController(text: widget.value);

  @override
  void dispose() {
    _text.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => TextField(
        controller: _text,
        decoration: widget.decoration,
        keyboardType: widget.keyboard,
        obscureText: widget.obscure,
        minLines: widget.minLines,
        maxLines: widget.maxLines,
        style: widget.big ? const TextStyle(fontSize: 22, fontWeight: FontWeight.w700) : null,
        onChanged: widget.onChanged,
        onEditingComplete: () {
          FocusScope.of(context).nextFocus();
          widget.onDone();
        },
      );
}

/// Two or three short choices as buttons, more of them from a list.
class _SelectField extends StatelessWidget {
  const _SelectField({required this.field, required this.decoration, required this.value, required this.onChanged});
  final Json field;
  final InputDecoration decoration;
  final dynamic value;
  final ValueChanged<dynamic> onChanged;

  @override
  Widget build(BuildContext context) {
    final options = rowsOf(field['options']);
    final chosen = options.where((o) => value != null && '${o['id']}' == '$value').firstOrNull;
    final short = options.fold<int>(0, (n, o) => n + '${o['name']}'.length) <= 30;
    if (field['required'] == true && options.length > 1 && options.length <= 3 && short) {
      return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        if ('${field['label']}'.isNotEmpty)
          Padding(padding: const EdgeInsets.only(bottom: 6), child: Text('${field['label']}', style: Theme.of(context).textTheme.bodySmall)),
        SegmentedButton<String>(
          showSelectedIcon: false,
          emptySelectionAllowed: true,
          segments: [for (final o in options) ButtonSegment(value: '${o['id']}', label: Text('${o['name']}', maxLines: 1, overflow: TextOverflow.ellipsis))],
          selected: {if (chosen != null) '${chosen['id']}'},
          onSelectionChanged: (v) {
            if (v.isNotEmpty) onChanged(options.firstWhere((o) => '${o['id']}' == v.first)['id']);
          },
        ),
        if (decoration.helperText != null || decoration.errorText != null)
          Padding(
            padding: const EdgeInsets.only(top: 6),
            child: Text(decoration.errorText ?? decoration.helperText!,
                style: Theme.of(context).textTheme.bodySmall?.copyWith(color: decoration.errorText != null ? Theme.of(context).colorScheme.error : null)),
          ),
      ]);
    }
    return InkWell(
      borderRadius: BorderRadius.circular(14),
      onTap: () async {
        final o = await _pickOption(context, '${field['label']}', options, chosen, allowNone: field['required'] != true);
        if (o != null) onChanged(o['id']);
      },
      child: InputDecorator(
        isEmpty: chosen == null,
        decoration: decoration.copyWith(suffixIcon: const Icon(Icons.expand_more)),
        child: chosen == null ? null : Text('${chosen['name']}'),
      ),
    );
  }
}

/// A sheet of choices, with a search when there are many. {'id': null} means none.
Future<Json?> _pickOption(BuildContext context, String title, List<Json> options, Json? chosen, {required bool allowNone}) {
  var q = '';
  return showModalBottomSheet<Json>(
    context: context,
    isScrollControlled: true,
    useSafeArea: true,
    builder: (c) => StatefulBuilder(builder: (c, setState) {
      final found = q.isEmpty ? options : options.where((o) => '${o['name']}'.toLowerCase().contains(q)).toList();
      return ConstrainedBox(
        constraints: BoxConstraints(maxHeight: MediaQuery.of(c).size.height * 0.8),
        child: Padding(
          padding: EdgeInsets.only(bottom: MediaQuery.of(c).viewInsets.bottom),
          child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            if (title.isNotEmpty)
              Padding(
                padding: const EdgeInsets.fromLTRB(16, 0, 16, 8),
                child: Text(title, style: Theme.of(c).textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w800)),
              ),
            if (options.length > 8)
              Padding(
                padding: const EdgeInsets.fromLTRB(16, 0, 16, 8),
                child: TextField(
                  decoration: InputDecoration(prefixIcon: const Icon(Icons.search), hintText: context.tr('search')),
                  onChanged: (v) => setState(() => q = v.trim().toLowerCase()),
                ),
              ),
            Flexible(
              child: options.isEmpty
                  ? Padding(padding: const EdgeInsets.all(24), child: Text(context.tr('nothing_here'), textAlign: TextAlign.center))
                  : ListView(shrinkWrap: true, children: [
                      if (allowNone && q.isEmpty) ListTile(title: Text(context.tr('none')), onTap: () => Navigator.pop(c, <String, dynamic>{'id': null})),
                      for (final o in found)
                        ListTile(
                          title: Text('${o['name']}'),
                          trailing: chosen?['id'] == o['id'] ? Icon(Icons.check, color: Theme.of(c).colorScheme.primary) : null,
                          onTap: () => Navigator.pop(c, o),
                        ),
                    ]),
            ),
          ]),
        ),
      );
    }),
  );
}

class _DateTimeField extends ConsumerWidget {
  const _DateTimeField({required this.decoration, required this.value, required this.time, required this.clearable, required this.onChanged});
  final InputDecoration decoration;
  final DateTime? value;
  final bool time;
  final bool clearable;
  final ValueChanged<DateTime?> onChanged;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    return InkWell(
      borderRadius: BorderRadius.circular(14),
      onTap: () async {
        final start = value ?? DateTime.now();
        final d = await showDatePicker(context: context, initialDate: start, firstDate: DateTime(1940), lastDate: DateTime(2100));
        if (d == null) return;
        if (!time) return onChanged(d);
        if (!context.mounted) return;
        final t = await showTimePicker(context: context, initialTime: TimeOfDay.fromDateTime(start));
        onChanged(DateTime(d.year, d.month, d.day, t?.hour ?? start.hour, t?.minute ?? start.minute));
      },
      child: InputDecorator(
        isEmpty: value == null,
        decoration: clearable && value != null
            ? decoration.copyWith(suffixIcon: IconButton(icon: const Icon(Icons.close, size: 18), tooltip: context.tr('clear'), onPressed: () => onChanged(null)))
            : decoration,
        child: value == null ? null : Text(ltr(time ? fmt.dateTime(value) : fmt.date(value))),
      ),
    );
  }
}

/// A list of short texts, like the values of a product variation.
class _TextsField extends StatefulWidget {
  const _TextsField({required this.field, required this.decoration, required this.rows, required this.onChanged});
  final Json field;
  final InputDecoration decoration;
  final List<Json> rows;
  final ValueChanged<List<Json>> onChanged;

  @override
  State<_TextsField> createState() => _TextsFieldState();
}

class _TextsFieldState extends State<_TextsField> {
  final _new = TextEditingController();

  @override
  void dispose() {
    _new.dispose();
    super.dispose();
  }

  void _add() {
    if (_new.text.trim().isEmpty) return;
    widget.onChanged([...widget.rows, {'id': null, 'text': _new.text.trim()}]);
    _new.clear();
  }

  Future<void> _edit(int i) async {
    final row = {'text': widget.rows[i]['text']};
    final ok = await formSheet<bool>(context, title: '${widget.field['label']}', children: (c, setState) => [
          _TextValue(value: '${row['text']}', decoration: const InputDecoration(), keyboard: TextInputType.text, onChanged: (v) => row['text'] = v, onDone: () {}),
          const SizedBox(height: 12),
          SaveButton(busy: false, label: context.tr('apply'), onPressed: () => Navigator.pop(c, true)),
        ]);
    if (ok == true && '${row['text']}'.trim().isNotEmpty) {
      widget.onChanged([for (final (j, r) in widget.rows.indexed) j == i ? {...r, ...row} : r]);
    }
  }

  @override
  Widget build(BuildContext context) => Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        TextField(
          controller: _new,
          decoration: widget.decoration.copyWith(suffixIcon: IconButton(icon: const Icon(Icons.add), tooltip: context.tr('add'), onPressed: _add)),
          onSubmitted: (_) => _add(),
        ),
        Wrap(spacing: 8, children: [
          for (final (i, r) in widget.rows.indexed)
            InputChip(
              label: Text('${r['text']}'),
              onPressed: () => _edit(i),
              // the server cannot take away one that is already in use
              onDeleted: r['id'] != null && widget.field['keep'] == true ? null : () => widget.onChanged([...widget.rows]..removeAt(i)),
            ),
        ]),
      ]);
}

/// The items of a document, or any table the form carries: each row a tile
/// that opens its columns.
class _LinesField extends ConsumerWidget {
  const _LinesField({required this.field, required this.rows, required this.values, required this.onChanged, this.error});
  final Json field;
  final List<Json> rows;
  final Json values;
  final ValueChanged<List<Json>> onChanged;
  final String? error;

  List<Json> get _columns => rowsOf(field['columns']);
  bool get _products => field['products'] == true;

  /// A single product (what a recipe makes), chosen again to change it.
  bool get _one => field['one'] == true;

  Future<Json?> _open(BuildContext context, String title, Json row) async {
    final draft = {...row};
    final columns = _columns;
    final ok = await formSheet<bool>(context, title: title, children: (c, setState) => [
          RecordFields(fields: columns, values: draft, onChanged: () => setState(() {})),
          const SizedBox(height: 16),
          SaveButton(
            busy: false,
            label: context.tr('apply'),
            onPressed: () {
              final missing = columns.any((f) => f['required'] == true && fieldShown(f, draft) && (draft[f['key']] == null || '${draft[f['key']]}'.isEmpty));
              if (!missing) Navigator.pop(c, true);
            },
          ),
        ]);
    return ok == true ? draft : null;
  }

  Future<void> _add(BuildContext context, WidgetRef ref) async {
    final empty = fieldValues(_columns);
    if (!_products) {
      final row = await _open(context, '${field['label']}', {'line_id': null, ...empty});
      if (row != null) onChanged([...rows, row]);
      return;
    }
    final location = int.tryParse('${values[field['location_field']] ?? ''}') ?? (field['location_field'] == null ? ref.read(currentLocationProvider) : null);
    if (location == null) {
      showError(context, context.tr('choose_location_first'));
      return;
    }
    final item = await pickItem(context, locationId: location, stockOnly: field['stock_only'] == true);
    if (item == null) return;
    final i = rows.indexWhere((r) => r['variation_id'] == item.variationId);
    if (i >= 0) {
      if (_columns.isEmpty) return;
      onChanged([for (final (j, r) in rows.indexed) j == i ? {...r, 'quantity': toDouble(r['quantity']) + 1} : r]);
      return;
    }
    onChanged([
      if (!_one) ...rows,
      {
        'line_id': null,
        ...empty,
        'variation_id': item.variationId,
        'name': item.name,
        'unit': item.unit,
        'price': item.purchasePrice,
        'stock': item.qtyAvailable,
        // columns that start from the product's own price
        for (final c in _columns)
          if (c['from'] != null) c['key'] as String: c['from'] == 'sell_price' ? item.sellPrice : item.purchasePrice,
      },
    ]);
  }

  String _describe(BuildContext context, Fmt fmt, Json r) {
    final parts = <String>[];
    for (final c in _columns) {
      final v = r[c['key']];
      if (v == null || '$v'.isEmpty || c['key'] == 'line_discount_type' || (c['type'] == 'number' && c['key'] != 'quantity' && toDouble(v) == 0) || !fieldShown(c, r) || (!_products && c == _columns.first)) continue;
      if (c['key'] == 'quantity') {
        parts.add('${fmt.qty(toDouble(v))} ${r['unit'] ?? ''}'.trim());
      } else if (c['type'] == 'select') {
        parts.add('${rowsOf(c['options']).where((o) => '${o['id']}' == '$v').firstOrNull?['name'] ?? ''}');
      } else if (c['type'] == 'switch') {
        if (v == true) parts.add('${c['label']}');
      } else {
        final shown = c['type'] == 'number' ? (c['as'] == 'money' ? fmt.money(toDouble(v)) : fmt.qty(toDouble(v))) : showValue(fmt, v, c['type'] as String?);
        parts.add(_products && c['key'] == 'unit_price' ? '× $shown' : '${c['label']}: $shown');
      }
    }
    if (r['most'] != null) parts.add('${context.tr('of')} ${fmt.qty(toDouble(r['most']))}');
    if (r['stock'] != null) parts.add('${context.tr('stock')}: ${fmt.qty(toDouble(r['stock']))}');
    return parts.join('  ·  ');
  }

  String _title(Json r) {
    if (_products) return '${r['name']}';
    final c = _columns.first;
    final v = r[c['key']];
    return c['type'] == 'select' ? '${rowsOf(c['options']).where((o) => '${o['id']}' == '$v').firstOrNull?['name'] ?? ''}' : '$v';
  }

  /// One unit after the line's own discount.
  double _price(Json r) {
    final price = toDouble(r['unit_price'] ?? r['price']);
    final off = toDouble(r['line_discount_amount'] ?? r['discount_percent']);
    return r['discount_percent'] != null || r['line_discount_type'] == 'percentage' ? price * (1 - off / 100) : price - off;
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    final priced = _products && field['price_as'] != null;
    final total = priced ? rows.fold<double>(0, (s, r) => s + toDouble(r['quantity']) * _price(r)) : 0.0;
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      Row(children: [
        Expanded(child: Text('${field['label']}${field['required'] == true ? ' *' : ''}', style: Theme.of(context).textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w700))),
        if (field['fixed'] != true)
          TextButton.icon(icon: Icon(_one ? Icons.search : Icons.add, size: 18), label: Text(context.tr(_one ? 'choose' : (_products ? 'add_item' : 'add'))), onPressed: () => _add(context, ref)),
      ]),
      if (field['help'] != null) Text('${field['help']}', style: Theme.of(context).textTheme.bodySmall),
      if (error != null) Text(error!, style: TextStyle(color: Theme.of(context).colorScheme.error, fontSize: 12)),
      if (rows.isEmpty && field['help'] == null)
        Padding(padding: const EdgeInsets.symmetric(vertical: 8), child: Text(context.tr(_products ? 'no_items_yet' : 'no_lines_yet'), style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant))),
      for (final (i, r) in rows.indexed)
        ListTile(
          contentPadding: EdgeInsets.zero,
          title: Text(_title(r)),
          subtitle: switch (_describe(context, fmt, r)) { '' => null, final s => Text(s) },
          trailing: Row(mainAxisSize: MainAxisSize.min, children: [
            if (priced) Text(fmt.money(toDouble(r['quantity']) * _price(r))),
            if (field['fixed'] != true && !(field['keep'] == true && r['line_id'] != null))
              IconButton(icon: const Icon(Icons.close), tooltip: context.tr('delete'), onPressed: () => onChanged([...rows]..removeAt(i))),
          ]),
          onTap: _columns.isEmpty
              ? null
              : () async {
                  final row = await _open(context, _title(r), r);
                  if (row != null) onChanged([for (final (j, x) in rows.indexed) j == i ? row : x]);
                },
        ),
      if (priced && rows.length > 1) InfoRow(context.tr('total'), fmt.money(total), bold: true),
    ]);
  }
}
