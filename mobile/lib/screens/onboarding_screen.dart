import 'dart:async';
import 'dart:io';

import 'package:file_picker/file_picker.dart';
import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../api/api_client.dart';
import '../api/models.dart';
import '../state/session.dart';
import '../theme.dart';
import '../widgets/common.dart';
import 'account_screen.dart';

/// Steps 2–4 of signup. Data lives on the server; the current step is remembered on the device
/// so the user returns to where they left off.
class OnboardingScreen extends StatefulWidget {
  const OnboardingScreen({super.key});
  @override
  State<OnboardingScreen> createState() => _OnboardingScreenState();
}

class _OnboardingScreenState extends State<OnboardingScreen> {
  static const _steps = ['Verify contacts', 'ID proof', 'Intended use'];
  int _step = 0;
  Application? _app;
  String? _error;
  bool _loading = true;

  String get _prefKey => 'signup_step_${SessionScope.read(context).user?.id}';

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load(restoreStep: true));
  }

  Future<void> _load({bool restoreStep = false}) async {
    final session = SessionScope.read(context);
    try {
      final app = Application(await session.api.get('/me/application'));
      var step = _step;
      if (restoreStep) {
        final prefs = await SharedPreferences.getInstance();
        step = prefs.getInt(_prefKey) ?? 0;
        if (app.status == 'more_info_required') step = _firstRequestedStep(app) ?? step;
      }
      setState(() {
        _app = app;
        _step = step.clamp(0, _steps.length - 1);
        _error = null;
        _loading = false;
      });
    } catch (e) {
      setState(() {
        _error = errorText(e);
        _loading = false;
      });
    }
  }

  int? _firstRequestedStep(Application app) {
    const map = {'email': 0, 'mobile': 0, 'id_type': 1, 'id_number': 1, 'document': 1, 'intended_use': 2};
    final steps = app.requestedFields.map((f) => map[f]).whereType<int>().toList()..sort();
    return steps.isEmpty ? null : steps.first;
  }

  Future<void> _go(int step) async {
    (await SharedPreferences.getInstance()).setInt(_prefKey, step);
    setState(() => _step = step);
    _load();
  }

  @override
  Widget build(BuildContext context) {
    final session = SessionScope.of(context);
    final app = _app;
    return Scaffold(
      appBar: AppBar(
        title: Text(app?.status == 'more_info_required' ? 'Update your application' : 'Finish signing up'),
        actions: [
          PopupMenuButton<String>(
            tooltip: 'Account',
            icon: const Icon(Icons.account_circle_outlined),
            onSelected: (v) => v == 'logout' ? session.logout() : Navigator.push(context, MaterialPageRoute(builder: (_) => const AccountScreen())),
            itemBuilder: (_) => const [PopupMenuItem(value: 'account', child: Text('Account & legal')), PopupMenuItem(value: 'logout', child: Text('Sign out'))],
          ),
        ],
      ),
      body: SafeArea(
        child: _loading
            ? const Center(child: CircularProgressIndicator())
            : app == null
                ? ErrorRetry(message: _error ?? 'Could not load your application.', onRetry: _load)
                : RefreshIndicator(
                    onRefresh: _load,
                    child: ListView(padding: const EdgeInsets.all(20), children: [
                      _Progress(step: _step, steps: _steps, onTap: _go),
                      const SizedBox(height: 16),
                      if (app.status == 'more_info_required') ...[
                        Notice(tone: Tone.amber, title: 'More information required', message: app.reviewerMessage ?? 'Our team needs a few changes before approving your account.'),
                        const SizedBox(height: 16),
                      ],
                      switch (_step) {
                        0 => _ContactsStep(app: app, onDone: () => _go(1), onChanged: _load),
                        1 => _IdProofStep(app: app, onDone: () => _go(2), onChanged: _load),
                        _ => _UseStep(app: app, onEdit: _go, onChanged: _load),
                      },
                    ]),
                  ),
      ),
    );
  }
}

class _Progress extends StatelessWidget {
  const _Progress({required this.step, required this.steps, required this.onTap});
  final int step;
  final List<String> steps;
  final ValueChanged<int> onTap;
  @override
  Widget build(BuildContext context) => Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Text('Step ${step + 2} of ${steps.length + 1} · ${steps[step]}', style: const TextStyle(color: Ee.muted)),
        const SizedBox(height: 8),
        Row(children: [
          for (var i = 0; i < steps.length; i++)
            Expanded(
              child: Semantics(
                button: true,
                label: 'Go to ${steps[i]}',
                child: GestureDetector(
                  onTap: () => onTap(i),
                  child: Container(height: 5, margin: const EdgeInsets.only(right: 4), decoration: BoxDecoration(color: i <= step ? Ee.cyan : Ee.border, borderRadius: BorderRadius.circular(3))),
                ),
              ),
            ),
        ]),
      ]);
}

