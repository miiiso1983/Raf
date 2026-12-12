import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:intl/date_symbol_data_local.dart';
import 'package:material_ui/material_ui.dart';
import 'package:rafgo_mobile/app.dart';
import 'package:rafgo_mobile/core/api_client.dart';
import 'package:rafgo_mobile/core/session.dart';
import 'package:rafgo_mobile/features/business/org_task_screen.dart';
import 'package:rafgo_mobile/features/field/task_products.dart';
import 'package:rafgo_mobile/features/market/waitlist_screen.dart';
import 'package:rafgo_mobile/features/market/work_calendar_screen.dart';
import 'package:rafgo_mobile/l10n/strings.dart';

http.Response json(Object body, [int status = 200]) => http.Response.bytes(utf8.encode(jsonEncode(body)), status, headers: {'content-type': 'application/json; charset=utf-8'});

final png = base64Decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

Future<Session> pump(WidgetTester tester, Widget screen, Future<http.Response> Function(http.Request) handler, {AccountContext? as}) async {
  tester.view.physicalSize = const Size(800, 1800);
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.reset);
  final session = Session(
    api: ApiClient(baseUrl: 'http://x/api/v1', client: MockClient(handler))..token = 't',
    store: MemoryTokenStore(),
  )..active = as;
  await tester.pumpWidget(SessionScope(
    session: session,
    child: AppLocale(
      notifier: ValueNotifier(const Locale('ar')),
      child: MaterialApp(
        locale: const Locale('ar'),
        supportedLocales: const [Locale('ar'), Locale('en')],
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
        home: screen,
      ),
    ),
  ));
  await tester.pumpAndSettle();
  return session;
}

