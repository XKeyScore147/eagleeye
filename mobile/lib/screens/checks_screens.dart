import 'dart:async';

import 'package:material_ui/material_ui.dart';
import 'package:uuid/uuid.dart';

import '../api/api_client.dart';
import '../api/models.dart';
import '../state/session.dart';
import '../theme.dart';
import '../widgets/common.dart';
import '../widgets/dynamic_form.dart';
import '../widgets/result_view.dart';
import '../widgets/scan_animation.dart';

class ChecksScreen extends StatefulWidget {
  const ChecksScreen({super.key});
  @override
  State<ChecksScreen> createState() => _ChecksScreenState();
}

class _ChecksScreenState extends State<ChecksScreen> {
  List<CheckSummary>? _checks;
  String? _error, _category;
  String _q = '';

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final res = await SessionScope.read(context).api.get('/checks');
      setState(() {
        _checks = ((res['data'] as List?) ?? []).map((e) => CheckSummary(Map<String, dynamic>.from(e as Map))).toList();
        _error = null;
      });
    } catch (e) {
      setState(() => _error = errorText(e));
    }
  }

  @override
  Widget build(BuildContext context) {
    final all = _checks;
    if (all == null) return _error != null ? ErrorRetry(message: _error!, onRetry: _load) : const Center(child: CircularProgressIndicator());
    final cats = {for (final c in all) if (c.categorySlug != null) c.categorySlug!: c.category!};
    final list = all.where((c) => (_category == null || c.categorySlug == _category) && (_q.isEmpty || '${c.name} ${c.description}'.toLowerCase().contains(_q.toLowerCase()))).toList();
    return RefreshIndicator(
      onRefresh: _load,
      child: ListView(padding: const EdgeInsets.all(16), children: [
        TextField(onChanged: (v) => setState(() => _q = v), decoration: const InputDecoration(hintText: 'Search checks', prefixIcon: Icon(Icons.search))),
        const SizedBox(height: 12),
        SingleChildScrollView(
          scrollDirection: Axis.horizontal,
          child: Row(children: [
            _chip('All', _category == null, () => setState(() => _category = null)),
            for (final e in cats.entries) _chip(e.value, _category == e.key, () => setState(() => _category = e.key)),
          ]),
        ),
        const SizedBox(height: 12),
        if (list.isEmpty) const EmptyState(icon: Icons.search_off, title: 'No checks found', message: 'Try a different search or category.'),
        for (final c in list) Padding(padding: const EdgeInsets.only(bottom: 10), child: CheckTile(check: c)),
      ]),
    );
  }

  Widget _chip(String label, bool selected, VoidCallback onTap) => Padding(
        padding: const EdgeInsets.only(right: 8),
        child: ChoiceChip(
          label: Text(label),
          selected: selected,
          onSelected: (_) => onTap(),
          selectedColor: Ee.cyan.withValues(alpha: 0.16),
          backgroundColor: Ee.surface,
          side: BorderSide(color: selected ? Ee.cyan : Ee.border),
          labelStyle: TextStyle(color: selected ? Ee.cyan : Ee.text),
          showCheckmark: false,
        ),
      );
}

class CheckTile extends StatelessWidget {
  const CheckTile({super.key, required this.check});
  final CheckSummary check;
  @override
  Widget build(BuildContext context) => EeCard(
        onTap: () => Navigator.push(context, MaterialPageRoute(builder: (_) => RunCheckScreen(slug: check.slug, name: check.name))),
        child: Row(children: [
          Container(
            width: 44,
            height: 44,
            decoration: BoxDecoration(color: Ee.bg, borderRadius: BorderRadius.circular(Ee.radius), border: Border.all(color: Ee.border)),
            child: Icon(checkIcon(check.icon), color: Ee.cyan),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(check.name, style: Ee.display(15)),
              const SizedBox(height: 2),
              Text(check.description, maxLines: 2, overflow: TextOverflow.ellipsis, style: const TextStyle(color: Ee.muted, fontSize: 12.5)),
            ]),
          ),
          const SizedBox(width: 8),
          Text(check.price.formatted, style: Ee.display(15, color: Ee.cyan)),
        ]),
      );
}

class RunCheckScreen extends StatefulWidget {
  const RunCheckScreen({super.key, required this.slug, required this.name});
  final String slug;
  final String name;
  @override
  State<RunCheckScreen> createState() => _RunCheckScreenState();
}

class _RunCheckScreenState extends State<RunCheckScreen> {
  CheckDetail? _check;
  WalletSummary? _wallet;
  final Map<String, dynamic> _values = {};
  Map<String, String> _errors = {};
  bool _consent = false, _submitting = false;
  final _purpose = TextEditingController();
  String? _error, _errorCode;

