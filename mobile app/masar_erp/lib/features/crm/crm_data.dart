import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../core/auth/session.dart';
import '../../core/lookups.dart';

/// Pipelines with their stages counted, lead sources and users.
final crmBoardProvider = FutureProvider.autoDispose<Map<String, dynamic>>((ref) async {
  final res = await ref.watch(apiProvider).get('/crm/board');
  return (res['data'] as Map).cast<String, dynamic>();
});

final leadProvider = FutureProvider.autoDispose.family<Map<String, dynamic>, int>((ref, id) async {
  final res = await ref.watch(apiProvider).get('/crm/leads/$id');
  return (res['data'] as Map).cast<String, dynamic>();
});

final followUpsProvider = FutureProvider.autoDispose<List<Map<String, dynamic>>>((ref) async => listOf(await ref.watch(apiProvider).get('/crm/my-tasks'), 'data'));

IconData activityIcon(String type) => switch (type) {
      'call' => Icons.call_outlined,
      'email' => Icons.mail_outline,
      'meeting' => Icons.groups_outlined,
      'note' => Icons.sticky_note_2_outlined,
      _ => Icons.task_alt,
    };

void callPhone(String phone) => launchUrl(Uri.parse('tel:${phone.replaceAll(' ', '')}'));
