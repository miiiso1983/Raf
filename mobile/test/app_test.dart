import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:rafgo_mobile/app.dart';
import 'package:rafgo_mobile/core/api_client.dart';
import 'package:rafgo_mobile/core/session.dart';
import 'package:rafgo_mobile/l10n/strings.dart';

http.Response json(Object body, [int status = 200]) => http.Response.bytes(utf8.encode(jsonEncode(body)), status, headers: {'content-type': 'application/json; charset=utf-8'});

Map<String, dynamic> me({List<Map<String, dynamic>> contexts = const [], String? accountType}) => {
  'id': '01J',
  'phone': '+9647701112233',
  'full_name_ar': null,
  'full_name_en': null,
  'locale': 'ar',
  'mfa_enabled': false,
  'is_platform_staff': false,
  'contexts': contexts,
  'account_type': accountType,
};

void main() {
  test('every string has Arabic and English', () {
    expect(missingTranslations(), isEmpty);
  });

  test('problem+json becomes ApiException with code and field errors', () async {
    final api = ApiClient(
      baseUrl: 'http://x/api/v1',
      client: MockClient(
        (_) async => json({
          'type': 'about:blank',
          'status': 422,
          'code': 'validation.failed',
          'message': 'تحقق من الحقول',
          'errors': {
            'phone': ['رقم غير صالح'],
          },
        }, 422),
      ),
    );
    await expectLater(
      api.post('/auth/otp/request', {'phone': '1'}),
      throwsA(isA<ApiException>().having((e) => e.code, 'code', 'validation.failed').having((e) => e.field('phone'), 'phone', 'رقم غير صالح')),
    );
  });

  test('client sends token, context and locale headers', () async {
    late http.BaseRequest seen;
    final api =
        ApiClient(
            baseUrl: 'http://x/api/v1',
            client: MockClient((r) async {
              seen = r;
              return json({});
            }),
          )
          ..token = 't'
          ..context = 'worker'
          ..locale = 'en';
    await api.get('/me');
    expect(seen.headers['Authorization'], 'Bearer t');
    expect(seen.headers['X-RafGo-Context'], 'worker');
    expect(seen.headers['Accept-Language'], 'en');
    expect(seen.headers['User-Agent'], contains('RafGoApp'));
  });

  testWidgets('sign-up by e-mail: unconfirmed login asks for the code, then signs in (ADR-060)', (tester) async {
    final calls = <String>[];
    final bodies = <String, Map<String, dynamic>>{};
    final api = ApiClient(
      baseUrl: 'http://x/api/v1',
      client: MockClient((r) async {
        calls.add('${r.method} ${r.url.path}');
        if (r.body.isNotEmpty) bodies[r.url.path] = jsonDecode(r.body) as Map<String, dynamic>;
        return switch (r.url.path) {
          '/api/v1/auth/login' => json({'code': 'auth.email_unverified', 'message': 'x', 'email': 'a@b.iq'}, 403),
          '/api/v1/auth/register' => json({'status': 'code_sent', 'email': 'a@b.iq'}, 202),
          '/api/v1/auth/register/verify' => json({'token': 'tok2', 'user': me()}, 201),
          '/api/v1/me' => json(me()),
          _ => json({}, 404),
        };
      }),
    );
    final session = Session(api: api, store: MemoryTokenStore());
    await tester.pumpWidget(RafGoApp(session: session));

    await tester.tap(find.byKey(const Key('to-register')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('شركة'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('full-name')), 'مصطفى');
    await tester.enterText(find.byKey(const Key('username')), 'mustafa');
    await tester.enterText(find.byKey(const Key('email')), 'A@b.iq');
    await tester.enterText(find.byKey(const Key('reg-phone')), '07701112233');
    await tester.enterText(find.byKey(const Key('new-password')), 'Secret123');
    await tester.enterText(find.byKey(const Key('new-password2')), 'Secret123');
    await tester.ensureVisible(find.byKey(const Key('create')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('create')));
    await tester.pumpAndSettle();
    expect(bodies['/api/v1/auth/register']?['username'], 'mustafa');
    expect(bodies['/api/v1/auth/register']?['account_type'], 'company');
    expect(find.byKey(const Key('email-code')), findsOneWidget);

    await tester.tap(find.byKey(const Key('to-login')));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('login')), 'mustafa');
    await tester.enterText(find.byKey(const Key('password')), 'Secret123');
    await tester.tap(find.byKey(const Key('sign-in')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('email-code')), findsOneWidget, reason: 'unconfirmed e-mail goes to the code step');

    await tester.enterText(find.byKey(const Key('email-code')), '123456');
    await tester.tap(find.byKey(const Key('confirm-email')));
    await tester.pumpAndSettle();
    expect(bodies['/api/v1/auth/register/verify']?['email'], 'a@b.iq');
    expect(api.token, 'tok2');
    expect(calls.last, 'GET /api/v1/me');
  });

  testWidgets('company account does not see the promoter option in the chooser', (tester) async {
    final api = ApiClient(
      baseUrl: 'http://x/api/v1',
      client: MockClient((r) async => switch (r.url.path) {
            '/api/v1/me' => json(me(accountType: 'company')),
            _ => json({}, 404),
          }),
    );
    final session = Session(api: api, store: MemoryTokenStore());
    await session.signIn('tok');
    await tester.pumpWidget(RafGoApp(session: session));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('create-company')), findsOneWidget);
    expect(find.byKey(const Key('become-worker')), findsNothing);
  });

  testWidgets('OTP sign-in in Arabic (RTL) leads to the account chooser', (tester) async {
    final calls = <String>[];
    final api = ApiClient(
      baseUrl: 'http://x/api/v1',
      client: MockClient((r) async {
        calls.add('${r.method} ${r.url.path}');
        return switch (r.url.path) {
          '/api/v1/auth/otp/request' => json({'expires_in': 300}, 202),
          '/api/v1/auth/otp/verify' => json({'token': 'tok', 'is_new_user': true}, 201),
          '/api/v1/me' => json(me()),
          _ => json({}, 404),
        };
      }),
    );
    final session = Session(api: api, store: MemoryTokenStore());
    await tester.pumpWidget(RafGoApp(session: session));

    await tester.tap(find.byKey(const Key('to-phone')));
    await tester.pumpAndSettle();
    expect(Directionality.of(tester.element(find.byKey(const Key('phone')))), TextDirection.rtl);
    await tester.enterText(find.byKey(const Key('phone')), '07701112233');
    await tester.tap(find.byKey(const Key('send')));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('code')), '123456');
    await tester.tap(find.byKey(const Key('verify')));
    await tester.pumpAndSettle();

    expect(calls, ['POST /api/v1/auth/otp/request', 'POST /api/v1/auth/otp/verify', 'GET /api/v1/me']);
    expect(find.text('أريد العمل مع رف كو'), findsOneWidget);
    expect(api.token, 'tok');
  });

  testWidgets('worker context shows verification status and cannot book before verification', (tester) async {
    final api = ApiClient(
      baseUrl: 'http://x/api/v1',
      client: MockClient(
        (r) async => switch (r.url.path) {
          '/api/v1/me' => json(
            me(
              contexts: [
                {'key': 'worker', 'type': 'worker', 'name': null, 'verification_status': 'profile_incomplete'},
              ],
            ),
          ),
          '/api/v1/me/verification' => json({
            'status': 'profile_incomplete',
            'documents': ['national_id_front'],
            'can_book': false,
            'last_decision': null,
          }),
          '/api/v1/tasks/feed' => json({'data': []}),
          _ => json({'data': []}),
        },
      ),
    );
    final store = MemoryTokenStore();
    await store.write('token', 'tok');
    final session = Session(api: api, store: store);
    await session.restore();
    await tester.pumpWidget(RafGoApp(session: session));
    await tester.pumpAndSettle();
    await tester.tap(find.text('حسابي'));
    await tester.pumpAndSettle();

    expect(find.text('الملف غير مكتمل'), findsOneWidget);
    expect(find.text('لا يمكنك حجز المهام قبل اكتمال التوثيق.'), findsOneWidget);
    expect(find.byKey(const Key('submit-verification')), findsOneWidget);

    await tester.tap(find.text('English').hitTestable());
    await tester.pumpAndSettle();
    expect(find.text('Profile incomplete'), findsOneWidget);
    expect(api.locale, 'en');
  });

  testWidgets('company view: numbers, tasks, a promoter\'s photos, approve (owner request)', (tester) async {
    tester.view.physicalSize = const Size(800, 2000);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    final posted = <String, Object?>{};
    var reviewStatus = 'under_review';
    const base = '/api/v1/organizations/01ABC';
    final api = ApiClient(
      baseUrl: 'http://x/api/v1',
      client: MockClient((r) async {
        if (r.method == 'POST') posted[r.url.path] = jsonDecode(r.body);
        if (r.url.path == '$base/tasks/T1/assignments/A1/approve') reviewStatus = 'approved';
        return switch (r.url.path) {
          '/api/v1/me' => json(me(contexts: [
              {'key': 'org:01ABC', 'type': 'organization', 'organization_id': '01ABC', 'name': {'ar': 'الرافدين', 'en': 'Rafidain'}, 'verification_status': 'verified', 'permissions': ['tasks.view', 'work.review']},
            ])),
          '$base/reports/kpis' => json({'kpis': {'slots_posted': 4, 'slots_completed': 3, 'fill_rate': 75, 'active_workers': 2, 'gross_merchandise_value_iqd': 75000}}),
          '$base/tasks' => json({'data': [
              {'id': 'T1', 'title': 'ترتيب رفوف الكرادة', 'starts_at': '2026-12-11T06:00:00Z', 'ends_at': '2026-12-11T09:00:00Z', 'booked_count': 1, 'required_workers': 1, 'pay_per_worker_iqd': 25000, 'posting_status': 'filled'},
            ]}),
          '$base/work/review-queue' => json({'data': reviewStatus == 'under_review' ? [{'assignment_id': 'A1', 'task_id': 'T1', 'title': 'ترتيب رفوف الكرادة', 'worker': 'حيدر الساعدي', 'photos': 2}] : []}),
          '$base/tasks/T1' => json({
              'id': 'T1', 'title': 'ترتيب رفوف الكرادة', 'starts_at': '2026-12-11T06:00:00Z', 'ends_at': '2026-12-11T09:00:00Z', 'booked_count': 1, 'required_workers': 1,
              'pay_per_worker_iqd': 25000, 'posting_status': 'filled', 'address': null, 'description': null,
              'assignments': [{'id': 'A1', 'execution_status': 'submitted', 'review_status': reviewStatus, 'worker': {'name': 'حيدر الساعدي'}}],
            }),
          '$base/tasks/T1/assignments/A1' => json({
              'id': 'A1', 'task': {'title': 'ترتيب رفوف الكرادة'}, 'execution_status': 'submitted', 'review_status': reviewStatus, 'review_version': 3,
              'worker': {'name': 'حيدر الساعدي'}, 'timeline': {'arrived_at': '2026-12-11T06:01:00Z', 'work_started_at': '2026-12-11T06:02:00Z', 'submitted_at': '2026-12-11T08:00:00Z'},
              'attendance': [{'within_geofence': true, 'distance_m': 12}], 'alerts': [{'message': {'ar': 'الرف فارغ', 'en': 'Shelf is empty'}}],
              'evidence': [
                {'id': 'E1', 'category': 'before', 'url': 'http://x/e1'},
                {'id': 'E2', 'category': 'after', 'url': 'http://x/e2'},
              ],
              'sop': {'sections': [{'fields': [{'key': 'facings', 'type': 'number', 'label': {'ar': 'عدد الواجهات', 'en': 'Facings'}}]}]},
              'answers': {'facings': 18},
            }),
          '$base/tasks/T1/assignments/A1/approve' => json({'review_status': 'approved'}),
          _ => json({}, 404),
        };
      }),
    );
    final store = MemoryTokenStore();
    await store.write('token', 'tok');
    final session = Session(api: api, store: store);
    await session.restore();
    await tester.pumpWidget(RafGoApp(session: session));
    await tester.pumpAndSettle();

    expect(find.text('الرافدين'), findsOneWidget);
    expect(api.context, 'org:01ABC');
    expect(find.text('75%'), findsOneWidget);
    expect(find.text('1'), findsWidgets, reason: 'one piece of work waits for review');

    await tester.tap(find.byKey(const Key('tab-tasks')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('task-T1')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('assignment-A1')));
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('photo-E1')), findsOneWidget);
    expect(find.byKey(const Key('photo-E2')), findsOneWidget);
    expect(find.text('الرف فارغ'), findsOneWidget);
    expect(find.text('18'), findsOneWidget);
    expect(find.textContaining('داخل الموقع'), findsOneWidget);

    await tester.tap(find.byKey(const Key('approve')));
    await tester.pumpAndSettle();
    expect((posted['$base/tasks/T1/assignments/A1/approve'] as Map)['review_version'], 3);
    expect(find.byKey(const Key('approve')), findsNothing);
  });

  testWidgets('worker books from the feed: terms shown, terms hash and Idempotency-Key sent', (tester) async {
    final task = {
      'id': '01TASK',
      'type': 'single',
      'title': 'ترتيب رفوف المشروبات',
      'is_urgent': true,
      'organization': {
        'name': {'ar': 'الرافدين', 'en': 'Rafidain'},
        'verified': true,
      },
      'address': 'الكرادة',
      'starts_at': '2026-12-12T06:00:00+00:00',
      'ends_at': '2026-12-12T10:00:00+00:00',
      'pay_per_worker_iqd': 25000,
      'open_slots': 2,
      'assignment_method': 'instant',
      'distance_m': 850,
      'eligible': true,
      'ineligible_reason': null,
    };
    var booked = false;
    late http.Request bookReq;
    final api = ApiClient(
      baseUrl: 'http://x/api/v1',
      client: MockClient((r) async {
        switch ('${r.method} ${r.url.path}') {
          case 'GET /api/v1/me':
            return json(
              me(
                contexts: [
                  {'key': 'worker', 'type': 'worker', 'name': null, 'verification_status': 'verified'},
                ],
              ),
            );
          case 'GET /api/v1/tasks/feed':
            return json({
              'data': [task],
            });
          case 'GET /api/v1/me/verification':
            return json({'status': 'verified', 'documents': [], 'can_book': true, 'last_decision': null});
          case 'GET /api/v1/tasks/01TASK':
            return json({
              ...task,
              'description': null,
              'sop_summary': 'صوّر الرف قبل وبعد',
              'my_assignment': booked ? {'id': '01A', 'status': 'active'} : null,
              'my_application': null,
              'on_waitlist': false,
              'site_contact': null,
            });
          case 'GET /api/v1/tasks/01TASK/terms':
            return json({
              'terms': {'pay_per_worker_iqd': 25000, 'payment_term': 'end_of_day', 'payment_term_days': null, 'money_handling': 'direct_between_parties'},
              'terms_hash': 'h' * 64,
            });
          case 'POST /api/v1/tasks/01TASK/bookings':
            bookReq = r;
            booked = true;
            return json({'id': '01A', 'status': 'active'}, 201);
          default:
            return json({'data': []});
        }
      }),
    );
    final store = MemoryTokenStore();
    await store.write('token', 'tok');
    final session = Session(api: api, store: store);
    await session.restore();
    await tester.pumpWidget(RafGoApp(session: session));
    await tester.pumpAndSettle();

    expect(find.text('ترتيب رفوف المشروبات'), findsOneWidget);
    expect(find.text('25,000 د.ع'), findsOneWidget);
    expect(find.text('850 م'), findsOneWidget);
    await tester.tap(find.text('ترتيب رفوف المشروبات'));
    await tester.pumpAndSettle();

    expect(find.text('الدفع نهاية يوم الاعتماد'), findsOneWidget);
    expect(find.textContaining('رف كو لا تستلم ولا تحوّل أي مبالغ'), findsOneWidget);
    final book = find.byKey(const Key('book'));
    await tester.scrollUntilVisible(book, 100);
    expect(tester.widget<FilledButton>(book).onPressed, isNull); // must accept the terms first
    await tester.tap(find.byKey(const Key('agree-terms')));
    await tester.pump();
    await tester.tap(book);
    await tester.pumpAndSettle();

    expect(jsonDecode(bookReq.body), {'terms_hash': 'h' * 64});
    expect(bookReq.headers['Idempotency-Key'], matches(RegExp(r'^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$')));
    expect(bookReq.headers['X-RafGo-Context'], 'worker');
    expect(find.text('أنت محجوز في هذه المهمة.'), findsOneWidget);
  });
}
