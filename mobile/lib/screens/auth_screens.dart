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

/// Shared layout for sign-in, sign-up and password reset: content centred on the screen,
/// still scrollable when the keyboard is up or the text is large.
class AuthShell extends StatelessWidget {
  const AuthShell({super.key, required this.title, required this.subtitle, required this.children, this.footer, this.step});
  final String title;
  final String subtitle;
  final List<Widget> children;
  final Widget? footer;
  final String? step;

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(backgroundColor: Colors.transparent, elevation: 0, scrolledUnderElevation: 0),
      extendBodyBehindAppBar: true,
      body: Stack(children: [
        // A soft glow behind the logo.
        Positioned(
          top: -120,
          left: 0,
          right: 0,
          child: IgnorePointer(
            child: Container(
              height: 360,
              decoration: BoxDecoration(gradient: RadialGradient(colors: [Ee.cyan.withValues(alpha: 0.14), Ee.cyan.withValues(alpha: 0)])),
            ),
          ),
        ),
        SafeArea(
          child: LayoutBuilder(
            builder: (context, c) => SingleChildScrollView(
              keyboardDismissBehavior: ScrollViewKeyboardDismissBehavior.onDrag,
              padding: const EdgeInsets.fromLTRB(20, 12, 20, 20),
              child: ConstrainedBox(
                constraints: BoxConstraints(minHeight: c.maxHeight - 32),
                child: Center(
                  child: ConstrainedBox(
                    constraints: const BoxConstraints(maxWidth: 440),
                    child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                      const Center(child: BrandMark(size: 40)),
                      const SizedBox(height: 22),
                      if (step != null) ...[
                        Text(step!.toUpperCase(), textAlign: TextAlign.center, style: const TextStyle(color: Ee.cyan, fontSize: 11.5, letterSpacing: 1.6, fontWeight: FontWeight.w600)),
                        const SizedBox(height: 6),
                      ],
                      Text(title, textAlign: TextAlign.center, style: Ee.display(26)),
                      const SizedBox(height: 6),
                      Text(subtitle, textAlign: TextAlign.center, style: const TextStyle(color: Ee.muted, fontSize: 14.5)),
                      const SizedBox(height: 22),
                      EeCard(padding: const EdgeInsets.all(18), child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: children)),
                      if (footer != null) ...[const SizedBox(height: 18), footer!],
                    ]),
                  ),
                ),
              ),
            ),
          ),
        ),
      ]),
    );
  }
}

/// "New to EagleEye? Create account" style link row.
class _SwitchLink extends StatelessWidget {
  const _SwitchLink({required this.text, required this.action, required this.onTap});
  final String text, action;
  final VoidCallback onTap;
  @override
  Widget build(BuildContext context) => Wrap(alignment: WrapAlignment.center, crossAxisAlignment: WrapCrossAlignment.center, children: [
        Text(text, style: const TextStyle(color: Ee.muted)),
        TextButton(onPressed: onTap, child: Text(action)),
      ]);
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