  /// One key per submission attempt: retrying after a lost response reuses it, so the server
  /// returns the original request instead of charging twice.
  String? _idempotencyKey;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final api = SessionScope.read(context).api;
    try {
      final res = await Future.wait([api.get('/checks/${widget.slug}'), api.get('/wallet')]);
      setState(() {
        _check = CheckDetail(Map<String, dynamic>.from(res[0]['data'] as Map));
        _wallet = WalletSummary(Map<String, dynamic>.from(res[1]['data'] as Map));
        _error = null;
      });
    } catch (e) {
      setState(() => _error = errorText(e));
    }
  }

  void _onChanged(String key, dynamic v) {
    setState(() {
      _values[key] = v;
      _errors.remove(key);
      _idempotencyKey = null; // different inputs are a different submission
    });
  }

  Future<void> _submit({int? confirmedPrice}) async {
    final c = _check!;
    final errs = <String, String>{};
    for (final f in c.fields) {
      final e = validateValue(f, _values[f.key]);
      if (e != null) errs[f.key] = e;
    }
    if (c.consentRequired && !_consent) errs['_consent'] = 'Confirm consent to continue.';
    if (c.purposeRequired && _purpose.text.trim().length < 3) errs['_purpose'] = 'Tell us why you are running this check.';
    setState(() {
      _errors = errs;
      _error = null;
      _errorCode = null;
    });
    if (errs.isNotEmpty) return;

    _idempotencyKey ??= 'app-${const Uuid().v4()}';
    setState(() => _submitting = true);
    final api = SessionScope.read(context).api;
    try {
      final inputs = {for (final f in c.fields) f.key: f.type == 'checkbox' ? _values[f.key] == true : (_values[f.key] == null ? null : normaliseValue(f, _values[f.key].toString()))};
      final res = await api.post('/checks/${c.slug}/runs', {
        'inputs': inputs,
        'expected_price_paise': confirmedPrice ?? c.price.paise,
        if (c.consentRequired) 'consent_accepted': _consent,
        if (c.purposeRequired) 'purpose': _purpose.text.trim(),
      }, {'Idempotency-Key': _idempotencyKey!});
      final run = Run(Map<String, dynamic>.from(res['data'] as Map));
      if (!mounted) return;
      Navigator.pushReplacement(context, MaterialPageRoute(builder: (_) => ResultScreen(reference: run.reference, initial: run)));
    } on ApiException catch (e) {
      if (e.code == 'price_changed') {
        final p = Money.of(e.details['price']);
        _idempotencyKey = null;
        setState(() => _submitting = false);
        final ok = await showDialog<bool>(
          context: context,
          builder: (ctx) => AlertDialog(
            title: const Text('Price updated'),
            content: Text('The price of ${c.name} is now ${p.formatted}. Continue at the new price?'),
            actions: [TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('Cancel')), TextButton(onPressed: () => Navigator.pop(ctx, true), child: Text('Run check for ${p.formatted}'))],
          ),
        );
        if (ok == true) {
          setState(() => _check = CheckDetail({...c.j, 'price': e.details['price'], 'action_label': 'Run check for ${p.formatted}'}));
          return _submit(confirmedPrice: p.paise);
        }
        await _load();
        return;
      }
      // A network failure leaves the key in place: tapping again safely replays the same request.
      if (e.code != 'network_error' && e.code != 'network_timeout') _idempotencyKey = null;
      setState(() {
        _error = e.message;
        _errorCode = e.code;
        _errors = e.fields.map((k, v) => MapEntry(k.replaceFirst('inputs.', ''), v));
      });
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final c = _check;
    return Scaffold(
      appBar: AppBar(title: Text(widget.name)),
      body: SafeArea(
        child: c == null
            ? (_error != null ? ErrorRetry(message: _error!, onRetry: _load) : const Center(child: CircularProgressIndicator()))
            : _submitting
                ? Padding(padding: const EdgeInsets.all(20), child: Column(children: [ScanPanel(checkName: c.name, label: 'Verifying…'), const SizedBox(height: 16), Text('${c.price.formatted} is reserved and charged only for a completed result.', style: const TextStyle(color: Ee.muted), textAlign: TextAlign.center)]))
                : ListView(padding: const EdgeInsets.all(20), children: [
                    Row(children: [
                      Icon(checkIcon(c.icon), color: Ee.cyan, size: 28),
                      const SizedBox(width: 10),
                      Expanded(child: Text(c.description, style: const TextStyle(color: Ee.muted))),
                    ]),
                    const SizedBox(height: 14),
                    EeCard(
                      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
                      child: Row(children: [
                        const Text('Price', style: TextStyle(color: Ee.muted)),
                        const Spacer(),
                        Text(c.price.formatted, style: Ee.display(16, color: Ee.cyan)),
                        const SizedBox(width: 14),
                        Text('Available ${_wallet?.available.formatted ?? '—'}', style: const TextStyle(color: Ee.muted, fontSize: 12.5)),
                      ]),
                    ),
                    const SizedBox(height: 16),
                    if (_error != null) ...[
                      Notice(
                        message: _error!,
                        action: _errorCode == 'insufficient_balance' ? TextButton(onPressed: () => Navigator.popUntil(context, (r) => r.isFirst), child: const Text('Go to Wallet')) : null,
                      ),
                      const SizedBox(height: 16),
                    ],
                    DynamicForm(fields: c.fields, values: _values, errors: _errors, onChanged: _onChanged),
                    if (c.purposeRequired) ...[
                      TextField(controller: _purpose, decoration: InputDecoration(labelText: 'Purpose *', hintText: 'Why are you running this check?', errorText: _errors['_purpose'] ?? _errors['purpose'])),
                      const SizedBox(height: 12),
                    ],
                    if (c.consentRequired)
                      CheckboxListTile(
                        value: _consent,
                        onChanged: (v) => setState(() => _consent = v ?? false),
                        controlAffinity: ListTileControlAffinity.leading,
                        contentPadding: EdgeInsets.zero,
                        title: Text(c.consentText, style: const TextStyle(fontSize: 13.5)),
                        subtitle: _errors['_consent'] != null ? Text(_errors['_consent']!, style: const TextStyle(color: Ee.rose, fontSize: 12)) : null,
                      ),
                    const SizedBox(height: 12),
                    BusyButton(label: c.actionLabel, busy: _submitting, onPressed: _submit, icon: Icons.radar),
                    const SizedBox(height: 10),
                    const Text('Charged once for Found or Not found. If the check fails, the reserved amount is released.', style: TextStyle(color: Ee.muted, fontSize: 12), textAlign: TextAlign.center),
                  ]),
      ),
    );
  }
}

