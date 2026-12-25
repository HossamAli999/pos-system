import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../api/api_client.dart';
import '../l10n/strings.dart';
import '../theme.dart';
import 'motion.dart';

String errorText(BuildContext context, Object error) {
  if (error is ApiException) {
    if (error.message == 'network') return context.tr('error_network');
    if (error.message == 'timeout') return context.tr('error_timeout');
    return error.display;
  }
  return '$error';
}

void showError(BuildContext context, Object error) {
  ScaffoldMessenger.of(context).showSnackBar(SnackBar(
    content: Text(errorText(context, error)),
    backgroundColor: Brand.danger,
    behavior: SnackBarBehavior.floating,
  ));
}

void showDone(BuildContext context, String message) {
  ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(message), behavior: SnackBarBehavior.floating));
}

class ErrorView extends StatelessWidget {
  const ErrorView({super.key, required this.error, this.onRetry});
  final Object error;
  final VoidCallback? onRetry;

  @override
  Widget build(BuildContext context) {
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(24),
        child: Column(mainAxisSize: MainAxisSize.min, children: [
          Icon(Icons.cloud_off_outlined, size: 44, color: Theme.of(context).colorScheme.error),
          const SizedBox(height: 12),
          Text(errorText(context, error), textAlign: TextAlign.center),
          if (onRetry != null) ...[
            const SizedBox(height: 16),
            OutlinedButton.icon(onPressed: onRetry, icon: const Icon(Icons.refresh), label: Text(context.tr('retry'))),
          ],
        ]),
      ),
    );
  }
}

class EmptyState extends StatelessWidget {
  const EmptyState({super.key, this.icon = Icons.inbox_outlined, this.message, this.action});
  final IconData icon;
  final String? message;
  final Widget? action;

  @override
  Widget build(BuildContext context) {
    final muted = Theme.of(context).colorScheme.onSurfaceVariant;
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(32),
        child: Column(mainAxisSize: MainAxisSize.min, children: [
          FadeSlideIn(child: _EmptyArt(icon: icon)),
          const SizedBox(height: 16),
          Text(message ?? context.tr('nothing_here'), textAlign: TextAlign.center, style: TextStyle(color: muted)),
          if (action != null) ...[const SizedBox(height: 16), action!],
        ]),
      ),
    );
  }
}

/// An icon on a sheet of paper, with two more behind it: a list with nothing in it yet.
class _EmptyArt extends StatelessWidget {
  const _EmptyArt({required this.icon});
  final IconData icon;

  @override
  Widget build(BuildContext context) {
    final dark = Theme.of(context).brightness == Brightness.dark;
    Widget sheet(double angle, Color color, [Widget? child]) => Transform.rotate(
          angle: angle,
          child: Container(
            width: 84,
            height: 100,
            decoration: BoxDecoration(
              color: color,
              borderRadius: BorderRadius.circular(18),
              border: Border.all(color: Brand.brand500.withValues(alpha: 0.25)),
            ),
            child: child,
          ),
        );
    return SizedBox(
      width: 150,
      height: 130,
      child: Stack(alignment: Alignment.center, children: [
        sheet(-0.24, Brand.brand500.withValues(alpha: 0.22)),
        sheet(0.18, Brand.brand500.withValues(alpha: 0.12)),
        sheet(0, dark ? const Color(0xFF1C1917) : Colors.white, Icon(icon, size: 38, color: dark ? Brand.brand500 : Brand.brand600)),
      ]),
    );
  }
}

/// An AsyncValue's three states, in one shape across the app.
/// While loading it shows [skeleton] (a card-shaped placeholder by default),
/// then fades the data in.
class AsyncBody<T> extends StatelessWidget {
  const AsyncBody({super.key, required this.value, required this.data, this.onRetry, this.skeleton});
  final AsyncValue<T> value;
  final Widget Function(T data) data;
  final VoidCallback? onRetry;
  final Widget? skeleton;

  @override
  Widget build(BuildContext context) {
    final child = value.when(
      skipLoadingOnRefresh: true,
      data: (d) => KeyedSubtree(key: const ValueKey('data'), child: data(d)),
      loading: () => KeyedSubtree(key: const ValueKey('loading'), child: skeleton ?? const SkeletonBlock()),
      error: (e, _) => KeyedSubtree(key: const ValueKey('error'), child: ErrorView(error: e, onRetry: onRetry)),
    );
    if (reduceMotion(context)) return child;
    return AnimatedSwitcher(
      duration: const Duration(milliseconds: 260),
      switchInCurve: Curves.easeOut,
      layoutBuilder: (current, previous) => Stack(alignment: Alignment.topCenter, children: [...previous, ?current]),
      child: child,
    );
  }
}

/// A coloured label for a payment or order status.
class StatusChip extends StatelessWidget {
  const StatusChip(this.status, {super.key, this.label});
  final String status;
  final String? label;

  @override
  Widget build(BuildContext context) {
    final color = switch (status) {
      'paid' || 'final' || 'received' || 'completed' => Brand.success,
      'due' || 'overdue' || 'cancelled' => Brand.danger,
      'partial' || 'pending' || 'ordered' => Brand.warning,
      _ => Theme.of(context).colorScheme.onSurfaceVariant,
    };
    final text = label ?? (const ['paid', 'due', 'partial', 'final', 'draft', 'quotation'].contains(status) ? context.tr(status) : status);
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
      decoration: BoxDecoration(color: color.withValues(alpha: 0.12), borderRadius: BorderRadius.circular(20)),
      child: Text(text, style: TextStyle(color: Brand.tone(context, color), fontSize: 12, fontWeight: FontWeight.w600)),
    );
  }
}

/// A label and a value on one line (details screens).
class InfoRow extends StatelessWidget {
  const InfoRow(this.label, this.value, {super.key, this.bold = false, this.valueColor});
  final String label;
  final String value;
  final bool bold;
  final Color? valueColor;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 6),
      child: Row(mainAxisAlignment: MainAxisAlignment.spaceBetween, crossAxisAlignment: CrossAxisAlignment.start, children: [
        Flexible(child: Text(label, style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant))),
        const SizedBox(width: 12),
        Flexible(
          child: Text(value,
              textAlign: TextAlign.end,
              style: TextStyle(fontWeight: bold ? FontWeight.w700 : FontWeight.w500, color: valueColor)),
        ),
      ]),
    );
  }
}

/// A titled card section.
class Section extends StatelessWidget {
  const Section({super.key, this.title, required this.child, this.trailing, this.padding = const EdgeInsets.all(16)});
  final String? title;
  final Widget child;
  final Widget? trailing;
  final EdgeInsets padding;

  @override
  Widget build(BuildContext context) {
    return Card(
      margin: const EdgeInsets.only(bottom: 12),
      child: Padding(
        padding: padding,
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          if (title != null)
            Padding(
              padding: const EdgeInsets.only(bottom: 8),
              child: Row(children: [
                Expanded(child: Text(title!, style: Theme.of(context).textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w700))),
                ?trailing,
              ]),
            ),
          child,
        ]),
      ),
    );
  }
}
