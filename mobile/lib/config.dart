/// Build-time configuration. Override with --dart-define, for example:
///   flutter run --dart-define=API_BASE_URL=https://staging.example.com/api/v1
class AppConfig {
  /// 10.0.2.2 is the host machine from the Android emulator; use localhost for the iOS simulator.
  static const apiBaseUrl = String.fromEnvironment('API_BASE_URL', defaultValue: 'http://10.0.2.2:8000/api/v1');

  /// Native Razorpay checkout is off by default: recharges open the web portal.
  static const nativeCheckout = bool.fromEnvironment('NATIVE_CHECKOUT', defaultValue: false);

  static const appName = 'EagleEye';
}
