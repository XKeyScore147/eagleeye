import 'package:material_ui/material_ui.dart';

import '../api/api_client.dart';
import '../api/models.dart';

/// Holds the signed-in user and app settings. Screens rebuild when it notifies.
class Session extends ChangeNotifier {
  Session(this.api) {
    api.onUnauthenticated = () {
      api.setToken(null);
      user = null;
      notifyListeners();
    };
  }

  final ApiClient api;
  User? user;
  AppSettings? settings;
  bool booting = true;
  String? bootError;

  Future<void> boot() async {
    booting = true;
    bootError = null;
    notifyListeners();
    try {
      await api.loadToken();
      settings = AppSettings(await api.get('/config'));
      if (api.hasToken) await refreshUser();
    } on ApiException catch (e) {
      if (!e.isUnauthenticated) bootError = e.message;
    } finally {
      booting = false;
      notifyListeners();
    }
  }

  Future<void> refreshUser() async {
    final res = await api.get('/me');
    user = User(Map<String, dynamic>.from(res['user'] as Map));
    notifyListeners();
  }

  void setUser(Map<String, dynamic> json) {
    user = User(json);
    notifyListeners();
  }

  Future<void> _signedIn(Map<String, dynamic> res) async {
    await api.setToken(res['token'] as String);
    setUser(Map<String, dynamic>.from(res['user'] as Map));
  }

  Future<void> login(String identifier, String password) async =>
      _signedIn(await api.post('/auth/login', {'identifier': identifier.trim(), 'password': password, 'device_name': 'app:mobile'}));

  Future<void> register({required String name, required String email, required String mobile, required String password}) async {
    final s = settings!;
    await _signedIn(await api.post('/auth/register', {
      'name': name.trim(),
      'email': email.trim(),
      'mobile': mobile.trim(),
      'password': password,
      'accept_terms': true,
      'terms_version': s.termsVersion,
      'privacy_version': s.privacyVersion,
      'device_name': 'app:mobile',
    }));
  }

  Future<void> logout() async {
    try {
      await api.post('/auth/logout');
    } catch (_) {}
    await api.setToken(null);
    user = null;
    notifyListeners();
  }
}

/// Makes the [Session] available to the widget tree.
class SessionScope extends InheritedNotifier<Session> {
  const SessionScope({super.key, required Session session, required super.child}) : super(notifier: session);
  static Session of(BuildContext context) => context.dependOnInheritedWidgetOfExactType<SessionScope>()!.notifier!;
  static Session read(BuildContext context) => context.getInheritedWidgetOfExactType<SessionScope>()!.notifier!;
}
