import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:rafgo_mobile/app.dart';
import 'package:rafgo_mobile/core/api_client.dart';
import 'package:rafgo_mobile/core/session.dart';
import 'package:rafgo_mobile/features/business/map_picker_screen.dart';
import 'package:rafgo_mobile/features/market/feed_filters.dart';

http.Response json(Object body, [int status = 200]) => http.Response.bytes(utf8.encode(jsonEncode(body)), status, headers: {'content-type': 'application/json; charset=utf-8'});

Map<String, dynamic> task(String id, double lat, double lng, {int pay = 25000}) => {
  'id': id,
  'title': 'مهمة $id',
  'organization': {'name': {'ar': 'شركة'}, 'verified': true},
  'location': {'lat': lat, 'lng': lng},
  'starts_at': '2026-12-24T07:00:00+00:00',
  'ends_at': '2026-12-24T09:00:00+00:00',
  'pay_per_worker_iqd': pay,
  'open_slots': 1,
  'is_urgent': false,
  'distance_m': 1200,
  'eligible': true,
};

/// Opens the worker app on the feed; [feed] answers each feed request.
Future<List<Uri>> openFeed(WidgetTester tester, Map<String, dynamic> Function(Uri) feed) async {
  tester.view.physicalSize = const Size(800, 1800);
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.reset);
  final asked = <Uri>[];
  final api = ApiClient(
    baseUrl: 'http://x/api/v1',
    client: MockClient((r) async {
      switch (r.url.path) {
        case '/api/v1/me':
          return json({
            'id': '01J', 'phone': '+9647701112233', 'full_name_ar': 'علي', 'full_name_en': null, 'locale': 'ar', 'mfa_enabled': false, 'is_platform_staff': false,
            'contexts': [{'key': 'worker', 'type': 'worker', 'name': null, 'verification_status': 'verified'}],
          });
        case '/api/v1/tasks/feed':
          asked.add(r.url);
          return json(feed(r.url));
        case '/api/v1/meta/service-types':
          return json({'data': [{'key': 'promotion', 'name': {'ar': 'ترويج ومبيعات', 'en': 'Promotion'}}, {'key': 'price_check', 'name': {'ar': 'مراقبة الأسعار', 'en': 'Price check'}}]});
        case '/api/v1/me/verification':
          return json({'status': 'verified', 'documents': [], 'can_book': true, 'last_decision': null});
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
  return asked;
}

void main() {
  setUp(() => MapPickerScreen.tileUrl = null);

  test('filter days follow the Baghdad calendar', () {
    final lateEvening = DateTime.utc(2026, 12, 31, 22);   // already 1 January in Baghdad
    expect(const FeedFilters().path(now: lateEvening), '/tasks/feed');
    expect(const FeedFilters(day: FeedDay.today).path(now: lateEvening), '/tasks/feed?day_from=2027-01-01&day_to=2027-01-01');
    expect(const FeedFilters(day: FeedDay.tomorrow).path(now: lateEvening), '/tasks/feed?day_from=2027-01-02&day_to=2027-01-02');
    expect(const FeedFilters(day: FeedDay.week).path(now: lateEvening), '/tasks/feed?day_from=2027-01-01&day_to=2027-01-07');
    expect(FeedFilters(day: FeedDay.date, date: DateTime.utc(2027, 2, 3)).path(now: lateEvening), '/tasks/feed?day_from=2027-02-03&day_to=2027-02-03');
  });

  testWidgets('chosen filters are sent to the server and can be cleared', (tester) async {
    final asked = await openFeed(tester, (u) => u.query.isEmpty
        ? {'data': [task('A', 33.31, 44.42)], 'meta': {'radius_m': 15000, 'wider': null}}
        : {'data': [], 'meta': {'radius_m': 30000, 'wider': null}});
    await tester.tap(find.byKey(const Key('feed-filter')));
    await tester.pumpAndSettle();
    expect(tester.widget<ChoiceChip>(find.byKey(const Key('distance-15000'))).selected, isTrue, reason: 'the server default is shown');
    for (final k in ['pay-25000', 'day-today', 'distance-30000', 'service-promotion', 'service-price_check']) {
      await tester.ensureVisible(find.byKey(Key(k)));
      await tester.tap(find.byKey(Key(k)));
      await tester.pumpAndSettle();
    }
    await tester.tap(find.byKey(const Key('filter-apply')));
    await tester.pumpAndSettle();

    final q = asked.last.queryParametersAll;
    expect(q['min_pay_iqd'], ['25000']);
    expect(q['radius_m'], ['30000']);
    expect(q['day_from'], q['day_to']);
    expect(q['service_types[]'], ['price_check', 'promotion']);
    expect(find.text('4'), findsOneWidget, reason: 'the button counts active filters');
    expect(find.text('لا توجد مهام تطابق التصفية.'), findsOneWidget);
    expect(find.byKey(const Key('feed-widen')), findsNothing);

    await tester.tap(find.byKey(const Key('feed-clear')));
    await tester.pumpAndSettle();
    expect(asked.last.query, isEmpty);
    expect(find.text('مهمة A'), findsOneWidget);
  });

  testWidgets('no nearby tasks: offers the wider distance and loads it', (tester) async {
    final asked = await openFeed(tester, (u) => u.queryParameters['radius_m'] == '30000'
        ? {'data': [task('FAR', 33.54, 44.42)], 'meta': {'radius_m': 30000, 'wider': null}}
        : {'data': [], 'meta': {'radius_m': 15000, 'wider': {'radius_m': 30000, 'count': 1}}});
    expect(find.text('المهام المتاحة ضمن 30 كم: 1'), findsOneWidget);
    await tester.tap(find.byKey(const Key('feed-widen')));
    await tester.pumpAndSettle();
    expect(asked.last.queryParameters, {'radius_m': '30000'});
    expect(find.text('مهمة FAR'), findsOneWidget);
  });

  testWidgets('map: pins show pay, a shared place lists its tasks, overlapping pins zoom in', (tester) async {
    await openFeed(tester, (_) => {
      'data': [task('A', 33.30, 44.30), task('B', 33.40, 44.50, pay: 40000), task('C', 33.40, 44.50, pay: 60000), task('D', 33.3003, 44.3003)],
      'meta': {'radius_m': 15000, 'wider': null},
    });
    await tester.tap(find.text('خريطة'));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('feed-map')), findsOneWidget);
    expect(find.text('مهام: 2'), findsNWidgets(2));

    await tester.tap(find.byKey(const Key('pin-B')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('map-task-B')), findsOneWidget);
    expect(find.byKey(const Key('map-task-C')), findsOneWidget);

    await tester.tapAt(tester.getCenter(find.byKey(const Key('feed-map'))));   // an empty spot closes the list
    await tester.pumpAndSettle(const Duration(milliseconds: 400));   // the map waits to rule out a double tap
    expect(find.byKey(const Key('map-task-B')), findsNothing);

    await tester.tap(find.byKey(const Key('pin-A')));
    await tester.pumpAndSettle();
    expect(find.text('25 ألف'), findsNWidgets(2), reason: 'A and D are apart after zooming in');
  });
}
