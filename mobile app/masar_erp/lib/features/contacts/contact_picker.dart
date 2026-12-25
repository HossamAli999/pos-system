import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/format.dart';
import '../../core/auth/session.dart';
import '../../core/l10n/strings.dart';
import '../../core/widgets/paged_list.dart';

/// Picks a customer or supplier: search, scroll, tap.
Future<Map<String, dynamic>?> pickContact(BuildContext context, {String type = 'customer'}) {
  return showModalBottomSheet<Map<String, dynamic>>(
    context: context,
    isScrollControlled: true,
    useSafeArea: true,
    builder: (_) => FractionallySizedBox(heightFactor: 0.9, child: _Picker(type: type)),
  );
}

class _Picker extends ConsumerStatefulWidget {
  const _Picker({required this.type});
  final String type;

  @override
  ConsumerState<_Picker> createState() => _PickerState();
}

class _PickerState extends ConsumerState<_Picker> {
  String _q = '';
  Timer? _t;

  @override
  void dispose() {
    _t?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final api = ref.watch(apiProvider);
    return Column(
      children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 12, 16, 8),
          child: TextField(
            autofocus: true,
            decoration: InputDecoration(prefixIcon: const Icon(Icons.search), hintText: context.tr('search_contacts')),
            onChanged: (v) {
              _t?.cancel();
              _t = Timer(const Duration(milliseconds: 350), () => setState(() => _q = v.trim()));
            },
          ),
        ),
        Expanded(
          child: PagedList<Map<String, dynamic>>(
            filterKey: _q,
            fetch: (page) async =>
                PageResult.fromJson(await api.get('/contacts', query: {'type': widget.type, 'search': _q, 'page': page}), (j) => j),
            itemBuilder: (context, c) {
              final business = (c['supplier_business_name'] as String?) ?? '';
              final supplier = widget.type == 'supplier' && business.isNotEmpty;
              return ListTile(
                leading: CircleAvatar(child: Icon(supplier ? Icons.storefront_outlined : Icons.person_outline)),
                title: Text(supplier ? business : '${c['name'] ?? business}'),
                subtitle: Text([if (supplier) c['name'], c['mobile'], c['contact_id']].whereType<String>().map(bidi).join('  ·  ')),
                onTap: () => Navigator.pop(context, c),
              );
            },
          ),
        ),
      ],
    );
  }
}