  @override
  void dispose() {
    _id.dispose();
    _pw.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (_id.text.trim().isEmpty || _pw.text.isEmpty) {
      setState(() => _error = 'Enter your email or mobile number and your password.');
      return;
    }
    FocusScope.of(context).unfocus();
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await SessionScope.read(context).login(_id.text.trim(), _pw.text);
      if (mounted) Navigator.of(context).popUntil((r) => r.isFirst);
    } catch (e) {
      setState(() => _error = errorText(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return AuthShell(
      title: 'Welcome back',
      subtitle: 'Sign in to run checks and manage your wallet.',
      footer: _SwitchLink(
        text: 'New to EagleEye?',
        action: 'Create account',
        onTap: () => Navigator.pushReplacement(context, MaterialPageRoute(builder: (_) => const RegisterScreen())),
      ),
      children: [
        if (_error != null) ...[Notice(message: _error!), const SizedBox(height: 14)],
        AutofillGroup(
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            TextField(
              controller: _id,
              decoration: const InputDecoration(labelText: 'Email or mobile number', prefixIcon: Icon(Icons.alternate_email)),
              keyboardType: TextInputType.emailAddress,
              autocorrect: false,
              textInputAction: TextInputAction.next,
              autofillHints: const [AutofillHints.username],
            ),
            const SizedBox(height: 14),
            TextField(
              controller: _pw,
              obscureText: _obscure,
              textInputAction: TextInputAction.done,
              onSubmitted: (_) => _submit(),
              autofillHints: const [AutofillHints.password],
              decoration: InputDecoration(
                labelText: 'Password',
                prefixIcon: const Icon(Icons.lock_outline),
                suffixIcon: IconButton(tooltip: _obscure ? 'Show password' : 'Hide password', icon: Icon(_obscure ? Icons.visibility_outlined : Icons.visibility_off_outlined), onPressed: () => setState(() => _obscure = !_obscure)),
              ),
            ),
          ]),
        ),
        Align(alignment: Alignment.centerRight, child: TextButton(onPressed: () => Navigator.push(context, MaterialPageRoute(builder: (_) => ForgotPasswordScreen(initial: _id.text.trim()))), child: const Text('Forgot password?'))),
        const SizedBox(height: 4),
        BusyButton(label: 'Sign in', busy: _busy, onPressed: _submit),
      ],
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
  void dispose() {
    for (final c in [_name, _email, _mobile, _pw]) {
      c.dispose();
    }
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context).settings;
    final closed = s != null && !s.registrationsOpen;
    return AuthShell(
      step: 'Step 1 of 4',
      title: 'Create your account',
      subtitle: 'Takes about 3 minutes. Keep your ID handy.',
      footer: _SwitchLink(
        text: 'Already have an account?',
        action: 'Sign in',
        onTap: () => Navigator.pushReplacement(context, MaterialPageRoute(builder: (_) => const LoginScreen())),
      ),
      children: [
        if (closed) ...[const Notice(tone: Tone.amber, title: 'Sign-ups are paused', message: 'New accounts cannot be created right now. Please try again later.'), const SizedBox(height: 14)],
        if (_error != null) ...[Notice(message: _error!), const SizedBox(height: 14)],
        AutofillGroup(
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            TextField(controller: _name, textInputAction: TextInputAction.next, decoration: InputDecoration(labelText: 'Full name (as on your ID)', prefixIcon: const Icon(Icons.person_outline), errorText: _fields['name']), textCapitalization: TextCapitalization.words, autofillHints: const [AutofillHints.name]),
            const SizedBox(height: 14),
            TextField(controller: _email, textInputAction: TextInputAction.next, decoration: InputDecoration(labelText: 'Email', prefixIcon: const Icon(Icons.mail_outline), errorText: _fields['email']), keyboardType: TextInputType.emailAddress, autocorrect: false, autofillHints: const [AutofillHints.email]),
            const SizedBox(height: 14),
            TextField(controller: _mobile, textInputAction: TextInputAction.next, decoration: InputDecoration(labelText: 'Mobile number', prefixIcon: const Icon(Icons.phone_iphone), prefixText: '+91 ', errorText: _fields['mobile']), keyboardType: TextInputType.phone, autofillHints: const [AutofillHints.telephoneNumberNational]),
            const SizedBox(height: 14),
            TextField(
              controller: _pw,
              obscureText: _obscure,
              textInputAction: TextInputAction.done,
              autofillHints: const [AutofillHints.newPassword],
              onChanged: (_) => setState(() {}),
              decoration: InputDecoration(
                labelText: 'Password',
                prefixIcon: const Icon(Icons.lock_outline),
                errorText: _fields['password'],
                suffixIcon: IconButton(tooltip: _obscure ? 'Show password' : 'Hide password', icon: Icon(_obscure ? Icons.visibility_outlined : Icons.visibility_off_outlined), onPressed: () => setState(() => _obscure = !_obscure)),
              ),
            ),
            const SizedBox(height: 8),
            _PasswordRules(password: _pw.text),
          ]),
        ),
        const SizedBox(height: 8),
        CheckboxListTile(
          value: _accept,
          onChanged: (v) => setState(() => _accept = v ?? false),
          controlAffinity: ListTileControlAffinity.leading,
          contentPadding: EdgeInsets.zero,
          visualDensity: VisualDensity.compact,
          title: const Text('I accept the Terms of Use and Privacy Policy.', style: TextStyle(fontSize: 14)),
          subtitle: _fields['terms'] != null ? Text(_fields['terms']!, style: const TextStyle(color: Ee.rose, fontSize: 12)) : null,
        ),
        if (s != null)
          Wrap(alignment: WrapAlignment.center, spacing: 4, children: [
            TextButton(onPressed: () => launchUrl(Uri.parse(s.termsUrl)), child: const Text('Read terms')),
            TextButton(onPressed: () => launchUrl(Uri.parse(s.privacyUrl)), child: const Text('Read privacy policy')),
          ]),
        const SizedBox(height: 8),
        BusyButton(label: 'Create account', busy: _busy, onPressed: closed ? null : _submit),
        const SizedBox(height: 12),
        const Text('Next: verify your email and mobile, upload your ID proof and tell us how you will use EagleEye. Our team reviews every account.', textAlign: TextAlign.center, style: TextStyle(color: Ee.muted, fontSize: 12.5)),
      ],
    );
  }
}