/* ───────── Step 2: email + SMS verification, two separate cards ───────── */
class _ContactsStep extends StatefulWidget {
  const _ContactsStep({required this.app, required this.onDone, required this.onChanged});
  final Application app;
  final VoidCallback onDone;
  final Future<void> Function() onChanged;
  @override
  State<_ContactsStep> createState() => _ContactsStepState();
}

class _ContactsStepState extends State<_ContactsStep> {
  Map<String, ContactState>? _status;

  @override
  void initState() {
    super.initState();
    _refresh();
  }

  Future<void> _refresh() async {
    final res = await SessionScope.read(context).api.get('/auth/otp/status');
    if (!mounted) return;
    setState(() => _status = {for (final c in ['email', 'sms']) c: ContactState(Map<String, dynamic>.from(res[c] as Map))});
  }

  @override
  Widget build(BuildContext context) {
    final s = _status;
    if (s == null) return const Padding(padding: EdgeInsets.all(40), child: Center(child: CircularProgressIndicator()));
    final both = s['email']!.verified && s['sms']!.verified;
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      const Text('Verify your email and mobile separately. Each gets its own code.', style: TextStyle(color: Ee.muted)),
      const SizedBox(height: 16),
      OtpCard(channel: 'email', state: s['email']!, onVerified: () async {
        final session = SessionScope.read(context);
        await _refresh();
        await session.refreshUser();
      }, onChanged: _refresh),
      const SizedBox(height: 14),
      OtpCard(channel: 'sms', state: s['sms']!, onVerified: () async {
        final session = SessionScope.read(context);
        await _refresh();
        await session.refreshUser();
      }, onChanged: _refresh),
      const SizedBox(height: 20),
      FilledButton(onPressed: both ? widget.onDone : null, child: const Text('Continue')),
      if (!both) const Padding(padding: EdgeInsets.only(top: 8), child: Text('Verify both to continue.', style: TextStyle(color: Ee.muted, fontSize: 12.5), textAlign: TextAlign.center)),
    ]);
  }
}

class OtpCard extends StatefulWidget {
  const OtpCard({super.key, required this.channel, required this.state, required this.onVerified, required this.onChanged});
  final String channel;
  final ContactState state;
  final Future<void> Function() onVerified;
  final Future<void> Function() onChanged;
  @override
  State<OtpCard> createState() => _OtpCardState();
}

class _OtpCardState extends State<OtpCard> {
  final _code = TextEditingController();
  Timer? _timer;
  int _cooldown = 0;
  bool _sent = false, _busy = false;
  String? _error;

  bool get _email => widget.channel == 'email';

  @override
  void initState() {
    super.initState();
    _sent = widget.state.codeSent;
    _startCooldown(widget.state.resendAfter);
  }

  @override
  void dispose() {
    _timer?.cancel();
    _code.dispose();
    super.dispose();
  }

  void _startCooldown(int seconds) {
    _timer?.cancel();
    setState(() => _cooldown = seconds);
    if (seconds <= 0) return;
    _timer = Timer.periodic(const Duration(seconds: 1), (t) {
      if (!mounted) return t.cancel();
      setState(() => _cooldown = (_cooldown - 1).clamp(0, 9999));
      if (_cooldown == 0) t.cancel();
    });
  }

