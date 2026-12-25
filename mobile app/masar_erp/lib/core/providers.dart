import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'auth/session.dart';
import 'format.dart';

/// The business's number, money and date formats.
final fmtProvider = Provider<Fmt>((ref) => Fmt(ref.watch(meProvider).business));

/// The location the user works at in the app (the register's, or the first
/// one they may use). Null when the user has no location.
class CurrentLocation extends Notifier<int?> {
  @override
  int? build() {
    final me = ref.watch(meProvider);
    final saved = ref.read(sharedPrefsProvider).getInt('location_id');
    if (saved != null && me.locations.any((l) => l.id == saved)) return saved;
    return me.locations.isEmpty ? null : me.locations.first.id;
  }

  void set(int id) {
    ref.read(sharedPrefsProvider).setInt('location_id', id);
    state = id;
  }
}

final currentLocationProvider = NotifierProvider<CurrentLocation, int?>(CurrentLocation.new);
