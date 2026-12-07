import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../api/api_client.dart';
import '../state/session.dart';
import '../theme.dart';
import '../widgets/common.dart';
import '../widgets/hero_art.dart';

class BrandMark extends StatelessWidget {
  const BrandMark({super.key, this.size = 44});
  final double size;
  @override
  Widget build(BuildContext context) => Row(mainAxisSize: MainAxisSize.min, children: [
        Container(
          width: size,
          height: size,
          decoration: BoxDecoration(color: Ee.surface, borderRadius: BorderRadius.circular(10), border: Border.all(color: Ee.cyan.withValues(alpha: 0.5))),
          child: Icon(Icons.visibility_outlined, color: Ee.cyan, size: size * 0.55),
        ),
        const SizedBox(width: 10),
        Text.rich(TextSpan(children: [
          TextSpan(text: 'EAGLE', style: Ee.display(size * 0.42, weight: FontWeight.w700)),
          TextSpan(text: 'EYE', style: Ee.display(size * 0.42, weight: FontWeight.w700, color: Ee.cyan)),
        ])),
      ]);
}

class WelcomeScreen extends StatelessWidget {
  const WelcomeScreen({super.key});
  @override
  Widget build(BuildContext context) {
    return Scaffold(
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            const SizedBox(height: 16),
            const Align(alignment: Alignment.centerLeft, child: BrandMark()),
            const Expanded(child: Padding(padding: EdgeInsets.symmetric(vertical: 28, horizontal: 12), child: HeroArt())),
            Text('OSINT checks on people, businesses and vehicles in seconds.', style: Ee.display(28)),
            const SizedBox(height: 10),
            const Text('Prepaid checks. You are charged only for a completed result: Found or Not found.', style: TextStyle(color: Ee.muted, fontSize: 15)),
            const SizedBox(height: 32),
            FilledButton(onPressed: () => Navigator.push(context, MaterialPageRoute(builder: (_) => const RegisterScreen())), child: const Text('Create account')),
            const SizedBox(height: 12),
            OutlinedButton(onPressed: () => Navigator.push(context, MaterialPageRoute(builder: (_) => const LoginScreen())), child: const Text('Sign in')),
            const SizedBox(height: 16),
          ]),
        ),
      ),
    );
  }
}

class LoginScreen extends StatefulWidget {
  const LoginScreen({super.key});
  @override
  State<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends State<LoginScreen> {
  final _id = TextEditingController();
  final _pw = TextEditingController();
  bool _busy = false, _obscure = true;
  String? _error;

  Future<void> _submit() async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await SessionScope.read(context).login(_id.text, _pw.text);
      if (mounted) Navigator.of(context).popUntil((r) => r.isFirst);
    } catch (e) {
      setState(() => _error = errorText(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('Sign in')),
      body: SafeArea(
        child: ListView(padding: const EdgeInsets.all(20), children: [
          if (_error != null) ...[Notice(message: _error!), const SizedBox(height: 16)],
          TextField(controller: _id, decoration: const InputDecoration(labelText: 'Email or mobile number'), keyboardType: TextInputType.emailAddress, autocorrect: false, textInputAction: TextInputAction.next, autofillHints: const [AutofillHints.username]),
          const SizedBox(height: 14),
          TextField(
            controller: _pw,
            obscureText: _obscure,
            onSubmitted: (_) => _submit(),
            autofillHints: const [AutofillHints.password],
            decoration: InputDecoration(labelText: 'Password', suffixIcon: IconButton(tooltip: _obscure ? 'Show password' : 'Hide password', icon: Icon(_obscure ? Icons.visibility_outlined : Icons.visibility_off_outlined), onPressed: () => setState(() => _obscure = !_obscure))),
          ),
          Align(alignment: Alignment.centerRight, child: TextButton(onPressed: () => Navigator.push(context, MaterialPageRoute(builder: (_) => const ForgotPasswordScreen())), child: const Text('Forgot password?'))),
          const SizedBox(height: 8),
          BusyButton(label: 'Sign in', busy: _busy, onPressed: _submit),
        ]),
      ),
    );
  }
}

class RegisterScreen extends StatefulWidget {
  const RegisterScreen({super.key});
  @override
  State<RegisterScreen> createState() => _RegisterScreenState();
}

class _RegisterScreenState extends State<RegisterScreen> {
  final _name = TextEditingController(), _email = TextEditingController(), _mobile = TextEditingController(), _pw = TextEditingController();
  bool _accept = false, _busy = false, _obscure = true;
  String? _error;
  Map<String, String> _fields = {};

