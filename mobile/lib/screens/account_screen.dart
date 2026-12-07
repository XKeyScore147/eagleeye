import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../state/session.dart';
import '../theme.dart';
import '../widgets/common.dart';

class AccountScreen extends StatefulWidget {
  const AccountScreen({super.key});
  @override
  State<AccountScreen> createState() => _AccountScreenState();
}

class _AccountScreenState extends State<AccountScreen> {
  List<Map<String, dynamic>>? _sessions;

  @override
  void initState() {
    super.initState();
    _loadSessions();
  }

  Future<void> _loadSessions() async {
    try {
      final res = await SessionScope.read(context).api.get('/me/sessions');
      setState(() => _sessions = ((res['data'] as List?) ?? []).map((e) => Map<String, dynamic>.from(e as Map)).toList());
    } catch (_) {}
  }

  Future<void> _changePassword() async {
    final cur = TextEditingController(), next = TextEditingController();
    String? err;
    await showDialog<void>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, set) => AlertDialog(
          title: const Text('Change password'),
          content: Column(mainAxisSize: MainAxisSize.min, children: [
            if (err != null) ...[Notice(message: err!), const SizedBox(height: 10)],
            TextField(controller: cur, obscureText: true, decoration: const InputDecoration(labelText: 'Current password')),
            const SizedBox(height: 10),
            TextField(controller: next, obscureText: true, decoration: const InputDecoration(labelText: 'New password', helperText: 'At least 8 characters, letters and numbers')),
          ]),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx), child: const Text('Cancel')),
            TextButton(
              onPressed: () async {
                try {
                  await SessionScope.read(context).api.post('/me/password', {'current_password': cur.text, 'password': next.text});
                  if (ctx.mounted) Navigator.pop(ctx);
                  if (mounted) toast(context, 'Password updated.');
                } catch (e) {
                  set(() => err = errorText(e));
                }
              },
              child: const Text('Update'),
            ),
          ],
        ),
      ),
    );
  }

  Future<void> _deleteAccount() async {
    final pw = TextEditingController();
    bool confirm = false;
    String? err;
    await showDialog<void>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, set) => AlertDialog(
          title: const Text('Delete account'),
          content: Column(mainAxisSize: MainAxisSize.min, children: [
            const Text('Your account is closed and you are signed out everywhere. Your profile, ID documents, checks and payment history are kept on record by EagleEye. Unused wallet credit is handled under the refund policy.', style: TextStyle(color: Ee.muted, fontSize: 13)),
            const SizedBox(height: 10),
            if (err != null) ...[Notice(message: err!), const SizedBox(height: 10)],
            TextField(controller: pw, obscureText: true, decoration: const InputDecoration(labelText: 'Password')),
            CheckboxListTile(value: confirm, onChanged: (v) => set(() => confirm = v ?? false), contentPadding: EdgeInsets.zero, controlAffinity: ListTileControlAffinity.leading, title: const Text('I understand I will lose access to this account.', style: TextStyle(fontSize: 13))),
          ]),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx), child: const Text('Cancel')),
            TextButton(
              style: TextButton.styleFrom(foregroundColor: Ee.rose),
              onPressed: !confirm
                  ? null
                  : () async {
                      final s = SessionScope.read(context);
                      try {
                        await s.api.post('/me/delete', {'password': pw.text, 'confirm': true});
                        if (ctx.mounted) Navigator.pop(ctx);
                        await s.api.setToken(null);
                        if (mounted) Navigator.popUntil(context, (r) => r.isFirst);
                        await s.logout();
                      } catch (e) {
                        set(() => err = errorText(e));
                      }
                    },
              child: const Text('Delete account'),
            ),
          ],
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final session = SessionScope.of(context);
    final u = session.user;
    final s = session.settings;
    return Scaffold(
      appBar: AppBar(title: const Text('Profile & security')),
      body: SafeArea(
        child: ListView(padding: const EdgeInsets.all(16), children: [
          EeCard(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Row(children: [Expanded(child: Text(u?.name ?? '', style: Ee.display(18))), if (u != null) StatusBadge(label: u.statusLabel, tone: statusTone(u.status))]),
              const SizedBox(height: 10),
              _row(Icons.mail_outline, u?.emailMasked ?? '', u?.emailVerified ?? false),
              _row(Icons.phone_iphone, u?.mobileMasked ?? '', u?.mobileVerified ?? false),
              const SizedBox(height: 6),
              const Text('To change your email or mobile, use Account in the web portal. The new contact must be verified first.', style: TextStyle(color: Ee.muted, fontSize: 12)),
            ]),
          ),
          const SizedBox(height: 16),
          const SectionTitle('Security'),
          EeCard(
            padding: EdgeInsets.zero,
            child: Column(children: [
              ListTile(leading: const Icon(Icons.lock_outline), title: const Text('Change password'), trailing: const Icon(Icons.chevron_right), onTap: _changePassword),
              const Divider(),
              ListTile(
                leading: const Icon(Icons.devices_other),
                title: const Text('Sign out other devices'),
                onTap: () async {
                  await session.api.post('/me/sessions/revoke-others');
                  _loadSessions();
                  if (context.mounted) toast(context, 'Other devices signed out.');
                },
              ),
            ]),
          ),
          if (_sessions != null && _sessions!.isNotEmpty) ...[
            const SizedBox(height: 16),
            const SectionTitle('Active sessions'),
            EeCard(
              padding: EdgeInsets.zero,
              child: Column(children: [
                for (final x in _sessions!)
                  ListTile(
                    dense: true,
                    leading: Icon(x['client'] == 'app' ? Icons.phone_iphone : Icons.laptop),
                    title: Text('${x['device_name'] ?? x['client'] ?? 'Session'}${x['current'] == true ? ' (this device)' : ''}'),
                    subtitle: Text('Last active ${formatDate(DateTime.tryParse((x['last_seen_at'] ?? x['created_at'] ?? '').toString())?.toLocal())}'),
                    trailing: x['current'] == true
                        ? null
                        : IconButton(
                            tooltip: 'Sign out this session',
                            icon: const Icon(Icons.close),
                            onPressed: () async {
                              await session.api.delete('/me/sessions/${x['id']}');
                              _loadSessions();
                            },
                          ),
                  ),
              ]),
            ),
          ],
          if (s?.supportEmail != null || s?.supportPhone != null) ...[
            const SizedBox(height: 16),
            const SectionTitle('Help'),
            EeCard(
              padding: EdgeInsets.zero,
              child: Column(children: [
                if (s?.supportEmail case final email?) ListTile(leading: const Icon(Icons.mail_outline), title: const Text('Email support'), subtitle: Text(email), onTap: () => launchUrl(Uri.parse('mailto:$email'))),
                if (s?.supportEmail != null && s?.supportPhone != null) const Divider(),
                if (s?.supportPhone case final phone?) ListTile(leading: const Icon(Icons.phone_outlined), title: const Text('Call or WhatsApp'), subtitle: Text(phone), onTap: () => launchUrl(Uri.parse('tel:${phone.replaceAll(RegExp(r'[^\d+]'), '')}'))),
              ]),
            ),
          ],
          const SizedBox(height: 16),
          const SectionTitle('Legal'),
          EeCard(
            padding: EdgeInsets.zero,
            child: Column(children: [
              ListTile(leading: const Icon(Icons.description_outlined), title: const Text('Terms of use'), trailing: const Icon(Icons.open_in_new, size: 18), onTap: s == null ? null : () => launchUrl(Uri.parse(s.termsUrl))),
              const Divider(),
              ListTile(leading: const Icon(Icons.privacy_tip_outlined), title: const Text('Privacy policy'), trailing: const Icon(Icons.open_in_new, size: 18), onTap: s == null ? null : () => launchUrl(Uri.parse(s.privacyUrl))),
            ]),
          ),
          const SizedBox(height: 24),
          OutlinedButton.icon(
            onPressed: () async {
              Navigator.popUntil(context, (r) => r.isFirst);
              await session.logout();
            },
            icon: const Icon(Icons.logout),
            label: const Text('Sign out'),
          ),
          const SizedBox(height: 8),
          TextButton(onPressed: _deleteAccount, style: TextButton.styleFrom(foregroundColor: Ee.rose), child: const Text('Delete account')),
        ]),
      ),
    );
  }

  Widget _row(IconData icon, String text, bool verified) => Padding(
        padding: const EdgeInsets.symmetric(vertical: 4),
        child: Row(children: [
          Icon(icon, size: 18, color: Ee.muted),
          const SizedBox(width: 8),
          Expanded(child: Text(text)),
          verified ? const StatusBadge(label: 'Verified', tone: Tone.green) : const StatusBadge(label: 'Not verified', tone: Tone.amber, icon: Icons.pending_outlined),
        ]),
      );
}
