import 'package:material_ui/material_ui.dart';

import 'api/api_client.dart';
import 'config.dart';
import 'screens/auth_screens.dart';
import 'screens/main_screens.dart';
import 'screens/onboarding_screen.dart';
import 'state/session.dart';
import 'theme.dart';
import 'widgets/common.dart';

void main() {
  WidgetsFlutterBinding.ensureInitialized();
  final session = Session(ApiClient())..boot();
  runApp(SessionScope(session: session, child: const EagleEyeApp()));
}

class EagleEyeApp extends StatelessWidget {
  const EagleEyeApp({super.key});
  @override
  Widget build(BuildContext context) => MaterialApp(
    title: AppConfig.appName,
    debugShowCheckedModeBanner: false,
    theme: Ee.theme(),
    darkTheme: Ee.theme(),
    themeMode: ThemeMode.dark,
    home: const Root(),
  );
}

/// Chooses the first screen from the session: signed out, onboarding, awaiting review, or the app.
class Root extends StatelessWidget {
  const Root({super.key});
  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    if (s.booting) return const Scaffold(body: Center(child: BrandMark()));
    if (s.settings == null) {
      return Scaffold(
        body: SafeArea(
          child: Center(
            child: ErrorRetry(
              message: _bootMessage(s.bootError),
              onRetry: s.boot,
            ),
          ),
        ),
      );
    }
    final user = s.user;
    if (user == null) return const WelcomeScreen();
    return switch (user.status) {
      'approved' => const HomeShell(),
      'incomplete' || 'more_info_required' => const OnboardingScreen(),
      _ => const StatusScreen(),
    };
  }
}

/// Development builds (plain HTTP) also show which server the app tried, to make a wrong API_BASE_URL obvious.
String _bootMessage(String? error) {
  final message = error ?? 'Could not reach EagleEye.';
  return AppConfig.apiBaseUrl.startsWith('http://')
      ? '$message\n\nServer: ${AppConfig.apiBaseUrl}'
      : message;
}
