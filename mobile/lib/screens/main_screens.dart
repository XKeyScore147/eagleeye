import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../api/models.dart';
import '../config.dart';
import '../state/session.dart';
import '../theme.dart';
import '../widgets/common.dart';
import 'account_screen.dart';
import 'auth_screens.dart';
import 'checks_screens.dart';

/// Approved users: bottom tabs Home · Checks · Wallet · Activity; profile lives in the top-right menu.
class HomeShell extends StatefulWidget {
  const HomeShell({super.key});
  @override
  State<HomeShell> createState() => _HomeShellState();
}

class _HomeShellState extends State<HomeShell> {
  int _tab = 0;
  final _keys = List.generate(4, (_) => UniqueKey());

  void go(int tab) => setState(() {
        _tab = tab;
        _keys[tab] = UniqueKey(); // refresh the tab when opened from elsewhere
      });

  @override
  Widget build(BuildContext context) {
    final session = SessionScope.of(context);
    const titles = ['Home', 'Checks', 'Wallet', 'Activity'];
    return Scaffold(
      appBar: AppBar(
        title: _tab == 0 ? const BrandMark(size: 30) : Text(titles[_tab]),
        actions: [
          PopupMenuButton<String>(
            tooltip: 'Profile menu',
            offset: const Offset(0, 48),
            icon: CircleAvatar(radius: 16, backgroundColor: Ee.raised, child: Text(session.user?.name.characters.firstOrNull?.toUpperCase() ?? '?', style: Ee.display(14, color: Ee.cyan))),
            onSelected: (v) {
              if (v == 'logout') {
                session.logout();
              } else {
                Navigator.push(context, MaterialPageRoute(builder: (_) => const AccountScreen()));
              }
            },
            itemBuilder: (_) => [
              PopupMenuItem(enabled: false, child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [Text(session.user?.name ?? '', style: const TextStyle(color: Ee.text, fontWeight: FontWeight.w600)), Text(session.user?.emailMasked ?? '', style: const TextStyle(color: Ee.muted, fontSize: 12))])),
              const PopupMenuDivider(),
              const PopupMenuItem(value: 'account', child: ListTile(dense: true, contentPadding: EdgeInsets.zero, leading: Icon(Icons.person_outline), title: Text('Profile & security'))),
              const PopupMenuItem(value: 'logout', child: ListTile(dense: true, contentPadding: EdgeInsets.zero, leading: Icon(Icons.logout), title: Text('Sign out'))),
            ],
          ),
          const SizedBox(width: 8),
        ],
      ),
      body: IndexedStack(index: _tab, children: [
        HomeTab(key: _keys[0], onGo: go),
        ChecksScreen(key: _keys[1]),
        WalletTab(key: _keys[2]),
        ActivityTab(key: _keys[3]),
      ]),
      bottomNavigationBar: NavigationBar(
        selectedIndex: _tab,
        onDestinationSelected: go,
        destinations: const [
          NavigationDestination(icon: Icon(Icons.home_outlined), selectedIcon: Icon(Icons.home), label: 'Home'),
          NavigationDestination(icon: Icon(Icons.radar_outlined), selectedIcon: Icon(Icons.radar), label: 'Checks'),
          NavigationDestination(icon: Icon(Icons.account_balance_wallet_outlined), selectedIcon: Icon(Icons.account_balance_wallet), label: 'Wallet'),
          NavigationDestination(icon: Icon(Icons.timeline_outlined), selectedIcon: Icon(Icons.timeline), label: 'Activity'),
        ],
      ),
    );
  }
}

class HomeTab extends StatefulWidget {
  const HomeTab({super.key, required this.onGo});
  final ValueChanged<int> onGo;
  @override
  State<HomeTab> createState() => _HomeTabState();
}

