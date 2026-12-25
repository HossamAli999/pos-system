import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart' show DateFormat;
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/l10n/strings.dart';
import '../../core/widgets/common.dart';
import '../../core/widgets/fields.dart';
import 'crm_data.dart';

/// The next step with a lead: what, when and who. True when saved.
Future<bool> addActivity(BuildContext context, WidgetRef ref, {required int leadId, List<Map<String, dynamic>> users = const []}) async {
  final subject = TextEditingController();
  final description = TextEditingController();
  var type = 'call';
  int? user;
  DateTime? day;
  var time = const TimeOfDay(hour: 10, minute: 0);
  final ok = await formSheet<bool>(
    context,
    title: context.tr('add_activity'),
    children: (c, setState) => [
      Wrap(spacing: 8, runSpacing: 4, children: [
        for (final t in ['call', 'meeting', 'email', 'task', 'note'])
          ChoiceChip(
            avatar: Icon(activityIcon(t), size: 18),
            label: Text(context.tr('type_$t')),
            selected: type == t,
            showCheckmark: false,
            onSelected: (_) => setState(() => type = t),
          ),
      ]),
      const SizedBox(height: 12),
      TextField(controller: subject, decoration: InputDecoration(labelText: context.tr('subject'))),
      const SizedBox(height: 12),
      Row(children: [
        Expanded(flex: 3, child: DateField(label: context.tr('due_date'), value: day, clearable: true, onChanged: (v) => setState(() => day = v))),
        const SizedBox(width: 10),
        Expanded(
          flex: 2,
          child: OutlinedButton.icon(
            style: OutlinedButton.styleFrom(minimumSize: const Size(0, 52)),
            icon: const Icon(Icons.schedule, size: 18),
            label: Text(time.format(c)),
            onPressed: day == null
                ? null
                : () async {
                    final t = await showTimePicker(context: c, initialTime: time);
                    if (t != null) setState(() => time = t);
                  },
          ),
        ),
      ]),
      if (users.isNotEmpty) ...[
        const SizedBox(height: 12),
        PickField(label: context.tr('assigned_to'), items: users, value: user, none: context.tr('myself'), onChanged: (v) => setState(() => user = v)),
      ],
      const SizedBox(height: 12),
      TextField(controller: description, maxLines: 3, minLines: 1, decoration: InputDecoration(labelText: context.tr('note'))),
      const SizedBox(height: 16),
      FilledButton(
        onPressed: () => subject.text.trim().isEmpty ? showError(context, context.tr('subject_required')) : Navigator.pop(c, true),
        child: Text(context.tr('save')),
      ),
    ],
  );
  if (ok != true || !context.mounted) return false;
  try {
    await ref.read(apiProvider).post('/crm/activities', {
      'crm_lead_id': leadId,
      'type': type,
      'subject': subject.text.trim(),
      'description': description.text.trim(),
      'due_date': day == null ? null : DateFormat('yyyy-MM-dd HH:mm', 'en').format(DateTime(day!.year, day!.month, day!.day, time.hour, time.minute)),
      'assigned_to': user,
    });
    return true;
  } catch (e) {
    if (context.mounted) showError(context, e);
    return false;
  }
}
