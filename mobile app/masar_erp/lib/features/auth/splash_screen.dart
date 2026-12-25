import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lottie/lottie.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/theme.dart';
import '../../core/widgets/motion.dart';

/// Set once the opening animation has played, so the router can move on.
class SplashDone extends Notifier<bool> {
  @override
  bool build() => false;
  void finish() => state = true;
}

final splashDoneProvider = NotifierProvider<SplashDone, bool>(SplashDone.new);

/// The first second of a cold start: the mark is drawn while the saved session
/// is checked. A line shows below it only if that check takes longer.
class SplashScreen extends ConsumerStatefulWidget {
  const SplashScreen({super.key});

  @override
  ConsumerState<SplashScreen> createState() => _SplashScreenState();
}

class _SplashScreenState extends ConsumerState<SplashScreen> with SingleTickerProviderStateMixin {
  late final _c = AnimationController(vsync: this, duration: const Duration(milliseconds: 1150));

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) async {
      if (!mounted) return;
      if (reduceMotion(context)) {
        _c.value = 1;
      } else {
        await _c.forward().orCancel.catchError((_) {});
      }
      if (mounted) ref.read(splashDoneProvider.notifier).finish();
    });
  }

  @override
  void dispose() {
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final waiting = ref.watch(splashDoneProvider);
    return Scaffold(
      body: Center(
        child: Column(mainAxisSize: MainAxisSize.min, children: [
          Lottie.asset('assets/motion/splash.json', controller: _c, width: 116, height: 96, frameRate: FrameRate.max),
          const SizedBox(height: 28),
          SizedBox(
            width: 120,
            height: 3,
            child: waiting ? LinearProgressIndicator(minHeight: 3, color: Brand.brand500, backgroundColor: Brand.tint(context)) : null,
          ),
        ]),
      ),
    );
  }
}
