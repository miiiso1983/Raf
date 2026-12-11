import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:rafgo_mobile/app.dart';
import 'package:rafgo_mobile/core/api_client.dart';
import 'package:rafgo_mobile/core/session.dart';
import 'package:rafgo_mobile/features/business/create_task_screen.dart';
import 'package:rafgo_mobile/features/business/map_picker_screen.dart';

http.Response json(Object body, [int status = 200]) => http.Response(jsonEncode(body), status, headers: {'content-type': 'application/json; charset=utf-8'});

void main() {
  testWidgets('company creates and publishes a task from the phone, with an idempotency key (owner request)', (tester) async {
    tester.view.physicalSize = const Size(800, 2400);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    final calls = <String>[];
    Map<String, dynamic>? body;
    String? idem;
    const base = '/api/v1/organizations/O1';
    final api = ApiClient(baseUrl: 'http://x/api/v1', client: MockClient((r) async {
      calls.add('${r.method} ${r.url.path}');
      if (r.method == 'POST' && r.url.path == '$base/tasks') {
        body = jsonDecode(r.body) as Map<String, dynamic>;
        idem = r.headers['Idempotency-Key'];
      }
      return switch (r.url.path) {
        '/api/v1/meta/service-types' => json({'data': [{'key': 'shelf_merchandising', 'name': {'ar': 'ترتيب رفوف', 'en': 'Shelf merchandising'}}]}),
        '$base/sop-templates' => json({'data': [{'id': 'S1', 'name': {'ar': 'ترتيب', 'en': 'Merch'}, 'latest_version': 1}]}),
        '$base/branches' => json({'data': [{'id': 'B1', 'name': {'ar': 'فرع الكرادة', 'en': 'Karrada'}}]}),
        '$base/tasks' => json({'id': 'T9', 'posting_status': 'draft'}, 201),
        '$base/tasks/T9/publish' => json({'id': 'T9', 'posting_status': 'published', 'approval': null, 'warnings': []}),
        _ => json({}, 404),
      };
    }))
      ..token = 't'
      ..context = 'org:O1';
    var popped = false;
    await tester.pumpWidget(SessionScope(
      session: Session(api: api, store: MemoryTokenStore()),
      child: MaterialApp(
        locale: const Locale('ar'),
        supportedLocales: const [Locale('ar'), Locale('en')],
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
        home: Builder(
          builder: (context) => Scaffold(
            body: TextButton(
              onPressed: () => Navigator.of(context).push<bool>(MaterialPageRoute(builder: (_) => const CreateTaskScreen(orgId: 'O1'))).then((r) => popped = r == true),
              child: const Text('open'),
            ),
          ),
        ),
      ),
    ));
    await tester.tap(find.text('open'));
    await tester.pumpAndSettle();

    // Nothing is sent until the required fields are filled.
    await tester.tap(find.byKey(const Key('ct-publish')));
    await tester.pumpAndSettle();
    expect(calls.where((c) => c.startsWith('POST')), isEmpty);

    await tester.enterText(find.byKey(const Key('ct-title')), 'ترتيب رفوف المشروبات');
    await tester.tap(find.byKey(const Key('ct-service')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('ترتيب رفوف').last);
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('ct-workers')), '3');
    await tester.enterText(find.byKey(const Key('ct-pay')), '30000');
    await tester.tap(find.byKey(const Key('ct-publish')));
    await tester.pumpAndSettle();

    expect(calls, containsAllInOrder(['POST $base/tasks', 'POST $base/tasks/T9/publish']));
    expect(body!['branch_id'], 'B1');
    expect(body!['required_workers'], 3);
    expect(body!['pay_per_worker_iqd'], 30000);
    expect(body!['service_type'], 'shelf_merchandising');
    expect(DateTime.parse(body!['ends_at'] as String).isAfter(DateTime.parse(body!['starts_at'] as String)), isTrue);
    expect(idem, isNotEmpty);
    expect(popped, isTrue);
  });

  testWidgets('without a branch the company names the place and picks it on the map (owner request, ADR-064)', (tester) async {
    tester.view.physicalSize = const Size(800, 2400);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    MapPickerScreen.tileUrl = null;
    Map<String, dynamic>? body;
    const base = '/api/v1/organizations/O1';
    final api = ApiClient(baseUrl: 'http://x/api/v1', client: MockClient((r) async {
      if (r.method == 'POST' && r.url.path == '$base/tasks') body = jsonDecode(r.body) as Map<String, dynamic>;
      return switch (r.url.path) {
        '/api/v1/meta/service-types' => json({'data': [{'key': 'shelf_merchandising', 'name': {'ar': 'ترتيب رفوف', 'en': 'Shelf merchandising'}}]}),
        '$base/sop-templates' => json({'data': []}),
        '$base/branches' => json({'data': []}),
        '$base/tasks' => json({'id': 'T9', 'posting_status': 'draft'}, 201),
        _ => json({}, 404),
      };
    }))
      ..token = 't'
      ..context = 'org:O1';
    await tester.pumpWidget(SessionScope(
      session: Session(api: api, store: MemoryTokenStore()),
      child: MaterialApp(
        locale: const Locale('ar'),
        supportedLocales: const [Locale('ar'), Locale('en')],
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
        home: const CreateTaskScreen(orgId: 'O1'),
      ),
    ));
    await tester.pumpAndSettle();
    expect(find.text('استخدم موقعي الحالي'), findsNothing);

    await tester.enterText(find.byKey(const Key('ct-title')), 'ترتيب رفوف');
    await tester.tap(find.byKey(const Key('ct-service')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('ترتيب رفوف').last);
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('ct-place-name')), 'هايبر ماركت الكرادة');

    // Saving without a map point is refused.
    await tester.tap(find.byKey(const Key('ct-draft')));
    await tester.pumpAndSettle();
    expect(body, isNull);

    await tester.tap(find.byKey(const Key('ct-pick-map')));
    await tester.pumpAndSettle();
    await tester.tapAt(tester.getCenter(find.byKey(const Key('ct-map'))));
    await tester.pump(const Duration(milliseconds: 500)); // the map waits to rule out a double tap
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('ct-map-confirm')));
    await tester.pumpAndSettle();

    await tester.tap(find.byKey(const Key('ct-draft')));
    await tester.pumpAndSettle();
    expect(body!['address'], 'هايبر ماركت الكرادة');
    expect(body!.containsKey('branch_id'), isFalse);
    final loc = body!['location'] as Map<String, dynamic>;
    expect((loc['lat'] as num).toDouble(), closeTo(33.3, 0.3));
    expect((loc['lng'] as num).toDouble(), closeTo(44.4, 0.3));
  });
}
