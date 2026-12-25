import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/widgets/common.dart';
import 'crm_data.dart';
import 'lead_screen.dart';

/// Who to call today: the user's open follow-ups, late ones first.
class FollowUpsScreen extends ConsumerWidget {
  const FollowUpsScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final value = ref.watch(followUpsProvider);
    return Scaffold(
      appBar: AppBar(title: Text(context.tr('follow_ups'))),
      body: AsyncBody(
        value: value,
        onRetry: () => ref.invalidate(followUpsProvider),
        data: (rows) {
          final now = DateTime.now();
          bool today(Map<String, dynamic> a) => DateUtils.isSameDay(Fmt.parse(a['due_date']), now);
          final late = rows.where((a) => a['overdue'] == true && !today(a)).toList();
          final due = rows.where(today).toList();
          final later = rows.where((a) => a['overdue'] != true && !today(a)).toList();
          return RefreshIndicator(
            onRefresh: () async => ref.invalidate(followUpsProvider),
            child: rows.isEmpty
                ? ListView(children: [const SizedBox(height: 80), EmptyState(icon: Icons.event_available_outlined, message: context.tr('no_follow_ups'))])
                : ListView(padding: const EdgeInsets.fromLTRB(12, 4, 12, 24), children: [
                    for (final (title, group) in [('late_group', late), ('today_group', due), ('later_group', later)])
                      if (group.isNotEmpty)
                        Section(
                          title: '${context.tr(title)} (${group.length})',
                          padding: const EdgeInsets.fromLTRB(16, 16, 16, 8),
                          child: Column(children: [
                            for (final a in group)
                              ActivityRow(
                                activity: a,
                                title: a['lead'] as String?,
                                onTap: a['lead_id'] == null ? null : () => context.push('/lead/${a['lead_id']}'),
                                onDone: () async {
                                  try {
                                    await ref.read(apiProvider).post('/crm/activities/${a['id']}/complete');
                                    ref.invalidate(followUpsProvider);
                                  } catch (e) {
                                    if (context.mounted) showError(context, e);
                                  }
                                },
                              ),
                          ]),
                        ),
                  ]),
          );
        },
      ),
    );
  }
}
