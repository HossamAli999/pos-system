import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/widgets/paged_list.dart';
import '../../core/l10n/strings.dart';
import '../prayer/adhan_alerts.dart';
import '../prayer/prayer_times.dart';

class SettingsScreen extends ConsumerWidget {
  const SettingsScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final settings = ref.watch(settingsProvider);
    final me = ref.watch(meProvider);
    final session = ref.watch(sessionProvider).value;

    return Scaffold(
      appBar: AppBar(title: Text(context.tr('settings'))),
      body: ListView(padding: const EdgeInsets.all(12), children: [
        RowCard(child: ListTile(
          leading: const Icon(Icons.account_circle_outlined),
          title: Text(me.user.name),
          subtitle: Text('${me.user.username} · ${session?.baseUrl ?? ''}'),
        )),
        const SizedBox(height: 12),
        RowCard(child: Column(children: [ListTile(
          leading: const Icon(Icons.translate),
          title: Text(context.tr('language')),
          trailing: SegmentedButton<String>(
            showSelectedIcon: false,
            segments: [
              ButtonSegment(value: 'ar', label: Text(context.tr('arabic'))),
              ButtonSegment(value: 'en', label: Text(context.tr('english'))),
            ],
            selected: {settings.locale.languageCode},
            onSelectionChanged: (v) {
              ref.read(settingsProvider.notifier).setLocale(Locale(v.first));
              // menu titles and messages come from the server in the user's language
              ref.read(sessionProvider.notifier).refreshMe();
            },
          ),
        ),
        ListTile(
          leading: const Icon(Icons.dark_mode_outlined),
          title: Text(context.tr('theme')),
          subtitle: Padding(padding: const EdgeInsets.only(top: 8), child: SegmentedButton<ThemeMode>(
            showSelectedIcon: false,
            segments: [
              ButtonSegment(value: ThemeMode.system, label: Text(context.tr('theme_system'))),
              ButtonSegment(value: ThemeMode.light, label: Text(context.tr('theme_light'))),
              ButtonSegment(value: ThemeMode.dark, label: Text(context.tr('theme_dark'))),
            ],
            selected: {settings.themeMode},
            onSelectionChanged: (v) => ref.read(settingsProvider.notifier).setThemeMode(v.first),
          )),
        )])),
        if (adhanAlertsSupported && (ref.watch(prayerTimesProvider).value?.enabled ?? false)) const _AdhanSwitch(),
        const SizedBox(height: 12),
        RowCard(child: ListTile(
          leading: Icon(Icons.logout, color: Theme.of(context).colorScheme.error),
          title: Text(context.tr('sign_out'), style: TextStyle(color: Theme.of(context).colorScheme.error)),
          onTap: () async {
            final ok = await showDialog<bool>(
              context: context,
              builder: (c) => AlertDialog(
                content: Text(context.tr('sign_out_confirm')),
                actions: [
                  TextButton(onPressed: () => Navigator.pop(c, false), child: Text(context.tr('cancel'))),
                  FilledButton(onPressed: () => Navigator.pop(c, true), child: Text(context.tr('sign_out'))),
                ],
              ),
            );
            if (ok == true) await ref.read(sessionProvider.notifier).signOut();
          },
        )),
      ]),
    );
  }
}

class _AdhanSwitch extends ConsumerWidget {
  const _AdhanSwitch();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final state = ref.watch(adhanScheduleProvider).value;
    return Padding(
      padding: const EdgeInsets.only(top: 12),
      child: RowCard(child: Column(children: [
        SwitchListTile(
          secondary: const Icon(Icons.mosque_outlined),
          title: Text(context.tr('adhan_alerts')),
          subtitle: Text(context.tr(switch (state) {
            AdhanState.blocked => 'adhan_blocked',
            AdhanState.late => 'adhan_late',
            _ => 'adhan_alerts_hint',
          })),
          value: ref.watch(adhanAlertsProvider),
          onChanged: ref.read(adhanAlertsProvider.notifier).set,
        ),
        if (state == AdhanState.late)
          ListTile(
            leading: const Icon(Icons.alarm_on_outlined),
            title: Text(context.tr('adhan_allow_exact')),
            onTap: () async {
              await allowExactAdhan();
              ref.invalidate(adhanScheduleProvider);
            },
          ),
      ])),
    );
  }
}
