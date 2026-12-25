import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/l10n/strings.dart';
import '../../core/providers.dart';
import '../../core/theme.dart';
import '../../core/widgets/common.dart';
import '../pos/pos_providers.dart';
import '../pos/pos_screen.dart';

/// No open register: choose the location and the cash in the drawer.
class OpenRegister extends ConsumerStatefulWidget {
  const OpenRegister({super.key});

  @override
  ConsumerState<OpenRegister> createState() => _OpenRegisterState();
}

class _OpenRegisterState extends ConsumerState<OpenRegister> {
  final _amount = TextEditingController();
  int? _location;
  bool _busy = false;

  Future<void> _open() async {
    if (_location == null) return;
    setState(() => _busy = true);
    try {
      await ref.read(apiProvider).post('/cash-register/open', {'location_id': _location, 'amount': parseNumber(_amount.text) ?? 0});
      ref.read(currentLocationProvider.notifier).set(_location!);
      ref.invalidate(registerProvider);
    } catch (e) {
      if (mounted) showError(context, e);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final me = ref.watch(meProvider);
    _location ??= ref.watch(currentLocationProvider);
    if (me.locations.isEmpty) return EmptyState(icon: Icons.place_outlined, message: context.tr('no_locations'));

    return Center(
      child: SingleChildScrollView(
        padding: const EdgeInsets.all(24),
        child: ConstrainedBox(
          constraints: const BoxConstraints(maxWidth: 420),
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            const Icon(Icons.point_of_sale, size: 56, color: Brand.brand600),
            const SizedBox(height: 12),
            Text(context.tr('open_register'), textAlign: TextAlign.center, style: Theme.of(context).textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w800)),
            const SizedBox(height: 6),
            Text(context.tr('open_register_hint'), textAlign: TextAlign.center, style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant)),
            const SizedBox(height: 24),
            DropdownButtonFormField<int>(
              initialValue: _location,
              decoration: InputDecoration(labelText: context.tr('location'), prefixIcon: const Icon(Icons.place_outlined)),
              items: [for (final l in me.locations) DropdownMenuItem(value: l.id, child: Text(l.name))],
              onChanged: (v) => setState(() => _location = v),
            ),
            const SizedBox(height: 14),
            TextField(
              controller: _amount,
              keyboardType: const TextInputType.numberWithOptions(decimal: true),
              decoration: InputDecoration(labelText: context.tr('opening_cash'), prefixIcon: const Icon(Icons.payments_outlined)),
            ),
            const SizedBox(height: 20),
            FilledButton(onPressed: _busy || _location == null ? null : _open, child: Text(context.tr('open_register'))),
          ]),
        ),
      ),
    );
  }
}
