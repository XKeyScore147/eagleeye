import 'dart:convert';

import 'package:eagleeye/api/api_client.dart';
import 'package:eagleeye/main.dart';
import 'package:eagleeye/state/session.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:google_fonts/google_fonts.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';

Map<String, dynamic> money(int p) => {'paise': p, 'formatted': '₹${(p / 100).toStringAsFixed(2)}'};

void main() {
  setUp(() {
    GoogleFonts.config.allowRuntimeFetching = false;
    FlutterSecureStorage.setMockInitialValues({});
  });

  testWidgets('approved user signs in, sees balance, runs a check and gets one charge', (tester) async {
    var balance = 50000;
    final seenKeys = <String>[];
    final user = {'id': 1, 'name': 'Demo User', 'email': 'demo@example.com', 'mobile': '+919876543210', 'email_masked': 'de••@example.com', 'mobile_masked': '+91 ••••• 3210', 'email_verified': true, 'mobile_verified': true, 'status': 'approved', 'status_label': 'Approved', 'can_run_checks': true};
    final check = {'slug': 'pan-verification', 'name': 'PAN Verification', 'description': 'Confirm a PAN.', 'icon': 'credit_card', 'category': {'slug': 'identity', 'name': 'Identity'}, 'price': money(1000)};
    final run = {
      'reference': 'EE-TEST12345', 'check': {'slug': 'pan-verification', 'name': 'PAN Verification', 'icon': 'credit_card'}, 'status': 'completed', 'outcome': 'verified', 'outcome_label': 'Verified',
      'price': money(1000), 'charged': money(1000), 'failure': null, 'inputs': [{'key': 'pan', 'label': 'PAN', 'value': 'AB••••••4F'}],
      'result': {'fields': [{'label': 'Name on PAN', 'value': 'RAHUL KUMAR SHARMA'}], 'rows': []}, 'result_expired': false, 'created_at': '2026-12-06T10:00:00Z', 'poll_after_ms': null,
    };
    final client = MockClient((req) async {
      final p = req.url.path.replaceFirst('/api/v1', '');
      Map<String, dynamic> body = {};
      int status = 200;
      if (p == '/config') {
        body = {'id_types': [], 'policies': {'terms_version': '1', 'privacy_version': '1', 'terms_url': 'https://x', 'privacy_url': 'https://x'}, 'otp': {'length': 6}, 'documents': {'max_kb': 5120, 'types': ['pdf']}, 'recharge': {'web_url': 'https://x/wallet'}};
      } else if (p == '/auth/login') {
        body = {'token': 't0k3n', 'user': user};
      } else if (p == '/wallet') {
        body = {'data': {'posted': money(balance), 'reserved': money(0), 'available': money(balance), 'pending_checks': 0, 'can_recharge': true, 'recharge': {'web_url': 'https://x/wallet'}}};
      } else if (p == '/runs') {
        body = {'data': [], 'meta': {'current_page': 1, 'last_page': 1}};
      } else if (p == '/checks') {
        body = {'data': [check]};
      } else if (p == '/checks/pan-verification') {
        body = {'data': {...check, 'form': {'fields': [{'key': 'pan', 'label': 'PAN', 'type': 'text', 'required': true, 'pattern': r'^[A-Z]{5}[0-9]{4}[A-Z]$', 'pattern_message': 'Enter a valid PAN.', 'max_length': 10, 'transform': 'uppercase'}]}, 'consent': {'required': true, 'text': 'I have consent.'}, 'purpose_required': false, 'action_label': 'Verify for ₹10.00'}};
      } else if (p == '/checks/pan-verification/runs') {
        seenKeys.add(req.headers['Idempotency-Key'] ?? '');
        final sent = jsonDecode(req.body) as Map;
        expect(sent['inputs'], {'pan': 'ABCDE1234F'});
        expect(sent['consent_accepted'], true);
        expect(sent['expected_price_paise'], 1000);
        balance -= 1000;
        body = {'data': run};
        status = 201;
      } else {
        status = 404;
        body = {'error': {'code': 'not_found', 'message': 'Not found: $p'}};
      }
      return http.Response(jsonEncode(body), status, headers: {'content-type': 'application/json; charset=utf-8'});
    });

    final session = Session(ApiClient(client: client));
    await tester.pumpWidget(SessionScope(session: session, child: const EagleEyeApp()));
    await session.boot();
    await tester.pumpAndSettle();

    expect(find.text('Create account'), findsOneWidget);
    await tester.tap(find.text('Sign in'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextField).at(0), 'demo@example.com');
    await tester.enterText(find.byType(TextField).at(1), 'EagleEye-Demo-2026');
    await tester.tap(find.widgetWithText(FilledButton, 'Sign in'));
    await tester.pumpAndSettle();

    expect(find.text('₹500.00'), findsOneWidget);
    expect(find.text('Wallet'), findsOneWidget); // bottom tab

    await tester.tap(find.text('PAN Verification').first);
    await tester.pumpAndSettle();
    await tester.tap(find.text('Verify for ₹10.00'));
    await tester.pumpAndSettle();
    expect(find.text('PAN is required.'), findsOneWidget); // validated before any money is reserved
    expect(seenKeys, isEmpty);

    await tester.enterText(find.byType(TextField).first, 'abcde1234f');
    await tester.tap(find.byType(Checkbox));
    await tester.tap(find.text('Verify for ₹10.00'));
    await tester.pumpAndSettle();

    expect(seenKeys.length, 1);
    expect(seenKeys.single, startsWith('app-'));
    expect(find.text('Verified'), findsWidgets);
    expect(find.text('RAHUL KUMAR SHARMA'), findsOneWidget);
    expect(find.text('EE-TEST12345'), findsOneWidget);
  });
}
