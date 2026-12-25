import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../core/auth/session.dart';

/// The user's open cash register, or null.
final registerProvider = FutureProvider.autoDispose<Map<String, dynamic>?>((ref) async {
  final res = await ref.watch(apiProvider).get('/cash-register');
  return res['data'] as Map<String, dynamic>?;
});

/// Payment methods, walk-in customer and what the user may change, for a location.
final posSettingsProvider = FutureProvider.autoDispose.family<Map<String, dynamic>, int>((ref, locationId) async {
  final res = await ref.watch(apiProvider).get('/pos/settings', query: {'location_id': locationId});
  return res['data'] as Map<String, dynamic>;
});
