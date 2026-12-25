import 'package:material_ui/material_ui.dart';

import '../../core/theme.dart';
import '../../core/widgets/motion.dart';

/// While the saved session is checked: the mark grows in, and a thin line runs under it.
class SplashScreen extends StatelessWidget {
  const SplashScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final still = reduceMotion(context);
    return Scaffold(
      body: Center(
        child: Column(mainAxisSize: MainAxisSize.min, children: [
          TweenAnimationBuilder<double>(
            tween: Tween(begin: still ? 1 : 0.6, end: 1),
            duration: const Duration(milliseconds: 700),
            curve: Curves.easeOutBack,
            builder: (context, v, child) => Opacity(opacity: ((v - 0.6) / 0.4).clamp(0, 1).toDouble(), child: Transform.scale(scale: v, child: child)),
            child: Image.asset('assets/brand/masar-mark.png', height: 84),
          ),
          const SizedBox(height: 28),
          SizedBox(
            width: 120,
            child: ClipRRect(
              borderRadius: BorderRadius.circular(4),
              child: const LinearProgressIndicator(minHeight: 3, color: Brand.brand500, backgroundColor: Brand.brand50),
            ),
          ),
        ]),
      ),
    );
  }
}