class _HomeTabState extends State<HomeTab> {
  WalletSummary? _wallet;
  List<Run>? _runs;
  List<CheckSummary> _checks = [];
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final api = SessionScope.read(context).api;
    try {
      final res = await Future.wait([api.get('/wallet'), api.get('/runs', query: {'per_page': '5'}), api.get('/checks')]);
      setState(() {
        _wallet = WalletSummary(Map<String, dynamic>.from(res[0]['data'] as Map));
        _runs = Paged.parse(res[1], Run.new).items;
        _checks = ((res[2]['data'] as List?) ?? []).map((e) => CheckSummary(Map<String, dynamic>.from(e as Map))).toList();
        _error = null;
      });
    } catch (e) {
      setState(() => _error = errorText(e));
    }
  }

  @override
  Widget build(BuildContext context) {
    if (_wallet == null) return _error != null ? ErrorRetry(message: _error!, onRetry: _load) : const Center(child: CircularProgressIndicator());
    final w = _wallet!;
    final runs = _runs ?? [];
    final recentSlugs = runs.map((r) => r.checkSlug).toSet();
    final quick = [..._checks.where((c) => recentSlugs.contains(c.slug)), ..._checks.where((c) => !recentSlugs.contains(c.slug))].take(3).toList();
    return RefreshIndicator(
      onRefresh: _load,
      child: ListView(padding: const EdgeInsets.all(16), children: [
        if (SessionScope.of(context).settings?.notice case final notice?) ...[
          EeCard(
            padding: const EdgeInsets.all(14),
            child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
              const Icon(Icons.campaign_outlined, color: Ee.cyan, size: 20),
              const SizedBox(width: 10),
              Expanded(child: Text(notice)),
            ]),
          ),
          const SizedBox(height: 12),
        ],
        AngledPanel(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            const Text('AVAILABLE BALANCE', style: TextStyle(color: Ee.muted, fontSize: 11.5, letterSpacing: 1.6)),
            const SizedBox(height: 4),
            Text(w.available.formatted, style: Ee.display(36)),
            if (w.reserved.paise > 0) Text('${w.reserved.formatted} reserved for ${w.pendingChecks} running check(s)', style: const TextStyle(color: Ee.amber, fontSize: 12.5)),
            const SizedBox(height: 14),
            Row(children: [
              Expanded(child: FilledButton.icon(onPressed: () => widget.onGo(1), icon: const Icon(Icons.radar, size: 18), label: const Text('Run a check'))),
              const SizedBox(width: 10),
              Expanded(child: OutlinedButton.icon(onPressed: () => widget.onGo(2), icon: const Icon(Icons.add, size: 18), label: const Text('Recharge'))),
            ]),
          ]),
        ),
        const SizedBox(height: 20),
        SectionTitle('Quick checks', trailing: TextButton(onPressed: () => widget.onGo(1), child: const Text('All checks'))),
        for (final c in quick) Padding(padding: const EdgeInsets.only(bottom: 10), child: CheckTile(check: c)),
        const SizedBox(height: 10),
        SectionTitle('Recent activity', trailing: TextButton(onPressed: () => widget.onGo(3), child: const Text('View all'))),
        if (runs.isEmpty) const EeCard(child: EmptyState(icon: Icons.radar, title: 'No checks yet', message: 'Run your first check to see results here.')),
        for (final r in runs) Padding(padding: const EdgeInsets.only(bottom: 8), child: RunTile(run: r)),
      ]),
    );
  }
}

class RunTile extends StatelessWidget {
  const RunTile({super.key, required this.run});
  final Run run;
  @override
  Widget build(BuildContext context) => EeCard(
        padding: const EdgeInsets.all(12),
        onTap: () => Navigator.push(context, MaterialPageRoute(builder: (_) => ResultScreen(reference: run.reference, initial: run.inProgress ? null : run))),
        child: Row(children: [
          Icon(checkIcon(run.checkIcon), color: Ee.cyan),
          const SizedBox(width: 12),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(run.checkName, style: const TextStyle(fontWeight: FontWeight.w600)),
              Text('${run.reference} · ${formatDate(run.createdAt)}', style: Ee.mono(11, color: Ee.muted)),
            ]),
          ),
          Column(crossAxisAlignment: CrossAxisAlignment.end, children: [
            OutcomeBadge(outcome: run.outcome, inProgress: run.inProgress),
            const SizedBox(height: 4),
            Text(run.charged.formatted, style: const TextStyle(color: Ee.muted, fontSize: 12)),
          ]),
        ]),
      );
}