void main() {
  setUpAll(initializeDateFormatting);

  test('calendar days follow Baghdad time and the week starts on Saturday (REQ-ASG-012)', () {
    expect(WorkCalendarScreen.daysOf('2026-12-17T19:00:00Z', '2026-12-17T23:00:00Z'), [DateTime.utc(2026, 12, 17), DateTime.utc(2026, 12, 18)]);
    expect(WorkCalendarScreen.daysOf('2026-12-17T15:00:00Z', '2026-12-17T21:00:00Z'), [DateTime.utc(2026, 12, 17)], reason: 'ends exactly at midnight');
    for (var m = 1; m <= 24; m++) {
      final grid = WorkCalendarScreen.gridOf(DateTime.utc(2026, m));
      expect(grid.first.weekday, DateTime.saturday);
      expect(grid.length % 7, 0);
      expect(grid, containsAll([DateTime.utc(2026, m), DateTime.utc(2026, m + 1, 0)]));
    }
  });

  testWidgets('worker calendar: a night shift shows on both days, and the month is asked for in Baghdad time', (tester) async {
    final asked = <Uri>[];
    await pump(tester, WorkCalendarScreen(today: DateTime.utc(2026, 12, 12)), (r) async {
      asked.add(r.url);
      return json({
        'data': [
          {'id': 'a1', 'status': 'active', 'starts_at': '2026-12-17T19:00:00Z', 'ends_at': '2026-12-17T23:00:00Z', 'task': {'id': 't1', 'title': 'جرد ليلي'}},
        ],
      });
    });
    expect(asked.single.queryParameters, {'from': '2026-11-26T21:00:00.000Z', 'to': '2027-01-01T21:00:00.000Z'});
    expect(find.text(tr(tester.element(find.byType(WorkCalendarScreen)), 'cal.none')), findsOneWidget);
    for (final day in ['2026-12-17', '2026-12-18']) {
      await tester.tap(find.byKey(Key('cal-$day')));
      await tester.pumpAndSettle();
      expect(find.text('جرد ليلي'), findsOneWidget);
    }
    await tester.tap(find.byKey(const Key('cal-next')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('cal-2027-01-31')), findsOneWidget);
    expect(asked, hasLength(2));
  });

  testWidgets('waitlist history: leave only while waiting, open the offer when it came (REQ-ASG-008)', (tester) async {
    final calls = <String>[];
    var left = false;
    Map<String, dynamic> row(String id, String status, [Map<String, dynamic>? offer]) => {
      'status': status, 'joined_at': '2026-12-10T09:00:00Z', 'offer': offer,
      'task': {'id': id, 'title': 'مهمة $id', 'starts_at': '2026-12-20T06:00:00Z', 'ends_at': '2026-12-20T10:00:00Z'},
    };
    await pump(tester, const WaitlistScreen(), (r) async {
      final path = r.url.path.replaceFirst('/api/v1', '');
      calls.add('${r.method} $path');
      if (r.method == 'DELETE') {
        left = true;
        return http.Response('', 204);
      }
      return json({
        'data': [row('W', left ? 'left' : 'waiting'), row('O', 'offered', {'id': 'of1', 'kind': 'waitlist', 'expires_at': '2026-12-12T12:00:00Z'}), row('E', 'expired')],
      });
    });
    expect(find.byKey(const Key('leave-W')), findsOneWidget);
    expect(find.byKey(const Key('leave-O')), findsNothing);
    expect(find.byKey(const Key('offer-O')), findsOneWidget);
    expect(find.byKey(const Key('leave-E')), findsNothing);
    await tester.tap(find.byKey(const Key('leave-W')));
    await tester.pumpAndSettle();
    expect(calls, contains('DELETE /tasks/W/waitlist'));
    expect(find.byKey(const Key('leave-W')), findsNothing);
    expect(find.text('غادرت القائمة'), findsOneWidget);
  });

  testWidgets('planogram: fetched with the sign-in token and the app agent, with a way back after a failure', (tester) async {
    var fail = true;
    late http.Request last;
    await pump(
      tester,
      const Scaffold(
        body: TaskProducts(assignmentId: 'a1', products: [
          {'id': 'p1', 'sku': 'RJ-1', 'name': 'عصير برتقال', 'packaging': null, 'display_instructions': 'الرف الأوسط', 'image_url': null, 'has_planogram': true},
          {'id': 'p2', 'sku': 'RJ-2', 'name': 'عصير تفاح', 'packaging': null, 'display_instructions': null, 'image_url': null, 'has_planogram': false},
        ]),
      ),
      (r) async {
        last = r;
        if (fail) return json({'code': 'resource.not_found', 'message': 'غير موجود'}, 404);
        return http.Response.bytes(png, 200, headers: {'content-type': 'image/png'});
      },
    );
    expect(find.text('الرف الأوسط'), findsOneWidget);
    expect(find.byKey(const Key('planogram-p2')), findsNothing);
    await tester.tap(find.byKey(const Key('planogram-p1')));
    await tester.pumpAndSettle();
    expect(last.url.path, '/api/v1/me/assignments/a1/products/p1/planogram');
    expect(last.headers['Authorization'], 'Bearer t');
    expect(last.headers['User-Agent'], ApiClient.userAgent);
    expect(find.text('غير موجود'), findsOneWidget);
    fail = false;
    await tester.tap(find.text('إعادة المحاولة'));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('planogram-image')), findsOneWidget);
  });

  group('company applications (REQ-ASG-003)', () {
    AccountContext member(List<String> permissions) => AccountContext.fromJson({'key': 'org:O1', 'type': 'organization', 'organization_id': 'O1', 'name': 'شركة', 'permissions': permissions});
    final task = {
      'id': 'T1', 'title': 'مراقبة الأسعار', 'posting_status': 'published', 'assignment_method': 'application', 'starts_at': '2026-12-20T06:00:00Z', 'ends_at': '2026-12-20T10:00:00Z',
      'booked_count': 0, 'required_workers': 2, 'pay_per_worker_iqd': 25000, 'assignments': <Object>[], 'applications_count': 1,
    };

    testWidgets('pick an applicant after confirming; the offer is sent once with a key', (tester) async {
      http.Request? sent;
      await pump(tester, const OrgTaskScreen(orgId: 'O1', taskId: 'T1'), (r) async {
        final path = r.url.path.replaceFirst('/api/v1/organizations/O1/tasks/T1', '');
        if (path == '') return json(task);
        if (path == '/applications/A1/select') {
          sent = r;
          return json({'id': 'of1'}, 201);
        }
        return json({
          'data': [
            {
              'id': 'A1', 'status': sent == null ? 'submitted' : 'selected', 'note': 'أعرف الفرع', 'match_score': 0.82,
              'worker': {'id': 'w1', 'name': 'زينب ح.', 'rating_avg': 4.5, 'rating_count': 8, 'experience_years': 3, 'completed_slots': 12, 'is_new': false, 'skills': <String>[]},
            },
          ],
        });
      }, as: member(['applications.select']));
      await tester.tap(find.byKey(const Key('applications')));
      await tester.pumpAndSettle();
      expect(find.text('أعرف الفرع'), findsOneWidget);
      await tester.tap(find.byKey(const Key('select-A1')));
      await tester.pumpAndSettle();
      expect(sent, isNull, reason: 'asks first');
      await tester.tap(find.byKey(const Key('app-confirm')));
      await tester.pumpAndSettle();
      expect(sent!.headers['Idempotency-Key'], isNotEmpty);
      expect(find.byKey(const Key('app-notice')), findsOneWidget);
      expect(find.byKey(const Key('select-A1')), findsNothing);
    });

    testWidgets('a member without the permission does not see applications', (tester) async {
      await pump(tester, const OrgTaskScreen(orgId: 'O1', taskId: 'T1'), (r) async => json(task), as: member(['tasks.view']));
      expect(find.byKey(const Key('applications')), findsNothing);
    });
  });
}
