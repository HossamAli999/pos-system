import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../l10n/strings.dart';
import '../providers.dart';
import '../theme.dart';
import 'motion.dart';

/// A date picked from the calendar, shown in the business's format.
class DateField extends ConsumerWidget {
  const DateField({super.key, required this.label, required this.value, required this.onChanged, this.clearable = false, this.first, this.last});
  final String label;
  final DateTime? value;
  final ValueChanged<DateTime?> onChanged;
  final bool clearable;
  final DateTime? first;
  final DateTime? last;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final fmt = ref.watch(fmtProvider);
    return InkWell(
      borderRadius: BorderRadius.circular(14),
      onTap: () async {
        final from = first ?? DateTime(2000);
        final to = last ?? DateTime(2100);
        var initial = value ?? DateTime.now();
        if (initial.isBefore(from)) initial = from;
        if (initial.isAfter(to)) initial = to;
        final d = await showDatePicker(context: context, initialDate: initial, firstDate: from, lastDate: to);
        if (d != null) onChanged(d);
      },
      child: InputDecorator(
        isEmpty: value == null,
        decoration: InputDecoration(
          labelText: label,
          suffixIcon: clearable && value != null
              ? IconButton(icon: const Icon(Icons.close, size: 18), tooltip: context.tr('clear'), onPressed: () => onChanged(null))
              : const Icon(Icons.calendar_today_outlined, size: 18),
        ),
        child: value == null ? null : Text(fmt.date(value)),
      ),
    );
  }
}

/// A pick list of {id, name} rows, with an empty choice when [none] is given.
class PickField extends StatelessWidget {
  const PickField({super.key, required this.label, required this.items, required this.value, required this.onChanged, this.none});
  final String label;
  final List<Map<String, dynamic>> items;
  final int? value;
  final ValueChanged<int?> onChanged;
  final String? none;

  @override
  Widget build(BuildContext context) => DropdownButtonFormField<int?>(
        initialValue: items.any((e) => e['id'] == value) ? value : null,
        isExpanded: true,
        decoration: InputDecoration(labelText: label),
        items: [
          if (none != null) DropdownMenuItem(value: null, child: Text(none!)),
          for (final e in items) DropdownMenuItem(value: e['id'] as int, child: Text('${e['name']}', overflow: TextOverflow.ellipsis)),
        ],
        onChanged: onChanged,
      );
}

/// The one button that ends a form.
class SaveButton extends StatelessWidget {
  const SaveButton({super.key, required this.busy, required this.onPressed, this.label});
  final bool busy;
  final VoidCallback onPressed;
  final String? label;

  @override
  Widget build(BuildContext context) => FilledButton(
        style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
        onPressed: busy ? null : onPressed,
        child: busy
            ? const SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 2.5, color: Colors.white))
            : Text(label ?? context.tr('save')),
      );
}

/// A row of filter chips, one chosen at a time. An empty key means all.
class FilterChips extends StatelessWidget {
  const FilterChips({super.key, required this.options, required this.value, required this.onChanged});
  final List<(String, String)> options;
  final String value;
  final ValueChanged<String> onChanged;

  @override
  Widget build(BuildContext context) => SizedBox(
        height: 48,
        child: ListView(
          scrollDirection: Axis.horizontal,
          padding: const EdgeInsets.symmetric(horizontal: 12),
          children: [
            for (final (key, label) in options)
              Padding(
                padding: const EdgeInsetsDirectional.only(end: 8),
                child: ChoiceChip(label: Text(label), selected: value == key, showCheckmark: false, onSelected: (_) => onChanged(key)),
              ),
          ],
        ),
      );
}

/// A bar that fills to its share when it appears or changes.
class ProgressBar extends StatelessWidget {
  const ProgressBar({super.key, required this.value, this.height = 8, this.color});
  final double value;
  final double height;
  final Color? color;

  @override
  Widget build(BuildContext context) {
    final fill = color ?? (value >= 1 ? Brand.success : Brand.brand500);
    return TweenAnimationBuilder<double>(
      tween: Tween(begin: reduceMotion(context) ? value : 0, end: value.clamp(0, 1)),
      duration: reduceMotion(context) ? Duration.zero : const Duration(milliseconds: 700),
      curve: Curves.easeOutCubic,
      builder: (context, v, _) => ClipRRect(
        borderRadius: BorderRadius.circular(height),
        child: LinearProgressIndicator(value: v, minHeight: height, color: fill, backgroundColor: fill.withValues(alpha: 0.15)),
      ),
    );
  }
}

/// Asks before something that cannot be taken back.
Future<bool> confirm(BuildContext context, String question, {required String yes, String? no, bool danger = false}) async =>
    await showDialog<bool>(
      context: context,
      builder: (c) => AlertDialog(
        content: Text(question),
        actions: [
          TextButton(onPressed: () => Navigator.pop(c, false), child: Text(no ?? context.tr('cancel'))),
          FilledButton(
            style: danger ? FilledButton.styleFrom(backgroundColor: Brand.danger) : null,
            onPressed: () => Navigator.pop(c, true),
            child: Text(yes),
          ),
        ],
      ),
    ) ??
    false;

/// A sheet with a title and fields that stays above the keyboard.
Future<T?> formSheet<T>(BuildContext context, {required String title, required List<Widget> Function(BuildContext context, StateSetter setState) children}) =>
    showModalBottomSheet<T>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      builder: (c) => StatefulBuilder(
        builder: (c, setState) => SingleChildScrollView(
          padding: EdgeInsets.fromLTRB(16, 0, 16, 16 + MediaQuery.of(c).viewInsets.bottom),
          child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            Text(title, style: Theme.of(c).textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w800)),
            const SizedBox(height: 14),
            ...children(c, setState),
          ]),
        ),
      ),
    );