class WalletTab extends StatefulWidget {
  const WalletTab({super.key});
  @override
  State<WalletTab> createState() => _WalletTabState();
}

class _WalletTabState extends State<WalletTab> {
  WalletSummary? _wallet;
  final List<LedgerEntry> _entries = [];
  int _page = 1;
  bool _hasMore = false, _loadingMore = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final api = SessionScope.read(context).api;
    try {
      final res = await Future.wait([api.get('/wallet'), api.get('/wallet/transactions', query: {'page': '1'})]);
      final page = Paged.parse(res[1], LedgerEntry.new);
      setState(() {
        _wallet = WalletSummary(Map<String, dynamic>.from(res[0]['data'] as Map));
        _entries
          ..clear()
          ..addAll(page.items);
        _page = 1;
        _hasMore = page.hasMore;
        _error = null;
      });
    } catch (e) {
      setState(() => _error = errorText(e));
    }
  }

  Future<void> _more() async {
    setState(() => _loadingMore = true);
    try {
      final page = Paged.parse(await SessionScope.read(context).api.get('/wallet/transactions', query: {'page': '${_page + 1}'}), LedgerEntry.new);
      setState(() {
        _entries.addAll(page.items);
        _page++;
        _hasMore = page.hasMore;
      });
    } catch (e) {
      if (mounted) toast(context, errorText(e));
    } finally {
      if (mounted) setState(() => _loadingMore = false);
    }
  }

  bool _opening = false;

  /// Opens the web portal's recharge page already signed in: the server gives a one-time
  /// link (valid 15 minutes) so the browser does not ask for the password again.
  Future<void> _recharge() async {
    final fallback = _wallet?.rechargeUrl ?? SessionScope.read(context).settings?.rechargeUrl ?? '';
    if (AppConfig.nativeCheckout) {
      toast(context, 'Native checkout is enabled in this build but not configured. Using the web portal.');
    }
    setState(() => _opening = true);
    var url = fallback;
    try {
      final res = await SessionScope.read(context).api.post('/web-login-link', {'page': '/wallet'});
      url = (res['data']?['url'] ?? fallback).toString();
    } catch (_) {
      // Older server or offline: open the plain page (it asks to sign in).
    } finally {
      if (mounted) setState(() => _opening = false);
    }
    if (url.isNotEmpty) await launchUrl(Uri.parse(url), mode: LaunchMode.externalApplication);
    if (mounted) toast(context, 'Pay in the browser. Your new balance shows here once the payment is confirmed.');
  }

  @override
  Widget build(BuildContext context) {
    if (_wallet == null) return _error != null ? ErrorRetry(message: _error!, onRetry: _load) : const Center(child: CircularProgressIndicator());
    final w = _wallet!;
    return RefreshIndicator(
      onRefresh: _load,
      child: ListView(padding: const EdgeInsets.all(16), children: [
        AngledPanel(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            const Text('AVAILABLE CREDIT', style: TextStyle(color: Ee.muted, fontSize: 11.5, letterSpacing: 1.6)),
            Text(w.available.formatted, style: Ee.display(36)),
            const SizedBox(height: 10),
            Row(children: [
              Expanded(child: _kv('Posted balance', w.posted.formatted)),
              Expanded(child: _kv('Reserved for running checks', w.reserved.formatted, color: w.reserved.paise > 0 ? Ee.amber : null)),
            ]),
            const SizedBox(height: 14),
            if (w.canRecharge) FilledButton.icon(onPressed: _opening ? null : _recharge, icon: _opening ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2)) : const Icon(Icons.add), label: const Text('Recharge wallet')),
          ]),
        ),
        const SizedBox(height: 20),
        const SectionTitle('Wallet activity'),
        if (_entries.isEmpty) const EeCard(child: EmptyState(icon: Icons.receipt_long_outlined, title: 'No transactions yet')),
        if (_entries.isNotEmpty)
          EeCard(
            padding: EdgeInsets.zero,
            child: Column(children: [
              for (var i = 0; i < _entries.length; i++) ...[if (i > 0) const Divider(), _LedgerRow(e: _entries[i])],
            ]),
          ),
        if (_hasMore) Padding(padding: const EdgeInsets.only(top: 12), child: OutlinedButton(onPressed: _loadingMore ? null : _more, child: Text(_loadingMore ? 'Loading…' : 'Load more'))),
      ]),
    );
  }

  Widget _kv(String k, String v, {Color? color}) => Column(crossAxisAlignment: CrossAxisAlignment.start, children: [Text(k, style: const TextStyle(color: Ee.muted, fontSize: 12)), Text(v, style: TextStyle(fontWeight: FontWeight.w600, color: color ?? Ee.text))]);
}