  Future<void> _send() async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final res = await SessionScope.read(context).api.post('/auth/otp/send', {'channel': widget.channel});
      setState(() => _sent = true);
      _startCooldown((res['resend_after_seconds'] as num?)?.toInt() ?? 60);
    } on ApiException catch (e) {
      setState(() => _error = e.message);
      final retry = (e.details['retry_after_seconds'] ?? e.details['resend_after_seconds']) as num?;
      if (retry != null) _startCooldown(retry.toInt());
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _verify() async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await SessionScope.read(context).api.post('/auth/otp/verify', {'channel': widget.channel, 'code': _code.text.trim()});
      await widget.onVerified();
    } catch (e) {
      setState(() => _error = errorText(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _change() async {
    final controller = TextEditingController();
    final value = await showDialog<String>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text(_email ? 'Change email' : 'Change mobile number'),
        content: Column(mainAxisSize: MainAxisSize.min, children: [
          TextField(controller: controller, autofocus: true, keyboardType: _email ? TextInputType.emailAddress : TextInputType.phone, decoration: InputDecoration(labelText: _email ? 'New email' : 'New mobile number', prefixText: _email ? null : '+91 ')),
          const SizedBox(height: 10),
          const Text('The new address must be verified again. Any code sent to the old one stops working.', style: TextStyle(color: Ee.muted, fontSize: 12.5)),
        ]),
        actions: [TextButton(onPressed: () => Navigator.pop(ctx), child: const Text('Cancel')), TextButton(onPressed: () => Navigator.pop(ctx, controller.text.trim()), child: const Text('Save and send code'))],
      ),
    );
    if (value == null || value.isEmpty || !mounted) return;
    setState(() => _busy = true);
    try {
      final dest = _email ? value : (value.startsWith('+') ? value : '+91${value.replaceAll(RegExp(r'[\s-]'), '')}');
      final res = await SessionScope.read(context).api.post('/me/contact-change', {'channel': widget.channel, 'destination': dest});
      if (res['user'] is Map && mounted) SessionScope.read(context).setUser(Map<String, dynamic>.from(res['user'] as Map));
      _code.clear();
      setState(() => _sent = true);
      _startCooldown((res['otp']?['resend_after_seconds'] as num?)?.toInt() ?? 60);
      await widget.onChanged();
    } catch (e) {
      setState(() => _error = errorText(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final st = widget.state;
    final len = SessionScope.of(context).settings?.otpLength ?? 6;
    return EeCard(
      highlight: !st.verified,
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Row(children: [
          Icon(_email ? Icons.mail_outline : Icons.sms_outlined, color: Ee.cyan),
          const SizedBox(width: 10),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(_email ? 'Email' : 'Mobile', style: Ee.display(15)),
              Text(st.destination, style: const TextStyle(color: Ee.muted, fontSize: 13)),
            ]),
          ),
          st.verified ? const StatusBadge(label: 'Verified', tone: Tone.green) : const StatusBadge(label: 'Not verified', tone: Tone.amber, icon: Icons.pending_outlined),
        ]),
        if (!st.verified) ...[
          const SizedBox(height: 14),
          if (_error != null) ...[Notice(message: _error!), const SizedBox(height: 10)],
          if (_sent) ...[
            TextField(
              controller: _code,
              keyboardType: TextInputType.number,
              maxLength: len,
              style: Ee.mono(22),
              textAlign: TextAlign.center,
              autofillHints: const [AutofillHints.oneTimeCode],
              decoration: InputDecoration(labelText: '$len-digit code', counterText: ''),
              onSubmitted: (_) => _verify(),
            ),
            const SizedBox(height: 10),
            BusyButton(label: 'Verify ${_email ? 'email' : 'mobile'}', busy: _busy, onPressed: _verify),
          ] else
            BusyButton(label: 'Send code', busy: _busy, onPressed: _send),
          Row(children: [
            if (_sent) TextButton(onPressed: _cooldown > 0 || _busy ? null : _send, child: Text(_cooldown > 0 ? 'Resend in ${_cooldown}s' : 'Resend code')),
            const Spacer(),
            TextButton(onPressed: _busy ? null : _change, child: Text(_email ? 'Change email' : 'Change number')),
          ]),
        ],
      ]),
    );
  }
}

/* ───────── Step 3: ID proof: choose the type, upload a photo of it ───────── */
class _IdProofStep extends StatefulWidget {
  const _IdProofStep({required this.app, required this.onDone, required this.onChanged});
  final Application app;
  final VoidCallback onDone;
  final Future<void> Function() onChanged;
  @override
  State<_IdProofStep> createState() => _IdProofStepState();
}

class _IdProofStepState extends State<_IdProofStep> {
  String? _type;
  final _number = TextEditingController();
  bool _busy = false;
  Map<String, String> _fields = {};
  String? _error;

  @override
  void initState() {
    super.initState();
    _type = widget.app.idType;
  }

  @override
  void dispose() {
    _number.dispose();
    super.dispose();
  }

