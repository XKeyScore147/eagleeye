// Opt-in contract test against a running, freshly seeded backend:
//   flutter test test/api_contract_test.dart --dart-define=CONTRACT_API=http://localhost:8000/api/v1
import 'package:eagleeye/api/api_client.dart';
import 'package:eagleeye/api/models.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:uuid/uuid.dart';

const api = String.fromEnvironment('CONTRACT_API');

void main() {
  test('app models parse the live API, and the billing outcomes behave', () async {
    FlutterSecureStorage.setMockInitialValues({});
    final client = _Client(http.Client());
    final c = ApiClient(client: client);

    final settings = AppSettings(await c.get('/config'));
    expect(settings.idTypes, isNotEmpty);
    expect(settings.termsVersion, isNotEmpty);

    final login = await c.post('/auth/login', {'identifier': 'demo@eagleeye.local', 'password': 'EagleEye-Demo-2026', 'device_name': 'app:contract'});
    await c.setToken(login['token'] as String);
    expect(User(Map<String, dynamic>.from(login['user'] as Map)).canRunChecks, isTrue);

    final checks = ((await c.get('/checks'))['data'] as List).map((e) => CheckSummary(Map<String, dynamic>.from(e as Map))).toList();
    expect(checks.map((e) => e.slug), containsAll(['pan-verification', 'din-verification', 'rc-verification']));
    final pan = CheckDetail(Map<String, dynamic>.from((await c.get('/checks/pan-verification'))['data'] as Map));
    expect(pan.fields.single.key, 'pan');
    expect(pan.consentRequired, isTrue);

    Future<int> available() async => WalletSummary(Map<String, dynamic>.from((await c.get('/wallet'))['data'] as Map)).available.paise;
    final start = await available();

    Future<Run> runPan(String value, {String? key}) async => Run(Map<String, dynamic>.from((await c.post('/checks/pan-verification/runs', {'inputs': {'pan': value}, 'consent_accepted': true, 'expected_price_paise': 1000}, {'Idempotency-Key': key ?? 'app-${const Uuid().v4()}'}))['data'] as Map));

    final ok = await runPan('ABCDE1234F', key: 'app-contract-replay-1');
    expect(ok.outcome, 'verified');
    expect(ok.fields, isNotEmpty);
    final replay = await runPan('ABCDE1234F', key: 'app-contract-replay-1');
    expect(replay.reference, ok.reference); // same key → same run, no second charge
    expect((await runPan('NOMAT1234F')).outcome, 'no_match');
    for (final bad in ['ERROR1234F', 'FAILS1234F', 'TIMEO1234F', 'BADJS1234F']) {
      final r = await runPan(bad);
      expect(r.outcome, 'failed', reason: bad);
      expect(r.charged.paise, 0, reason: bad);
    }
    expect(await available(), start - 2000);

    final runs = Paged.parse(await c.get('/runs', query: {'per_page': '50'}), Run.new);
    expect(runs.items.length, 6);
    final ledger = Paged.parse(await c.get('/wallet/transactions'), LedgerEntry.new);
    expect(ledger.items.where((e) => !e.isCredit).length, 2);

    final app = Application(await c.get('/me/application'));
    expect(app.status, 'approved');
  }, skip: api.isEmpty ? 'Set --dart-define=CONTRACT_API to run against a live backend' : null);
}

/// Rewrites the app's default base URL to the one given for the contract run.
class _Client extends http.BaseClient {
  _Client(this._inner);
  final http.Client _inner;
  @override
  Future<http.StreamedResponse> send(http.BaseRequest r) {
    final url = Uri.parse(r.url.toString().replaceFirst(RegExp(r'^.*?/api/v1'), api));
    final copy = http.Request(r.method, url)..headers.addAll(r.headers);
    if (r is http.Request) copy.bodyBytes = r.bodyBytes;
    return _inner.send(copy);
  }
}
