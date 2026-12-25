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
    appBarTheme: AppBarTheme(
      backgroundColor: dark ? const Color(0xFF1C1917) : Colors.white,
      foregroundColor: dark ? Colors.white : Brand.ink900,
      elevation: 0,
      scrolledUnderElevation: 1,
      centerTitle: false,
    ),
    cardTheme: CardThemeData(
      elevation: 0,
      margin: EdgeInsets.zero,
      color: dark ? const Color(0xFF1C1917) : Colors.white,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(12),
        side: BorderSide(color: dark ? const Color(0xFF2E2A26) : const Color(0xFFEDE8E3)),
      ),
    ),
    inputDecorationTheme: InputDecorationTheme(
      filled: true,
      fillColor: dark ? const Color(0xFF221F1C) : Colors.white,
      border: OutlineInputBorder(borderRadius: BorderRadius.circular(10)),
      contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
    ),
    filledButtonTheme: FilledButtonThemeData(
      style: FilledButton.styleFrom(
        minimumSize: const Size(64, 48),
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
      ),
    ),
    dividerTheme: DividerThemeData(color: dark ? const Color(0xFF2E2A26) : const Color(0xFFEDE8E3), space: 1),
  );
}
