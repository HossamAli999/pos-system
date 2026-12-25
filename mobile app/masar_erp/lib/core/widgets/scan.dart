import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';
import 'package:mobile_scanner/mobile_scanner.dart';

import '../l10n/strings.dart';
import '../theme.dart';
import 'common.dart';
import 'motion.dart';

/// Scans one barcode and returns it; null when closed.
Future<String?> scanOne(BuildContext context) =>
    Navigator.of(context, rootNavigator: true).push<String>(MaterialPageRoute(fullscreenDialog: true, builder: (_) => const ScanScreen()));

/// Scans one barcode after another. [onCode] handles each and returns what to
/// say about it, or null when it means nothing here; [summary] stays below.
Future<void> scanMany(BuildContext context, {required Future<String?> Function(String code) onCode, Widget? summary}) =>
    Navigator.of(context, rootNavigator: true)
        .push<void>(MaterialPageRoute(fullscreenDialog: true, builder: (_) => ScanScreen(onCode: onCode, summary: summary)));

/// The end of a search or code field that fills it from the camera.
class ScanIcon extends StatelessWidget {
  const ScanIcon({super.key, required this.onCode});
  final ValueChanged<String> onCode;

  @override
  Widget build(BuildContext context) => IconButton(
        icon: const Icon(Icons.qr_code_scanner),
        tooltip: context.tr('scan_barcode'),
        onPressed: () async {
          final code = await scanOne(context);
          if (code != null) onCode(code);
        },
      );
}

/// The camera reads the code in front of it several times a second. This lets
/// each one through once, and again only after it has been out of sight.
class ScanGate {
  ScanGate({this.gap = const Duration(milliseconds: 1200)});
  final Duration gap;
  String? _last;
  DateTime? _seen;

  bool accept(String code, DateTime now) {
    final again = code == _last && now.difference(_seen!) < gap;
    _last = code;
    _seen = now;
    return !again;
  }
}

class ScanScreen extends StatefulWidget {
  const ScanScreen({super.key, this.onCode, this.summary, this.camera});
  final Future<String?> Function(String code)? onCode;
  final Widget? summary;

  /// Stands in for the camera in tests.
  final Widget Function(ValueChanged<String> onCode)? camera;

  @override
  State<ScanScreen> createState() => _ScanScreenState();
}

class _ScanScreenState extends State<ScanScreen> {
  // what shops print on goods and shelves; fewer kinds read faster
  late final _controller = MobileScannerController(formats: const [
    BarcodeFormat.ean13, BarcodeFormat.ean8, BarcodeFormat.upcA, BarcodeFormat.upcE, BarcodeFormat.code128, //
    BarcodeFormat.code39, BarcodeFormat.code93, BarcodeFormat.itf14, BarcodeFormat.qrCode, BarcodeFormat.dataMatrix,
  ]);
  final _gate = ScanGate();
  bool _busy = false;
  bool _closed = false;
  ({String text, bool ok})? _last;
  int _count = 0;

  @override
  void dispose() {
    if (widget.camera == null) _controller.dispose();
    super.dispose();
  }

  Future<void> _read(String raw) async {
    final code = raw.trim();
    if (code.isEmpty || _closed || _busy || !_gate.accept(code, DateTime.now())) return;
    if (widget.onCode == null) {
      _closed = true;
      HapticFeedback.mediumImpact();
      Navigator.pop(context, code);
      return;
    }
    _busy = true;
    String? said;
    String? failed;
    try {
      said = await widget.onCode!(code);
    } catch (e) {
      if (mounted) failed = errorText(context, e);
    }
    _busy = false;
    if (!mounted) return;
    if (said != null) {
      HapticFeedback.mediumImpact();
      SystemSound.play(SystemSoundType.click);
    } else {
      HapticFeedback.vibrate();
    }
    setState(() {
      _count++;
      _last = (text: said ?? failed ?? context.tr('barcode_not_found', {'code': code}), ok: said != null);
    });
  }

  @override
  Widget build(BuildContext context) {
    final many = widget.onCode != null;
    return Scaffold(
      backgroundColor: Colors.black,
      appBar: AppBar(
        title: Text(context.tr('scan_barcode')),
        actions: [
          if (widget.camera == null)
            ValueListenableBuilder(
              valueListenable: _controller,
              builder: (context, state, _) => state.torchState == TorchState.unavailable
                  ? const SizedBox.shrink()
                  : IconButton(
                      icon: Icon(state.torchState == TorchState.on ? Icons.flash_on : Icons.flash_off),
                      tooltip: context.tr('torch'),
                      onPressed: _controller.toggleTorch,
                    ),
            ),
        ],
      ),
      body: Column(children: [
        Expanded(
          child: Stack(fit: StackFit.expand, children: [
            widget.camera?.call(_read) ??
                MobileScanner(
                  controller: _controller,
                  onDetect: (capture) {
                    final code = capture.barcodes.map((b) => b.rawValue).whereType<String>().firstOrNull;
                    if (code != null) _read(code);
                  },
                  errorBuilder: (context, error) => _NoCamera(denied: error.errorCode == MobileScannerErrorCode.permissionDenied),
                ),
            IgnorePointer(
              child: Center(
                child: FractionallySizedBox(
                  widthFactor: 0.78,
                  child: AspectRatio(
                    aspectRatio: 1.7,
                    child: DecoratedBox(
                      decoration: BoxDecoration(border: Border.all(color: Colors.white70, width: 2), borderRadius: BorderRadius.circular(20)),
                    ),
                  ),
                ),
              ),
            ),
          ]),
        ),
        Material(
          color: Theme.of(context).colorScheme.surface,
          child: SafeArea(
            top: false,
            child: Padding(
              padding: const EdgeInsets.fromLTRB(16, 14, 16, 12),
              child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                if (_last == null)
                  Text(context.tr('scan_hint'), textAlign: TextAlign.center)
                else
                  FadeSlideIn(
                    key: ValueKey(_count),
                    child: Row(children: [
                      Icon(_last!.ok ? Icons.check_circle : Icons.error_outline, color: Brand.tone(context, _last!.ok ? Brand.success : Brand.danger)),
                      const SizedBox(width: 10),
                      Expanded(child: Text(_last!.text, style: const TextStyle(fontWeight: FontWeight.w700))),
                    ]),
                  ),
                if (many) ...[
                  if (widget.summary != null) ...[const Divider(height: 22), widget.summary!],
                  const SizedBox(height: 12),
                  FilledButton(
                    style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(50)),
                    onPressed: () => Navigator.pop(context),
                    child: Text(context.tr('done')),
                  ),
                ],
              ]),
            ),
          ),
        ),
      ]),
    );
  }
}

class _NoCamera extends StatelessWidget {
  const _NoCamera({required this.denied});
  final bool denied;

  @override
  Widget build(BuildContext context) => ColoredBox(
        color: Colors.black,
        child: Center(
          child: Padding(
            padding: const EdgeInsets.all(32),
            child: Column(mainAxisSize: MainAxisSize.min, children: [
              const Icon(Icons.no_photography_outlined, color: Colors.white70, size: 48),
              const SizedBox(height: 14),
              Text(context.tr(denied ? 'camera_denied' : 'camera_failed'), textAlign: TextAlign.center, style: const TextStyle(color: Colors.white)),
            ]),
          ),
        ),
      );
}