  Future<void> _saveType(String? v) async {
    if (v == null) return;
    setState(() {
      _type = v;
      _busy = true;
      _error = null;
      _fields = {};
    });
    try {
      await SessionScope.read(context).api.patch('/me/application', {'id_type': v});
      await widget.onChanged();
    } on ApiException catch (e) {
      setState(() {
        _error = e.message;
        _fields = e.fields;
      });
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _pick(String side) async {
    final s = SessionScope.read(context).settings;
    final api = SessionScope.read(context).api;
    final res = await FilePicker.pickFiles(type: FileType.image);
    final path = res.isEmpty ? null : res.single.path;
    if (path == null || !mounted) return;
    final file = File(path);
    final maxKb = s?.maxDocumentKb ?? 5120;
    if (await file.length() > maxKb * 1024) {
      setState(() => _error = 'The photo must be ${maxKb ~/ 1024} MB or smaller.');
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await api.upload('/me/application/documents', file, fields: {'side': side});
      await widget.onChanged();
    } on ApiException catch (e) {
      setState(() => _error = e.fields['document'] ?? e.message);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _remove(DocumentInfo d) async {
    setState(() => _busy = true);
    try {
      await SessionScope.read(context).api.delete('/me/application/documents/${d.id}');
      await widget.onChanged();
    } catch (e) {
      setState(() => _error = errorText(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _continue(IdType? t) async {
    final local = <String, String>{};
    if (t == null) local['id_type'] = 'Choose your ID proof.';
    // A number is asked for only if the team turns it on for this ID type.
    final n = _number.text.trim().toUpperCase().replaceAll(' ', '');
    if (t != null && t.numberRequired && n.isEmpty && widget.app.idNumberMasked == null) local['id_number'] = 'Enter your ${t.name} number.';
    if (t?.pattern != null && n.isNotEmpty && !RegExp('^${t!.pattern}\$').hasMatch(n)) local['id_number'] = t.hint ?? 'Check the number format.';
    setState(() => _fields = local);
    if (local.isNotEmpty) return;
    if (n.isNotEmpty) {
      setState(() => _busy = true);
      try {
        await SessionScope.read(context).api.patch('/me/application', {'id_type': _type, 'id_number': n});
      } on ApiException catch (e) {
        setState(() {
          _error = e.message;
          _fields = e.fields;
          _busy = false;
        });
        return;
      }
      if (mounted) setState(() => _busy = false);
    }
    widget.onDone();
  }

  @override
  Widget build(BuildContext context) {
    final settings = SessionScope.of(context).settings;
    final types = settings?.idTypes ?? [];
    IdType? t;
    for (final x in types) {
      if (x.code == _type) t = x;
    }
    final docs = widget.app.documents;
    final optional = t?.documentRequirement == 'optional';
    final requested = widget.app.requestedFields;
    final editable = widget.app.editable;
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      const Text('Choose your ID proof, then upload a clear photo of it. Photos are stored privately and only seen by our review team.', style: TextStyle(color: Ee.muted)),
      const SizedBox(height: 16),
      if (_error != null) ...[Notice(message: _error!), const SizedBox(height: 12)],
      DropdownButtonFormField<String>(
        initialValue: _type,
        dropdownColor: Ee.raised,
        items: [for (final x in types) DropdownMenuItem(value: x.code, child: Text(x.name))],
        onChanged: editable && !_busy ? _saveType : null,
        decoration: InputDecoration(labelText: 'ID proof', errorText: _fields['id_type'], helperText: requested.contains('id_type') ? 'Requested by our team' : null),
      ),
      if (t != null && t.numberRequired) ...[
        const SizedBox(height: 14),
        TextField(
          controller: _number,
          enabled: editable,
          textCapitalization: TextCapitalization.characters,
          autocorrect: false,
          style: Ee.mono(16),
          decoration: InputDecoration(labelText: '${t.name} number', hintText: widget.app.idNumberMasked ?? t.hint, errorText: _fields['id_number']),
        ),
      ],
      if (t != null) ...[
        const SizedBox(height: 18),
        Text('Photo of your ${t.name}${optional ? ' (optional)' : ''}', style: Ee.display(15)),
        const SizedBox(height: 4),
        Text('JPG, PNG or HEIC, up to ${(settings?.maxDocumentKb ?? 5120) ~/ 1024} MB.${requested.contains('document') ? ' Requested by our team.' : ''}', style: const TextStyle(color: Ee.muted, fontSize: 12.5)),
        const SizedBox(height: 10),
        for (final d in docs)
          Padding(
            padding: const EdgeInsets.only(bottom: 10),
            child: EeCard(
              padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
              child: Row(children: [
                const Icon(Icons.image_outlined, color: Ee.cyan),
                const SizedBox(width: 10),
                Expanded(child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [Text(d.name, overflow: TextOverflow.ellipsis), Text('${d.side == 'back' ? 'Back' : 'Front'} · ${(d.sizeBytes / 1024).round()} KB', style: const TextStyle(color: Ee.muted, fontSize: 12))])),
                if (editable) IconButton(tooltip: 'Remove photo', onPressed: _busy ? null : () => _remove(d), icon: const Icon(Icons.delete_outline, color: Ee.rose)),
              ]),
            ),
          ),
        if (editable) ...[
          OutlinedButton.icon(onPressed: _busy ? null : () => _pick('front'), icon: const Icon(Icons.add_a_photo_outlined), label: Text(docs.isEmpty ? 'Upload front photo' : 'Upload front photo again')),
          const SizedBox(height: 10),
          OutlinedButton.icon(onPressed: _busy ? null : () => _pick('back'), icon: const Icon(Icons.flip_outlined), label: const Text('Upload back photo (if any)')),
        ],
      ],
      if (_busy) const Padding(padding: EdgeInsets.only(top: 12), child: LinearProgressIndicator(color: Ee.cyan, backgroundColor: Ee.border)),
      const SizedBox(height: 20),
      FilledButton(onPressed: !_busy && t != null && (docs.isNotEmpty || optional) ? () => _continue(t) : null, child: const Text('Continue')),
    ]);
  }
}

/* ───────── Step 4: intended use, review and submit ───────── */
class _UseStep extends StatefulWidget {
  const _UseStep({required this.app, required this.onEdit, required this.onChanged});
  final Application app;
  final ValueChanged<int> onEdit;
  final Future<void> Function() onChanged;
  @override
  State<_UseStep> createState() => _UseStepState();
}

class _UseStepState extends State<_UseStep> {
  late final _use = TextEditingController(text: widget.app.intendedUse ?? '');
  bool _busy = false;
  String? _error;

  Future<void> _submit() async {
    if (_use.text.trim().length < 10) {
      setState(() => _error = 'Describe how you will use EagleEye in at least a sentence.');
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    final session = SessionScope.read(context);
    try {
      await session.api.patch('/me/application', {'intended_use': _use.text.trim()});
      await session.api.post('/me/application/submit');
      (await SharedPreferences.getInstance()).remove('signup_step_${session.user?.id}');
      await session.refreshUser(); // root switches to the status screen
    } on ApiException catch (e) {
      setState(() => _error = e.message);
      await widget.onChanged();
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    const stepFor = {'email': 0, 'mobile': 0, 'id_type': 1, 'id_number': 1, 'document': 1};
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      TextField(
        controller: _use,
        maxLines: 4,
        maxLength: 1000,
        enabled: widget.app.editable,
        decoration: const InputDecoration(labelText: 'How will you use EagleEye?', hintText: 'For example: tenant screening for my rental properties in Pune', alignLabelWithHint: true),
      ),
      const SizedBox(height: 8),
      Text('Review', style: Ee.display(15)),
      const SizedBox(height: 8),
      EeCard(
        padding: const EdgeInsets.symmetric(vertical: 4),
        child: Column(children: [
          for (final r in widget.app.requirements.where((r) => r.key != 'intended_use'))
            ListTile(
              dense: true,
              leading: Icon(r.done ? Icons.check_circle : Icons.radio_button_unchecked, color: r.done ? Ee.green : Ee.amber, semanticLabel: r.done ? 'Done' : 'Not done'),
              title: Text(r.label),
              subtitle: r.requested ? const Text('Requested by our team', style: TextStyle(color: Ee.amber)) : null,
              trailing: stepFor[r.key] != null && widget.app.editable ? TextButton(onPressed: () => widget.onEdit(stepFor[r.key]!), child: Text(r.done ? 'Edit' : 'Fix')) : null,
            ),
        ]),
      ),
      const SizedBox(height: 16),
      if (_error != null) ...[Notice(message: _error!), const SizedBox(height: 12)],
      BusyButton(label: widget.app.status == 'more_info_required' ? 'Resubmit for review' : 'Submit for approval', busy: _busy, onPressed: widget.app.editable ? _submit : null),
      const SizedBox(height: 8),
      const Text('Our team reviews new accounts, usually within one business day. We will email and text you when there is an update.', style: TextStyle(color: Ee.muted, fontSize: 12.5), textAlign: TextAlign.center),
    ]);
  }
}