class ResultScreen extends StatefulWidget {
  const ResultScreen({super.key, required this.reference, this.initial});
  final String reference;
  final Run? initial;
  @override
  State<ResultScreen> createState() => _ResultScreenState();
}

class _ResultScreenState extends State<ResultScreen> {
  Run? _run;
  String? _error;
  Timer? _timer;
  int _polls = 0;

  @override
  void initState() {
    super.initState();
    _run = widget.initial;
    if (_run == null) {
      _fetch();
    } else if (_run!.inProgress) {
      _schedule();
    }
  }

  @override
  void dispose() {
    _timer?.cancel();
    super.dispose();
  }

  void _schedule() {
    final wait = (_run?.pollAfterMs ?? 1500) * (_polls > 20 ? 3 : 1);
    _timer = Timer(Duration(milliseconds: wait.clamp(800, 10000)), _fetch);
  }

  /// Polling only reads by reference; it never resubmits the check.
  Future<void> _fetch() async {
    try {
      final res = await SessionScope.read(context).api.get('/runs/${widget.reference}');
      if (!mounted) return;
      setState(() {
        _run = Run(Map<String, dynamic>.from(res['data'] as Map));
        _error = null;
        _polls++;
      });
    } catch (e) {
      if (!mounted) return;
      setState(() => _error = errorText(e));
    }
    if (mounted && (_run == null || _run!.inProgress)) _schedule();
  }

  @override
  Widget build(BuildContext context) {
    final run = _run;
    return Scaffold(
      appBar: AppBar(title: const Text('Result')),
      body: SafeArea(
        child: run == null
            ? (_error != null ? ErrorRetry(message: _error!, onRetry: _fetch) : const Center(child: CircularProgressIndicator()))
            : ListView(padding: const EdgeInsets.all(20), children: [
                if (run.inProgress) ...[
                  ScanPanel(checkName: run.checkName, label: 'Waiting for the source…'),
                  const SizedBox(height: 12),
                  Text('Reference ${run.reference}. You can leave this screen; the result will be in Activity.', style: const TextStyle(color: Ee.muted), textAlign: TextAlign.center),
                  if (_error != null) Padding(padding: const EdgeInsets.only(top: 12), child: Notice(tone: Tone.amber, message: 'Connection problem, still checking: $_error')),
                ] else ...[
                  ResultBody(run: run),
                  const SizedBox(height: 20),
                  OutlinedButton(onPressed: () => Navigator.pushReplacement(context, MaterialPageRoute(builder: (_) => RunCheckScreen(slug: run.checkSlug, name: run.checkName))), child: const Text('Run another')),
                ],
              ]),
      ),
    );
  }
}