class _LedgerRow extends StatelessWidget {
  const _LedgerRow({required this.e});
  final LedgerEntry e;
  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
        child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Icon(e.isCredit ? Icons.south_west : Icons.north_east, size: 18, color: e.isCredit ? Ee.green : Ee.muted, semanticLabel: e.isCredit ? 'Credit' : 'Debit'),
          const SizedBox(width: 10),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(e.label, style: const TextStyle(fontWeight: FontWeight.w500)),
              Text('${e.typeLabel} · ${formatDate(e.createdAt)}', style: const TextStyle(color: Ee.muted, fontSize: 12)),
              if (e.reason != null && e.reason!.isNotEmpty) Text(e.reason!, style: const TextStyle(color: Ee.faint, fontSize: 12)),
            ]),
          ),
          Column(crossAxisAlignment: CrossAxisAlignment.end, children: [
            Text('${e.isCredit ? '+' : '−'}${e.amount.formatted.replaceFirst(RegExp(r'^[-−]'), '')}', style: Ee.display(15, color: e.isCredit ? Ee.green : Ee.text)),
            Text('Bal ${e.balanceAfter.formatted}', style: const TextStyle(color: Ee.muted, fontSize: 11.5)),
          ]),
        ]),
      );
}

class ActivityTab extends StatefulWidget {
  const ActivityTab({super.key});
  @override
  State<ActivityTab> createState() => _ActivityTabState();
}