/// Live checklist for the password rules.
class _PasswordRules extends StatelessWidget {
  const _PasswordRules({required this.password});
  final String password;
  @override
  Widget build(BuildContext context) {
    Widget rule(bool ok, String text) => Padding(
          padding: const EdgeInsets.only(right: 12),
          child: Row(mainAxisSize: MainAxisSize.min, children: [
            Icon(ok ? Icons.check_circle : Icons.radio_button_unchecked, size: 15, color: ok ? Ee.green : Ee.faint),
            const SizedBox(width: 4),
            Text(text, style: TextStyle(fontSize: 12.5, color: ok ? Ee.text : Ee.muted)),
          ]),
        );
    return Wrap(runSpacing: 4, children: [
      rule(password.length >= 8, '8+ characters'),
      rule(RegExp(r'[A-Za-z]').hasMatch(password), 'a letter'),
      rule(RegExp(r'\d').hasMatch(password), 'a number'),
    ]);
  }
}

class ForgotPasswordScreen extends StatefulWidget {
  const ForgotPasswordScreen({super.key, this.initial = ''});
  final String initial;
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

  bool _obscure = true;

  @override
  void initState() {
    super.initState();
    _id.text = widget.initial;
  }

  @override
  void dispose() {
    for (final c in [_id, _code, _pw]) {
      c.dispose();
    }
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final api = SessionScope.read(context).api;
    return AuthShell(
      title: _sent ? 'Check your messages' : 'Reset your password',
      subtitle: _sent ? 'Enter the code we sent and choose a new password.' : 'We will send a code to your email or mobile.',
      footer: _SwitchLink(text: 'Remembered it?', action: 'Back to sign in', onTap: () => Navigator.pop(context)),
      children: [
        if (_error != null) ...[Notice(message: _error!), const SizedBox(height: 14)],
        if (_info != null) ...[Notice(message: _info!, tone: Tone.cyan), const SizedBox(height: 14)],
        TextField(controller: _id, enabled: !_sent, decoration: const InputDecoration(labelText: 'Email or mobile number', prefixIcon: Icon(Icons.alternate_email)), keyboardType: TextInputType.emailAddress, autocorrect: false),
        const SizedBox(height: 14),
        if (!_sent)
          BusyButton(
            label: 'Send reset code',
            busy: _busy,
            onPressed: () {
              if (_id.text.trim().isEmpty) {
                setState(() => _error = 'Enter your email or mobile number.');
                return;
              }
              _run(() async {
                await api.post('/auth/password/forgot', {'identifier': _id.text.trim()});
                setState(() {
                  _sent = true;
                  _info = 'If an account matches, we sent a code.';
                });
              });
            },
          )
        else ...[
          TextField(controller: _code, decoration: const InputDecoration(labelText: 'Code', prefixIcon: Icon(Icons.pin_outlined)), keyboardType: TextInputType.number, autofillHints: const [AutofillHints.oneTimeCode], style: Ee.mono(18)),
          const SizedBox(height: 14),
          TextField(
            controller: _pw,
            obscureText: _obscure,
            onChanged: (_) => setState(() {}),
            autofillHints: const [AutofillHints.newPassword],
            decoration: InputDecoration(
              labelText: 'New password',
              prefixIcon: const Icon(Icons.lock_outline),
              suffixIcon: IconButton(tooltip: _obscure ? 'Show password' : 'Hide password', icon: Icon(_obscure ? Icons.visibility_outlined : Icons.visibility_off_outlined), onPressed: () => setState(() => _obscure = !_obscure)),
            ),
          ),
          const SizedBox(height: 8),
          _PasswordRules(password: _pw.text),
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
          TextButton(onPressed: _busy ? null : () => setState(() { _sent = false; _info = null; }), child: const Text('Use a different email or mobile')),
        ],
      ],
    );
  }
}
