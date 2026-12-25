import 'package:material_ui/material_ui.dart';

/// Masar ERP brand, the same tokens as the portal (resources/sass/_modern.scss).
class Brand {
  static const brand500 = Color(0xFFE56828); // the logo orange: marks and charts
  static const brand600 = Color(0xFFC84B16); // buttons (4.7:1 with white)
  static const brand50 = Color(0xFFFFF4EC);
  static const ink900 = Color(0xFF1F1B18);
  static const ink600 = Color(0xFF5C544D);
  static const ink300 = Color(0xFFB9B0A8);
  static const surface = Color(0xFFFAF8F6);
  /// Success, danger and warning as text: lightened on dark surfaces, where the
  /// light theme's shades are too dim to read.
  static Color tone(BuildContext context, Color color) =>
      Theme.of(context).brightness == Brightness.dark ? Color.lerp(color, Colors.white, 0.45)! : color;

  /// The soft tint behind brand icons, readable in either theme.
  static Color tint(BuildContext context) =>
      Theme.of(context).brightness == Brightness.dark ? brand500.withValues(alpha: 0.18) : brand50;

  static const success = Color(0xFF2E7D4F);
  static const danger = Color(0xFFB3261E);
  static const warning = Color(0xFFB26A00);
}

ThemeData buildTheme(Brightness brightness) {
  final dark = brightness == Brightness.dark;
  final scheme = ColorScheme.fromSeed(
    seedColor: Brand.brand600,
    brightness: brightness,
    primary: dark ? Brand.brand500 : Brand.brand600,
    onPrimary: Colors.white,
    surface: dark ? const Color(0xFF1C1917) : Colors.white,
    error: Brand.danger,
  );
  final base = ThemeData(useMaterial3: true, colorScheme: scheme, brightness: brightness);
  return base.copyWith(
    scaffoldBackgroundColor: dark ? const Color(0xFF141210) : Brand.surface,
    // amounts sit on the trailing side of list rows: give them body size, not M3's small label
    listTileTheme: ListTileThemeData(minVerticalPadding: 12, leadingAndTrailingTextStyle: base.textTheme.bodyMedium?.copyWith(color: scheme.onSurface)),
    pageTransitionsTheme: const PageTransitionsTheme(builders: {
      TargetPlatform.android: _LiftFadeTransitions(),
      TargetPlatform.iOS: _LiftFadeTransitions(),
      TargetPlatform.linux: _LiftFadeTransitions(),
      TargetPlatform.macOS: _LiftFadeTransitions(),
      TargetPlatform.windows: _LiftFadeTransitions(),
      TargetPlatform.fuchsia: _LiftFadeTransitions(),
    }),
    appBarTheme: AppBarTheme(
      backgroundColor: dark ? const Color(0xFF141210) : Brand.surface,
      foregroundColor: dark ? Colors.white : Brand.ink900,
      surfaceTintColor: Colors.transparent,
      elevation: 0,
      scrolledUnderElevation: 0.5,
      centerTitle: false,
      titleTextStyle: base.textTheme.titleLarge?.copyWith(fontSize: 21, fontWeight: FontWeight.w800, color: dark ? Colors.white : Brand.ink900),
    ),
    navigationBarTheme: NavigationBarThemeData(
      backgroundColor: dark ? const Color(0xFF1C1917) : Colors.white,
      surfaceTintColor: Colors.transparent,
      indicatorColor: Brand.brand500.withValues(alpha: dark ? 0.28 : 0.16),
      elevation: 0,
      height: 68,
      iconTheme: WidgetStateProperty.resolveWith((s) => IconThemeData(
            color: s.contains(WidgetState.selected) ? (dark ? Brand.brand500 : Brand.brand600) : (dark ? Brand.ink300 : Brand.ink600))),
      labelTextStyle: WidgetStateProperty.resolveWith((s) => TextStyle(
            fontSize: 12,
            fontWeight: s.contains(WidgetState.selected) ? FontWeight.w800 : FontWeight.w500,
            color: s.contains(WidgetState.selected) ? (dark ? Brand.brand500 : Brand.brand600) : (dark ? Brand.ink300 : Brand.ink600))),
    ),
    segmentedButtonTheme: SegmentedButtonThemeData(
      style: SegmentedButton.styleFrom(
        selectedBackgroundColor: dark ? Brand.brand500.withValues(alpha: 0.3) : Brand.ink900,
        selectedForegroundColor: Colors.white,
        foregroundColor: dark ? Brand.ink300 : Brand.ink600,
        side: BorderSide(color: dark ? const Color(0xFF2E2A26) : const Color(0xFFE2DAD2)),
        visualDensity: VisualDensity.compact,
        textStyle: const TextStyle(fontWeight: FontWeight.w700, fontSize: 13),
      ),
    ),
    chipTheme: base.chipTheme.copyWith(
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(20)),
      side: BorderSide(color: dark ? const Color(0xFF2E2A26) : const Color(0xFFE2DAD2)),
      selectedColor: Brand.brand500.withValues(alpha: 0.18),
    ),
    bottomSheetTheme: BottomSheetThemeData(
      backgroundColor: dark ? const Color(0xFF1C1917) : Colors.white,
      surfaceTintColor: Colors.transparent,
      showDragHandle: true,
      shape: const RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(24))),
    ),
    dialogTheme: DialogThemeData(
      backgroundColor: dark ? const Color(0xFF1C1917) : Colors.white,
      surfaceTintColor: Colors.transparent,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(22)),
    ),
    snackBarTheme: SnackBarThemeData(
      behavior: SnackBarBehavior.floating,
      backgroundColor: Brand.ink900,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
    ),
    floatingActionButtonTheme: FloatingActionButtonThemeData(
      backgroundColor: Brand.brand600,
      foregroundColor: Colors.white,
      elevation: 2,
      highlightElevation: 4,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(18)),
      extendedTextStyle: const TextStyle(fontWeight: FontWeight.w700),
    ),
    cardTheme: CardThemeData(
      elevation: 0,
      margin: EdgeInsets.zero,
      color: dark ? const Color(0xFF1C1917) : Colors.white,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(18),
        side: BorderSide(color: dark ? const Color(0xFF2E2A26) : const Color(0xFFEDE6DF)),
      ),
    ),
    inputDecorationTheme: InputDecorationTheme(
      filled: true,
      fillColor: dark ? const Color(0xFF221F1C) : Colors.white,
      border: OutlineInputBorder(borderRadius: BorderRadius.circular(14)),
      enabledBorder: OutlineInputBorder(
        borderRadius: BorderRadius.circular(14),
        borderSide: BorderSide(color: dark ? const Color(0xFF3A3531) : const Color(0xFFE2DAD2)),
      ),
      focusedBorder: OutlineInputBorder(
        borderRadius: BorderRadius.circular(14),
        borderSide: BorderSide(color: dark ? Brand.brand500 : Brand.brand600, width: 1.6),
      ),
      contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 14),
    ),
    outlinedButtonTheme: OutlinedButtonThemeData(
      style: OutlinedButton.styleFrom(shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14))),
    ),
    filledButtonTheme: FilledButtonThemeData(
      // white text needs the deeper orange in both themes
      style: FilledButton.styleFrom(
        backgroundColor: Brand.brand600,
        foregroundColor: Colors.white,
        minimumSize: const Size(64, 50),
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
        textStyle: const TextStyle(fontWeight: FontWeight.w700, fontSize: 15),
      ),
    ),
    dividerTheme: DividerThemeData(color: dark ? const Color(0xFF2E2A26) : const Color(0xFFEDE8E3), space: 1),
  );
}

/// A new screen lifts a little and fades in over the old one, which settles back.
class _LiftFadeTransitions extends PageTransitionsBuilder {
  const _LiftFadeTransitions();

  @override
  Widget buildTransitions<T>(PageRoute<T> route, BuildContext context, Animation<double> animation, Animation<double> secondaryAnimation, Widget child) {
    final inT = CurvedAnimation(parent: animation, curve: Curves.easeOutCubic, reverseCurve: Curves.easeInCubic);
    final outT = CurvedAnimation(parent: secondaryAnimation, curve: Curves.easeOutCubic);
    return FadeTransition(
      opacity: inT,
      child: SlideTransition(
        position: Tween(begin: const Offset(0, 0.04), end: Offset.zero).animate(inT),
        child: ScaleTransition(scale: Tween(begin: 1.0, end: 0.97).animate(outT), child: child),
      ),
    );
  }
}