  Future<void> _submit() async {
    final local = <String, String>{};
    if (_name.text.trim().length < 2) local['name'] = 'Enter your full name.';
    if (!RegExp(r'^[^@\s]+@[^@\s]+\.[^@\s]+$').hasMatch(_email.text.trim())) local['email'] = 'Enter a valid email address.';
    if (!RegExp(r'^(\+91)?[6-9][0-9]{9}$').hasMatch(_mobile.text.replaceAll(RegExp(r'[\s-]'), ''))) local['mobile'] = 'Enter a 10-digit Indian mobile number.';
    if (_pw.text.length < 8 || !RegExp(r'[A-Za-z]').hasMatch(_pw.text) || !RegExp(r'\d').hasMatch(_pw.text)) local['password'] = 'Use at least 8 characters with letters and numbers.';
    if (!_accept) local['terms'] = 'Accept the terms and privacy policy to continue.';
    setState(() {
      _fields = local;
      _error = null;
    });
    if (local.isNotEmpty) return;
    setState(() => _busy = true);
    try {
      final mobile = _mobile.text.replaceAll(RegExp(r'[\s-]'), '');
      await SessionScope.read(context).register(name: _name.text, email: _email.text, mobile: mobile.startsWith('+') ? mobile : '+91$mobile', password: _pw.text);
      if (mounted) Navigator.of(context).popUntil((r) => r.isFirst);
    } on ApiException catch (e) {
      setState(() {
        _error = e.message;
        _fields = e.fields;
      });
    } catch (e) {
      setState(() => _error = errorText(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context).settings;
    return Scaffold(
      appBar: AppBar(title: const Text('Create account')),
      body: SafeArea(
        child: ListView(padding: const EdgeInsets.all(20), children: [
          const Text('Step 1 of 5 · Account details', style: TextStyle(color: Ee.muted)),
          const SizedBox(height: 16),
          if (_error != null) ...[Notice(message: _error!), const SizedBox(height: 16)],
          TextField(controller: _name, decoration: InputDecoration(labelText: 'Full name (as on your ID)', errorText: _fields['name']), textCapitalization: TextCapitalization.words, autofillHints: const [AutofillHints.name]),
          const SizedBox(height: 14),
          TextField(controller: _email, decoration: InputDecoration(labelText: 'Email', errorText: _fields['email']), keyboardType: TextInputType.emailAddress, autocorrect: false, autofillHints: const [AutofillHints.email]),
          const SizedBox(height: 14),
          TextField(controller: _mobile, decoration: InputDecoration(labelText: 'Mobile number', prefixText: '+91 ', errorText: _fields['mobile']), keyboardType: TextInputType.phone, autofillHints: const [AutofillHints.telephoneNumberNational]),
          const SizedBox(height: 14),
          TextField(
            controller: _pw,
            obscureText: _obscure,
            autofillHints: const [AutofillHints.newPassword],
            decoration: InputDecoration(labelText: 'Password', helperText: 'At least 8 characters, with letters and numbers', errorText: _fields['password'], suffixIcon: IconButton(tooltip: 'Show password', icon: Icon(_obscure ? Icons.visibility_outlined : Icons.visibility_off_outlined), onPressed: () => setState(() => _obscure = !_obscure))),
          ),
          const SizedBox(height: 10),
          CheckboxListTile(
            value: _accept,
            onChanged: (v) => setState(() => _accept = v ?? false),
            controlAffinity: ListTileControlAffinity.leading,
            contentPadding: EdgeInsets.zero,
            title: const Text('I accept the Terms of Use and Privacy Policy.', style: TextStyle(fontSize: 14)),
            subtitle: _fields['terms'] != null ? Text(_fields['terms']!, style: const TextStyle(color: Ee.rose, fontSize: 12)) : null,
          ),
          Wrap(spacing: 8, children: [
            if (s != null) TextButton(onPressed: () => launchUrl(Uri.parse(s.termsUrl)), child: const Text('Read terms')),
            if (s != null) TextButton(onPressed: () => launchUrl(Uri.parse(s.privacyUrl)), child: const Text('Read privacy policy')),
          ]),
          const SizedBox(height: 12),
          BusyButton(label: 'Create account', busy: _busy, onPressed: _submit),
          const SizedBox(height: 10),
          const Text('Next you will verify your email and mobile, add an ID and tell us how you will use EagleEye. Accounts are reviewed before checks can be run.', style: TextStyle(color: Ee.muted, fontSize: 12.5)),
        ]),
      ),
    );
  }
}

class ForgotPasswordScreen extends StatefulWidget {
  const ForgotPasswordScreen({super.key});
  @override
  State<ForgotPasswordScreen> createState() => _ForgotPasswordScreenState();
}

class _ForgotPasswordScreenState extends State<ForgotPasswordScreen> {
  final _id = TextEditingController(), _code = TextEditingController(), _pw = TextEditingController();
  bool _sent = false, _busy = false;
  String? _error, _info;

  Future<void> _run(Future<void> Function() f) async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await f();
    } catch (e) {
      setState(() => _error = errorText(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final api = SessionScope.read(context).api;
    return Scaffold(
      appBar: AppBar(title: const Text('Reset password')),
      body: SafeArea(
        child: ListView(padding: const EdgeInsets.all(20), children: [
          if (_error != null) ...[Notice(message: _error!), const SizedBox(height: 16)],
          if (_info != null) ...[Notice(message: _info!, tone: Tone.cyan), const SizedBox(height: 16)],
          TextField(controller: _id, enabled: !_sent, decoration: const InputDecoration(labelText: 'Email or mobile number'), keyboardType: TextInputType.emailAddress, autocorrect: false),
          const SizedBox(height: 14),
          if (!_sent)
            BusyButton(
              label: 'Send reset code',
              busy: _busy,
              onPressed: () => _run(() async {
                await api.post('/auth/password/forgot', {'identifier': _id.text.trim()});
                setState(() {
                  _sent = true;
                  _info = 'If an account matches, we sent a code. Enter it below with your new password.';
                });
              }),
            )
          else ...[
            TextField(controller: _code, decoration: const InputDecoration(labelText: 'Code'), keyboardType: TextInputType.number, style: Ee.mono(18)),
            const SizedBox(height: 14),
            TextField(controller: _pw, obscureText: true, decoration: const InputDecoration(labelText: 'New password', helperText: 'At least 8 characters, with letters and numbers')),
            const SizedBox(height: 16),
            BusyButton(
              label: 'Set new password',
              busy: _busy,
              onPressed: () => _run(() async {
                final nav = Navigator.of(context);
                final messenger = ScaffoldMessenger.of(context);
                await api.post('/auth/password/reset', {'identifier': _id.text.trim(), 'code': _code.text.trim(), 'password': _pw.text});
                messenger.showSnackBar(const SnackBar(content: Text('Password updated. Sign in with your new password.')));
                nav.pop();
              }),
            ),
          ],
        ]),
      ),
    );
  }
}