class _ActivityTabState extends State<ActivityTab> {
  final List<Run> _runs = [];
  int _page = 1;
  bool _hasMore = false, _loaded = false, _loadingMore = false;
  String? _outcome, _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final page = Paged.parse(await SessionScope.read(context).api.get('/runs', query: {'page': '1', 'outcome': _outcome}), Run.new);
      setState(() {
        _runs
          ..clear()
          ..addAll(page.items);
        _page = 1;
        _hasMore = page.hasMore;
        _loaded = true;
        _error = null;
      });
    } catch (e) {
      setState(() => _error = errorText(e));
    }
  }

  Future<void> _more() async {
    setState(() => _loadingMore = true);
    try {
      final page = Paged.parse(await SessionScope.read(context).api.get('/runs', query: {'page': '${_page + 1}', 'outcome': _outcome}), Run.new);
      setState(() {
        _runs.addAll(page.items);
        _page++;
        _hasMore = page.hasMore;
      });
    } finally {
      if (mounted) setState(() => _loadingMore = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    if (!_loaded) return _error != null ? ErrorRetry(message: _error!, onRetry: _load) : const Center(child: CircularProgressIndicator());
    const filters = {null: 'All', 'verified': 'Found', 'no_match': 'Not found', 'failed': 'Failed', 'pending': 'In progress'};
    return RefreshIndicator(
      onRefresh: _load,
      child: ListView(padding: const EdgeInsets.all(16), children: [
        SingleChildScrollView(
          scrollDirection: Axis.horizontal,
          child: Row(children: [
            for (final f in filters.entries)
              Padding(
                padding: const EdgeInsets.only(right: 8),
                child: ChoiceChip(
                  label: Text(f.value),
                  selected: _outcome == f.key,
                  showCheckmark: false,
                  selectedColor: Ee.cyan.withValues(alpha: 0.16),
                  backgroundColor: Ee.surface,
                  side: BorderSide(color: _outcome == f.key ? Ee.cyan : Ee.border),
                  labelStyle: TextStyle(color: _outcome == f.key ? Ee.cyan : Ee.text),
                  onSelected: (_) {
                    setState(() => _outcome = f.key);
                    _load();
                  },
                ),
              ),
          ]),
        ),
        const SizedBox(height: 12),
        if (_runs.isEmpty) const EmptyState(icon: Icons.timeline, title: 'No checks found', message: 'Checks you run appear here with their reference IDs.'),
        for (final r in _runs) Padding(padding: const EdgeInsets.only(bottom: 8), child: RunTile(run: r)),
        if (_hasMore) OutlinedButton(onPressed: _loadingMore ? null : _more, child: Text(_loadingMore ? 'Loading…' : 'Load more')),
      ]),
    );
  }
}

/// Shown for Pending Approval, Rejected and Suspended accounts.
class StatusScreen extends StatefulWidget {
  const StatusScreen({super.key});
  @override
  State<StatusScreen> createState() => _StatusScreenState();
}

class _StatusScreenState extends State<StatusScreen> {
  Application? _app;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final s = SessionScope.read(context);
    try {
      final app = Application(await s.api.get('/me/application'));
      await s.refreshUser(); // may move the user to onboarding or the app
      if (mounted) setState(() => _app = app);
    } catch (e) {
      if (mounted) setState(() => _error = errorText(e));
    }
  }

  @override
  Widget build(BuildContext context) {
    final session = SessionScope.of(context);
    final status = session.user?.status ?? 'pending_approval';
    final (icon, tone, title, body) = switch (status) {
      'rejected' => (Icons.cancel_outlined, Tone.rose, 'Application not approved', 'We could not approve your account.'),
      'suspended' => (Icons.block, Tone.rose, 'Account suspended', 'New checks are blocked while your account is suspended. Your past results and wallet history stay available on the web portal.'),
      _ => (Icons.hourglass_top, Tone.amber, 'Application under review', 'Thanks for signing up. Our team is reviewing your details, usually within one business day. We will email and text you when there is an update.'),
    };
    return Scaffold(
      appBar: AppBar(title: const BrandMark(size: 30), actions: [
        PopupMenuButton<String>(
          tooltip: 'Account',
          icon: const Icon(Icons.account_circle_outlined),
          onSelected: (v) => v == 'logout' ? session.logout() : Navigator.push(context, MaterialPageRoute(builder: (_) => const AccountScreen())),
          itemBuilder: (_) => const [PopupMenuItem(value: 'account', child: Text('Account & legal')), PopupMenuItem(value: 'logout', child: Text('Sign out'))],
        ),
      ]),
      body: SafeArea(
        child: RefreshIndicator(
          onRefresh: _load,
          child: ListView(padding: const EdgeInsets.all(20), children: [
            const SizedBox(height: 12),
            Icon(icon, size: 56, color: toneColor(tone), semanticLabel: title),
            const SizedBox(height: 14),
            Center(child: StatusBadge(label: session.user?.statusLabel ?? '', tone: tone, icon: icon)),
            const SizedBox(height: 12),
            Text(title, style: Ee.display(24), textAlign: TextAlign.center),
            const SizedBox(height: 8),
            Text(body, style: const TextStyle(color: Ee.muted), textAlign: TextAlign.center),
            if (_app?.reviewerMessage != null) ...[const SizedBox(height: 16), Notice(tone: tone, title: 'Message from our team', message: _app!.reviewerMessage!)],
            if (_error != null) ...[const SizedBox(height: 16), Notice(message: _error!)],
            const SizedBox(height: 24),
            if (_app != null) ...[
              const SectionTitle('Progress'),
              EeCard(
                child: Column(children: [
                  for (final t in _app!.timeline)
                    ListTile(
                      dense: true,
                      contentPadding: EdgeInsets.zero,
                      leading: Icon(t.state == 'done' ? Icons.check_circle : (t.state == 'current' ? Icons.radio_button_checked : Icons.radio_button_unchecked), color: t.state == 'done' ? Ee.green : (t.state == 'current' ? Ee.amber : Ee.faint)),
                      title: Text(t.label),
                      subtitle: t.at != null ? Text(formatDate(DateTime.tryParse(t.at!)?.toLocal())) : null,
                    ),
                ]),
              ),
            ],
            const SizedBox(height: 20),
            OutlinedButton.icon(onPressed: _load, icon: const Icon(Icons.refresh), label: const Text('Check status')),
          ]),
        ),
      ),
    );
  }
}
