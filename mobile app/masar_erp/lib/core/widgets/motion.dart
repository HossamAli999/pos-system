import 'package:material_ui/material_ui.dart';

/// Whether the user asked the system for less motion.
bool reduceMotion(BuildContext context) => MediaQuery.maybeDisableAnimationsOf(context) ?? false;

/// Fades and lifts its child in once, after a delay that grows with [index]
/// (lists and grids come in one after another, the first dozen only).
class FadeSlideIn extends StatefulWidget {
  const FadeSlideIn({super.key, required this.child, this.index = 0, this.offset = 14});
  final Widget child;
  final int index;
  final double offset;

  @override
  State<FadeSlideIn> createState() => _FadeSlideInState();
}

class _FadeSlideInState extends State<FadeSlideIn> with SingleTickerProviderStateMixin {
  late final _c = AnimationController(vsync: this, duration: const Duration(milliseconds: 380));
  late final _t = CurvedAnimation(parent: _c, curve: Curves.easeOutCubic);

  @override
  void initState() {
    super.initState();
    final delay = Duration(milliseconds: 40 * widget.index.clamp(0, 12));
    Future.delayed(delay, () {
      if (mounted) _c.forward();
    });
  }

  @override
  void dispose() {
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    if (reduceMotion(context)) return widget.child;
    return AnimatedBuilder(
      animation: _t,
      child: widget.child,
      builder: (context, child) => Opacity(
        opacity: _t.value,
        child: Transform.translate(offset: Offset(0, widget.offset * (1 - _t.value)), child: child),
      ),
    );
  }
}

/// A number that counts up to [value] when it first shows or changes.
class CountUp extends StatelessWidget {
  const CountUp({super.key, required this.value, required this.format, this.style});
  final double value;
  final String Function(double) format;
  final TextStyle? style;

  @override
  Widget build(BuildContext context) {
    if (reduceMotion(context)) return Text(format(value), style: style);
    return TweenAnimationBuilder<double>(
      tween: Tween(begin: 0, end: value),
      duration: const Duration(milliseconds: 900),
      curve: Curves.easeOutCubic,
      builder: (context, v, _) => Text(format(v), style: style),
    );
  }
}

/// Shrinks a little under the finger, so a tap is felt before the next screen comes.
class Pressable extends StatefulWidget {
  const Pressable({super.key, required this.child, this.onTap});
  final Widget child;
  final VoidCallback? onTap;

  @override
  State<Pressable> createState() => _PressableState();
}

class _PressableState extends State<Pressable> {
  bool _down = false;

  @override
  Widget build(BuildContext context) {
    return GestureDetector(
      behavior: HitTestBehavior.opaque,
      onTapDown: widget.onTap == null ? null : (_) => setState(() => _down = true),
      onTapUp: widget.onTap == null ? null : (_) => setState(() => _down = false),
      onTapCancel: () => setState(() => _down = false),
      onTap: widget.onTap,
      child: AnimatedScale(
        scale: _down ? 0.97 : 1,
        duration: const Duration(milliseconds: 110),
        curve: Curves.easeOut,
        child: widget.child,
      ),
    );
  }
}

/// A soft light that sweeps across its child: the shape of what is loading.
class Shimmer extends StatefulWidget {
  const Shimmer({super.key, required this.child});
  final Widget child;

  @override
  State<Shimmer> createState() => _ShimmerState();
}

class _ShimmerState extends State<Shimmer> with SingleTickerProviderStateMixin {
  late final _c = AnimationController(vsync: this, duration: const Duration(milliseconds: 1300))..repeat();

