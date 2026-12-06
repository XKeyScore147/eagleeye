import 'package:google_fonts/google_fonts.dart';
import 'package:material_ui/material_ui.dart';

/// EagleEye cyber theme. Status colours are always paired with an icon and a label.
class Ee {
  static const bg = Color(0xFF050A14);
  static const surface = Color(0xFF0C1626);
  static const raised = Color(0xFF13203A);
  static const border = Color(0xFF203146);
  static const borderStrong = Color(0xFF2E4562);
  static const cyan = Color(0xFF00E7F0);
  static const ink = Color(0xFF02141A); // text on filled cyan
  static const text = Color(0xFFE6F1FF);
  static const muted = Color(0xFF8DA2BD);
  static const faint = Color(0xFF5A6E88);
  static const green = Color(0xFF2EE6A6);
  static const amber = Color(0xFFFFC14D);
  static const rose = Color(0xFFFF5C7A);
  static const radius = 10.0;

  static TextStyle display(double size, {FontWeight weight = FontWeight.w600, Color color = text}) =>
      GoogleFonts.spaceGrotesk(fontSize: size, fontWeight: weight, color: color, height: 1.15);
  static TextStyle mono(double size, {Color color = text}) => GoogleFonts.ibmPlexMono(fontSize: size, color: color);

  static ThemeData theme() {
    final base = ThemeData(useMaterial3: true, brightness: Brightness.dark);
    final textTheme = GoogleFonts.interTextTheme(base.textTheme).apply(bodyColor: text, displayColor: text);
    OutlineInputBorder ob(Color c, [double w = 1]) => OutlineInputBorder(borderRadius: BorderRadius.circular(radius), borderSide: BorderSide(color: c, width: w));
    return base.copyWith(
      scaffoldBackgroundColor: bg,
      colorScheme: const ColorScheme.dark(primary: cyan, onPrimary: ink, secondary: cyan, surface: surface, onSurface: text, error: rose, outline: border),
      textTheme: textTheme.copyWith(
        headlineMedium: display(26),
        headlineSmall: display(22),
        titleLarge: display(19),
        titleMedium: display(16, weight: FontWeight.w600),
      ),
      appBarTheme: AppBarTheme(backgroundColor: bg, foregroundColor: text, elevation: 0, scrolledUnderElevation: 0, centerTitle: false, titleTextStyle: display(18)),
      dividerColor: border,
      dividerTheme: const DividerThemeData(color: border, space: 1),
      inputDecorationTheme: InputDecorationTheme(
        filled: true,
        fillColor: bg,
        contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 14),
        border: ob(borderStrong),
        enabledBorder: ob(borderStrong),
        focusedBorder: ob(cyan, 1.5),
        errorBorder: ob(rose),
        focusedErrorBorder: ob(rose, 1.5),
        labelStyle: const TextStyle(color: muted),
        hintStyle: const TextStyle(color: faint),
        helperStyle: const TextStyle(color: muted, fontSize: 12),
        errorStyle: const TextStyle(color: rose, fontSize: 12),
        errorMaxLines: 3,
        helperMaxLines: 3,
      ),
      filledButtonTheme: FilledButtonThemeData(
        style: FilledButton.styleFrom(
          backgroundColor: cyan,
          foregroundColor: ink,
          disabledBackgroundColor: cyan.withValues(alpha: 0.3),
          disabledForegroundColor: ink.withValues(alpha: 0.7),
          minimumSize: const Size.fromHeight(50),
          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(radius)),
          textStyle: display(16),
        ),
      ),
      outlinedButtonTheme: OutlinedButtonThemeData(
        style: OutlinedButton.styleFrom(
          foregroundColor: text,
          side: const BorderSide(color: borderStrong),
          minimumSize: const Size.fromHeight(48),
          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(radius)),
          textStyle: display(15, weight: FontWeight.w500),
        ),
      ),
      textButtonTheme: TextButtonThemeData(style: TextButton.styleFrom(foregroundColor: cyan)),
      checkboxTheme: CheckboxThemeData(
        fillColor: WidgetStateProperty.resolveWith((s) => s.contains(WidgetState.selected) ? cyan : Colors.transparent),
        checkColor: const WidgetStatePropertyAll(ink),
        side: const BorderSide(color: borderStrong, width: 1.5),
      ),
      navigationBarTheme: NavigationBarThemeData(
        backgroundColor: surface,
        indicatorColor: cyan.withValues(alpha: 0.14),
        height: 68,
        labelTextStyle: WidgetStateProperty.resolveWith((s) => TextStyle(fontSize: 12, fontWeight: FontWeight.w500, color: s.contains(WidgetState.selected) ? cyan : muted)),
        iconTheme: WidgetStateProperty.resolveWith((s) => IconThemeData(color: s.contains(WidgetState.selected) ? cyan : muted)),
      ),
      snackBarTheme: SnackBarThemeData(backgroundColor: raised, contentTextStyle: const TextStyle(color: text), behavior: SnackBarBehavior.floating, shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(radius))),
      bottomSheetTheme: const BottomSheetThemeData(backgroundColor: surface, showDragHandle: true),
      dialogTheme: DialogThemeData(backgroundColor: surface, shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14))),
      popupMenuTheme: PopupMenuThemeData(color: raised, shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(radius), side: const BorderSide(color: border))),
    );
  }
}
