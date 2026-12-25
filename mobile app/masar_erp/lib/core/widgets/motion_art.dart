import 'package:lottie/lottie.dart';
import 'package:material_ui/material_ui.dart';
import 'package:rive/rive.dart' as rive;

import 'motion.dart';

// The files are drawn by tool/make_motion_assets.py. Lottie plays the moments
// that run once from start to end; Rive draws what follows the app's state.

/// A Lottie file played once, or its last frame when motion is reduced.
class LottieOnce extends StatelessWidget {
  const LottieOnce(this.name, {super.key, required this.width, required this.height, this.delegates});
  final String name;
  final double width;
  final double height;
  final LottieDelegates? delegates;

  @override
  Widget build(BuildContext context) => ExcludeSemantics(
        child: Lottie.asset(
          'assets/motion/$name.json',
          width: width,
          height: height,
          repeat: false,
          controller: reduceMotion(context) ? const AlwaysStoppedAnimation(1) : null,
          delegates: delegates,
          errorBuilder: (_, _, _) => SizedBox(width: width, height: height),
        ),
      );
}

/// Three sheets fanning out behind the screen's own icon: a list with nothing in it yet.
class EmptyArt extends StatelessWidget {
  const EmptyArt({super.key, required this.icon});
  final IconData icon;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return SizedBox(
      width: 150,
      height: 130,
      child: Stack(alignment: Alignment.center, children: [
        LottieOnce('empty', width: 150, height: 130, delegates: LottieDelegates(values: [
          ValueDelegate.color(const ['front', 'sheet', 'paper'], value: scheme.surface),
        ])),
        Icon(icon, size: 38, color: scheme.primary),
      ]),
    );
  }
}

/// The cash register: its drawer slides out while [open] and back in when not.
class TillArt extends StatelessWidget {
  const TillArt({super.key, required this.open, this.width = 160});
  final bool open;
  final double width;

  @override
  Widget build(BuildContext context) => _RiveArt(
        artboard: 'till',
        width: width,
        height: width * 0.8,
        fallback: Icon(Icons.point_of_sale, size: width * 0.4, color: Theme.of(context).colorScheme.primary),
        state: open,
        // Rive prefers data binding, but view models only come out of its editor;
        // inputs are what a file drawn in code can carry.
        // ignore: deprecated_member_use
        apply: (machine, _) => machine.boolean('open')?.value = open,
      );
}

/// The cart: fills up with the number of items, and hops when one goes in.
class BasketArt extends StatelessWidget {
  const BasketArt({super.key, required this.count, this.size = 44});
  final double count;
  final double size;

  @override
  Widget build(BuildContext context) => _RiveArt(
        artboard: 'basket',
        width: size,
        height: size,
        fallback: Icon(Icons.shopping_basket, size: size * 0.6, color: Colors.white),
        state: count,
        apply: (machine, before) {
          // ignore: deprecated_member_use
          machine.number('count')?.value = count;
          // ignore: deprecated_member_use
          if (before is double && count > before) machine.trigger('add')?.fire();
        },
      );
}

/// One artboard of masar.riv. [apply] hands [state] to its state machine, on
/// load (with no earlier state) and whenever it changes. Where Rive's engine
/// cannot start, [fallback] stands in, so no screen depends on it.
class _RiveArt extends StatefulWidget {
  const _RiveArt({required this.artboard, required this.width, required this.height, required this.fallback, required this.state, required this.apply});
  final String artboard;
  final double width;
  final double height;
  final Widget fallback;
  final Object state;
  final void Function(rive.StateMachine machine, Object? before) apply;

  @override
  State<_RiveArt> createState() => _RiveArtState();
}

class _RiveArtState extends State<_RiveArt> {
  // the file is small and shared: loaded once and kept for the app's life
  static Future<rive.File?>? _file;
  rive.RiveWidgetController? _controller;
  bool _failed = false;

  static Future<rive.File?> _load() async {
    try {
      final started = await rive.RiveNative.init();
      if (started is rive.RiveNativeInitFailed) return null;
      // Flutter's own renderer: these are small drawings, not worth a GPU texture each
      return await rive.File.asset('assets/motion/masar.riv', riveFactory: rive.Factory.flutter);
    } catch (_) {
      return null;
    }
  }

  @override
  void initState() {
    super.initState();
    _start();
  }

  Future<void> _start() async {
    final file = await (_file ??= _load());
    if (file == null) _file = null; // try again on the next screen
    if (!mounted) return;
    rive.RiveWidgetController? controller;
    try {
      if (file != null) controller = rive.RiveWidgetController(file, artboardSelector: rive.ArtboardSelector.byName(widget.artboard));
    } on Exception {
      controller = null;
    }
    setState(() {
      _controller = controller;
      _failed = controller == null;
    });
    _apply(null);
  }

  void _apply(Object? before) {
    final machine = _controller?.stateMachine;
    if (machine == null) return;
    widget.apply(machine, before);
    // reduced motion: straight to where the movement ends
    if (reduceMotion(context)) {
      for (var i = 0; i < 4; i++) {
        machine.advanceAndApply(1);
      }
    }
    _controller!.scheduleRepaint();
  }

  @override
  void didUpdateWidget(covariant _RiveArt old) {
    super.didUpdateWidget(old);
    if (old.state != widget.state) _apply(old.state);
  }

  @override
  void dispose() {
    _controller?.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => ExcludeSemantics(
        child: IgnorePointer(
          child: SizedBox(
            width: widget.width,
            height: widget.height,
            child: _controller != null
                ? rive.RiveWidget(controller: _controller!, keyboardFocus: false)
                : _failed
                    ? Center(child: widget.fallback)
                    : null,
          ),
        ),
      );
}