  @override
  void dispose() {
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final dark = Theme.of(context).brightness == Brightness.dark;
    final base = dark ? const Color(0xFF2A2623) : const Color(0xFFEFEAE5);
    final light = dark ? const Color(0xFF3A3531) : const Color(0xFFFBF8F5);
    if (reduceMotion(context)) return ColorFiltered(colorFilter: ColorFilter.mode(base, BlendMode.srcIn), child: widget.child);
    return AnimatedBuilder(
      animation: _c,
      child: widget.child,
      builder: (context, child) => ShaderMask(
        blendMode: BlendMode.srcIn,
        shaderCallback: (rect) {
          final x = -1.5 + 3 * _c.value;
          return LinearGradient(
            begin: Alignment(x - 1, -0.3),
            end: Alignment(x + 1, 0.3),
            colors: [base, light, base],
            stops: const [0.35, 0.5, 0.65],
          ).createShader(rect);
        },
        child: child,
      ),
    );
  }
}

/// A grey block in a skeleton.
class Bone extends StatelessWidget {
  const Bone({super.key, this.width, this.height = 12, this.radius = 6});
  final double? width;
  final double height;
  final double radius;

  @override
  Widget build(BuildContext context) => Container(
        width: width,
        height: height,
        decoration: BoxDecoration(color: Colors.white, borderRadius: BorderRadius.circular(radius)),
      );
}

/// Rows of cards while a list loads.
class SkeletonList extends StatelessWidget {
  const SkeletonList({super.key, this.count = 7, this.padding = const EdgeInsets.fromLTRB(12, 8, 12, 0)});
  final int count;
  final EdgeInsets padding;

  @override
  Widget build(BuildContext context) {
    return Shimmer(
      child: ListView.builder(
        physics: const NeverScrollableScrollPhysics(),
        padding: padding,
        itemCount: count,
        itemBuilder: (_, i) => Container(
          margin: const EdgeInsets.only(bottom: 8),
          padding: const EdgeInsets.all(14),
          decoration: BoxDecoration(border: Border.all(color: Colors.white, width: 1.2), borderRadius: BorderRadius.circular(16)),
          child: Row(children: [
            const Bone(width: 40, height: 40, radius: 20),
            const SizedBox(width: 12),
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Bone(width: i.isEven ? 170 : 130, height: 13),
                const SizedBox(height: 8),
                Bone(width: i.isEven ? 110 : 150, height: 10),
              ]),
            ),
            const SizedBox(width: 12),
            const Bone(width: 64, height: 14),
          ]),
        ),
      ),
    );
  }
}

/// A card-shaped skeleton for details and figures.
class SkeletonBlock extends StatelessWidget {
  const SkeletonBlock({super.key, this.lines = 5});
  final int lines;

  @override
  Widget build(BuildContext context) {
    return LayoutBuilder(builder: (context, box) {
      final body = _body(context);
      if (!box.hasBoundedHeight) return body;
      return SingleChildScrollView(physics: const NeverScrollableScrollPhysics(), padding: const EdgeInsets.all(12), child: body);
    });
  }

  Widget _body(BuildContext context) {
    return Shimmer(
      child: Padding(
        padding: const EdgeInsets.symmetric(vertical: 4),
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          const Bone(height: 84, radius: 16),
          const SizedBox(height: 12),
          for (var i = 0; i < lines; i++)
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 7),
              child: Row(children: [
                Bone(width: 90.0 + (i % 3) * 30, height: 11),
                const Spacer(),
                Bone(width: 60.0 + (i % 2) * 24, height: 11),
              ]),
            ),
        ]),
      ),
    );
  }
}

/// Product cards while the POS loads.
class SkeletonGrid extends StatelessWidget {
  const SkeletonGrid({super.key, required this.delegate, this.padding = const EdgeInsets.all(12)});
  final SliverGridDelegate delegate;
  final EdgeInsets padding;

  @override
  Widget build(BuildContext context) => Shimmer(
        child: GridView.builder(
          physics: const NeverScrollableScrollPhysics(),
          padding: padding,
          gridDelegate: delegate,
          itemCount: 8,
          itemBuilder: (_, _) => const Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Expanded(child: Bone(width: double.infinity, height: double.infinity, radius: 18)),
            SizedBox(height: 10),
            Bone(width: 110),
            SizedBox(height: 8),
            Bone(width: 64, height: 10),
            SizedBox(height: 6),
          ]),
        ),
      );
}
