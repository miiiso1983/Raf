import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:rafgo_mobile/app.dart';
import 'package:rafgo_mobile/core/api_client.dart';
import 'package:rafgo_mobile/core/session.dart';
import 'package:rafgo_mobile/l10n/strings.dart';

http.Response json(Object body, [int status = 200]) =>
    http.Response.bytes(utf8.encode(jsonEncode(body)), status, headers: {'content-type': 'application/json; charset=utf-8'});

Map<String, dynamic> me({List<Map<String, dynamic>> contexts = const []}) =>
    {'id': '01J', 'phone': '+9647701112233', 'full_name_ar': null, 'full_name_en': null, 'locale': 'ar', 'mfa_enabled': false, 'is_platform_staff': false, 'contexts': contexts};

void main() {
  test('every string has Arabic and English', () {
    expect(missingTranslations(), isEmpty);
  });

  test('problem+json becomes ApiException with code and field errors', () async {
    final api = ApiClient(
      baseUrl: 'http://x/api/v1',
      client: MockClient((_) async => json({'type': 'about:blank', 'status': 422, 'code': 'validation.failed', 'message': 'تحقق من الحقول', 'errors': {'phone': ['رقم غير صالح']}}, 422)),
    );
    await expectLater(
      api.post('/auth/otp/request', {'phone': '1'}),
      throwsA(isA<ApiException>().having((e) => e.code, 'code', 'validation.failed').having((e) => e.field('phone'), 'phone', 'رقم غير صالح')),
    );
  });

  test('client sends token, context and locale headers', () async {
    late http.BaseRequest seen;
    final api = ApiClient(baseUrl: 'http://x/api/v1', client: MockClient((r) async {
      seen = r;
      return json({});
    }))
      ..token = 't'
      ..context = 'worker'
      ..locale = 'en';
    await api.get('/me');
    expect(seen.headers['Authorization'], 'Bearer t');
    expect(seen.headers['X-RafGo-Context'], 'worker');
    expect(seen.headers['Accept-Language'], 'en');
  });

  testWidgets('OTP sign-in in Arabic (RTL) leads to the account chooser', (tester) async {
    final calls = <String>[];
    final api = ApiClient(baseUrl: 'http://x/api/v1', client: MockClient((r) async {
      calls.add('${r.method} ${r.url.path}');
      return switch (r.url.path) {
        '/api/v1/auth/otp/request' => json({'expires_in': 300}, 202),
        '/api/v1/auth/otp/verify' => json({'token': 'tok', 'is_new_user': true}, 201),
        '/api/v1/me' => json(me()),
        _ => json({}, 404),
      };
    }));
    final session = Session(api: api, store: MemoryTokenStore());
    await tester.pumpWidget(RafGoApp(session: session));

    expect(Directionality.of(tester.element(find.byKey(const Key('phone')))), TextDirection.rtl);
    await tester.enterText(find.byKey(const Key('phone')), '07701112233');
    await tester.tap(find.byKey(const Key('send')));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('code')), '123456');
    await tester.tap(find.byKey(const Key('verify')));
    await tester.pumpAndSettle();

    expect(calls, ['POST /api/v1/auth/otp/request', 'POST /api/v1/auth/otp/verify', 'GET /api/v1/me']);
    expect(find.text('أريد العمل مع رف غو'), findsOneWidget);
    expect(api.token, 'tok');
  });

  testWidgets('worker context shows verification status and cannot book before verification', (tester) async {
    final api = ApiClient(baseUrl: 'http://x/api/v1', client: MockClient((r) async => switch (r.url.path) {
          '/api/v1/me' => json(me(contexts: [
              {'key': 'worker', 'type': 'worker', 'name': null, 'verification_status': 'profile_incomplete'},
            ])),
          '/api/v1/me/verification' => json({'status': 'profile_incomplete', 'documents': ['national_id_front'], 'can_book': false, 'last_decision': null}),
          _ => json({}, 404),
        }));
    final store = MemoryTokenStore();
    await store.write('token', 'tok');
    final session = Session(api: api, store: store);
    await session.restore();
    await tester.pumpWidget(RafGoApp(session: session));
    await tester.pumpAndSettle();

    expect(find.text('الملف غير مكتمل'), findsOneWidget);
    expect(find.text('لا يمكنك حجز المهام قبل اكتمال التوثيق.'), findsOneWidget);
    expect(find.byKey(const Key('submit-verification')), findsOneWidget);

    await tester.tap(find.text('English'));
    await tester.pumpAndSettle();
    expect(find.text('Profile incomplete'), findsOneWidget);
    expect(api.locale, 'en');
  });

  testWidgets('organization context shows company home with web hint', (tester) async {
    final api = ApiClient(baseUrl: 'http://x/api/v1', client: MockClient((r) async => json(me(contexts: [
          {'key': 'org:01ABC', 'type': 'organization', 'organization_id': '01ABC', 'name': {'ar': 'الرافدين', 'en': 'Rafidain'}, 'verification_status': 'verified', 'permissions': ['tasks.view']},
        ]))));
    final store = MemoryTokenStore();
    await store.write('token', 'tok');
    final session = Session(api: api, store: store);
    await session.restore();
    await tester.pumpWidget(RafGoApp(session: session));
    await tester.pumpAndSettle();
    expect(find.text('الرافدين'), findsOneWidget);
    expect(find.text('موثّق'), findsOneWidget);
    expect(api.context, 'org:01ABC');
  });
}
