import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'auth/session.dart';

/// Pick lists for the app's forms (payment methods for a location, units,
/// categories, brands, taxes, expense categories).
final lookupsProvider = FutureProvider.autoDispose.family<Map<String, dynamic>, int?>((ref, locationId) async {
  final res = await ref.watch(apiProvider).get('/lookups', query: {'location_id': ?locationId});
  return res['data'] as Map<String, dynamic>;
});

List<Map<String, dynamic>> listOf(Map<String, dynamic> lookups, String key) =>
    ((lookups[key] as List?) ?? const []).map((e) => (e as Map).cast<String, dynamic>()).toList();
