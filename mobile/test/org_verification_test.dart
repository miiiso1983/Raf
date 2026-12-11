import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:rafgo_mobile/app.dart';
import 'package:rafgo_mobile/core/api_client.dart';
import 'package:rafgo_mobile/core/session.dart';

http.Response json(Object body, [int status = 200]) => http.Response.bytes(utf8.encode(jsonEncode(body)), status, headers: {'content-type': 'application/json; charset=utf-8'});

void main() {
  testWidgets('company sends the verification request from the phone (owner request)', (tester) async {
    tester.view.physicalSize = const Size(800, 2000);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    const base = '/api/v1/organizations/01ABC';
    var status = 'profile_incomplete';
    final calls = <String>[];
    Map<String, dynamic>? patched;
    final api = ApiClient(
      baseUrl: 'http://x/api/v1',
      client: MockClient((r) async {
        calls.add('${r.method} ${r.url.path}');
        if (r.method == 'PATCH') patched = jsonDecode(r.body) as Map<String, dynamic>;
        if (r.method == 'POST' && r.url.path == '$base/verification/submit') status = 'verification_pending';
        return switch (r.url.path) {
          '/api/v1/me' => json({
              'id': '01J', 'phone': '+9647701112233', 'locale': 'ar', 'mfa_enabled': false, 'is_platform_staff': false, 'account_type': 'company',
              'contexts': [
                {'key': 'org:01ABC', 'type': 'organization', 'organization_id': '01ABC', 'name': {'ar': 'الرافدين'}, 'verification_status': status, 'permissions': ['org.verification.submit', 'org.profile.update']},
              ],
            }),
          '$base/reports/kpis' => json({'kpis': {}}),
          '$base/tasks' => json({'data': []}),
          '$base/work/review-queue' => json({'data': []}),
          base => json({'id': '01ABC', 'legal_name': 'شركة الرافدين', 'registration_number': null, 'address': null, 'billing_email': null, 'verification_status': status}),
          '$base/verification/submit' => json({'status': 'verification_pending', 'case_id': 'C1'}, 202),
          _ => json({}, 404),
        };
      }),
    );
    final session = Session(api: api, store: MemoryTokenStore());
    await session.signIn('tok');
    await tester.pumpWidget(RafGoApp(session: session));
    await tester.pumpAndSettle();

    await tester.tap(find.byKey(const Key('open-verification')));
    await tester.pumpAndSettle();
    expect(find.text('شركة الرافدين'), findsOneWidget);

    // Missing registration number and address: nothing is sent.
    await tester.tap(find.byKey(const Key('ov-submit')));
    await tester.pumpAndSettle();
    expect(calls.where((c) => c.startsWith('PATCH') || c.startsWith('POST')), isEmpty);

    await tester.enterText(find.byKey(const Key('ov-reg')), 'REG-123');
    await tester.enterText(find.byKey(const Key('ov-address')), 'بغداد، الكرادة');
    await tester.tap(find.byKey(const Key('ov-submit')));
    await tester.pumpAndSettle();

    expect(calls, containsAllInOrder(['PATCH $base', 'POST $base/verification/submit']));
    expect(patched!['registration_number'], 'REG-123');
    expect(patched!['address'], 'بغداد، الكرادة');
    expect(patched!['billing_email'], isNull);
    expect(find.byKey(const Key('ov-submit')), findsNothing, reason: 'back on the overview');
    expect(find.text('طلب التوثيق قيد المراجعة. ستصلك النتيجة بعد المراجعة.'), findsOneWidget);
  });

  testWidgets('a decision made in the admin panel shows without signing in again, with a notification (owner bug report)', (tester) async {
    tester.view.physicalSize = const Size(800, 2000);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    const base = '/api/v1/organizations/01ABC';
    var meCalls = 0;
    final api = ApiClient(
      baseUrl: 'http://x/api/v1',
      client: MockClient((r) async {
        if (r.url.path == '/api/v1/me') meCalls++;
        return switch (r.url.path) {
          // The session still remembers the old status; the server already says verified.
          '/api/v1/me' => json({
              'id': '01J', 'phone': '+9647701112233', 'locale': 'ar', 'mfa_enabled': false, 'is_platform_staff': false, 'account_type': 'company',
              'contexts': [
                {'key': 'org:01ABC', 'type': 'organization', 'organization_id': '01ABC', 'name': {'ar': 'الرافدين'}, 'verification_status': meCalls > 1 ? 'verified' : 'verification_pending', 'permissions': []},
              ],
            }),
          base => json({'id': '01ABC', 'legal_name': 'شركة الرافدين', 'verification_status': 'verified'}),
          '$base/reports/kpis' => json({'kpis': {}}),
          '$base/tasks' => json({'data': []}),
          '$base/work/review-queue' => json({'data': []}),
          '/api/v1/me/notifications' => json({
              'data': [{'id': 'N1', 'type': 'verification.verified', 'data': {'name': 'الرافدين'}, 'read_at': null, 'created_at': '2026-12-11 19:00:00'}],
              'meta': {'unread': 1},
            }),
          _ => json({}, 404),
        };
      }),
    );
    final session = Session(api: api, store: MemoryTokenStore());
    await session.signIn('tok');
    await tester.pumpWidget(RafGoApp(session: session));
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('org-status-verified')), findsOneWidget);
    expect(find.byKey(const Key('open-verification')), findsNothing);
    expect(session.active?.verificationStatus, 'verified', reason: 'the session is refreshed too');
    expect(find.text('1'), findsOneWidget, reason: 'unread badge');

    await tester.tap(find.byKey(const Key('org-notifications')));
    await tester.pumpAndSettle();
    expect(find.text('تم توثيق شركتك. تقدر تنشر المهام الآن — الرافدين'), findsOneWidget);
  });
}
