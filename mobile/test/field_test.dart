import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:rafgo_mobile/app.dart';
import 'package:rafgo_mobile/core/api_client.dart';
import 'package:rafgo_mobile/core/directions.dart';
import 'package:rafgo_mobile/core/outbox.dart';
import 'package:rafgo_mobile/core/session.dart';
import 'package:rafgo_mobile/features/field/work_screen.dart';

http.Response json(Object body, [int status = 200]) =>
    http.Response.bytes(utf8.encode(jsonEncode(body)), status, headers: {'content-type': 'application/json; charset=utf-8'});

class FakeLocation implements LocationSource {
  @override
  Future<Fix> current() async => const Fix(33.3120, 44.4200, 8);
}

class FakeCamera implements CameraSource {
  @override
  Future<List<int>?> take() async => [0xFF, 0xD8, 0xFF, 0xD9];
}

const schema = {
  'sections': [
    {
      'key': 'work',
      'title': {'ar': 'العمل', 'en': 'Work'},
      'fields': [
        {'key': 'facings', 'type': 'number', 'label': {'ar': 'عدد الواجهات'}, 'required': true},
        {'key': 'after_photos', 'type': 'photo', 'category': 'after', 'label': {'ar': 'صور بعد العمل'}, 'required': true, 'min_count': 1},
      ],
    },
  ],
};

/// A tiny in-memory server for one booking; `online` toggles network failures.
class FakeServer {
  String exec = 'booked';
  bool online = true;
  bool refuseGps = true;
  final calls = <String>[];
  final bodies = <String, Object?>{};
  int photos = 0;
  String? onTheWayAt;
  DateTime onTheWayFrom = DateTime.now().subtract(const Duration(minutes: 5));

  Map<String, dynamic> work() => {
        'id': 'A1', 'status': 'active', 'execution_status': exec, 'review_status': exec == 'submitted' ? 'under_review' : 'not_submitted',
        'review_due_at': '2026-12-12T09:00:00+00:00', 'starts_at': '2026-12-11T06:00:00+00:00', 'ends_at': '2026-12-11T10:00:00+00:00',
        'on_the_way_from': onTheWayFrom.toUtc().toIso8601String(), 'timeline': {'on_the_way_at': onTheWayAt},
        'task': {'id': 'T1', 'title': 'ترتيب رفوف المشروبات', 'photo_requirements': [], 'location': {'lat': 33.312, 'lng': 44.42}}, 'sop': schema, 'answers': {}, 'correction': null,
        'evidence': [for (var i = 0; i < photos; i++) {'id': 'E$i', 'category': 'after', 'form_field_key': 'after_photos'}], 'extensions': [],
      };

  Future<http.Response> handle(http.BaseRequest r) async {
    if (!online) throw http.ClientException('offline');
    final key = '${r.method} ${r.url.path.replaceFirst('/api/v1', '')}';
    calls.add(key);
    if (r is http.Request && (r.headers['content-type'] ?? '').contains('json') && r.body.isNotEmpty) bodies[key] = jsonDecode(r.body);
    switch (key) {
      case 'GET /me/assignments/A1':
        return json(work());
      case 'POST /me/assignments/A1/on-the-way':
        onTheWayAt = '2026-12-11T05:10:00+00:00';
        return json({'on_the_way_at': onTheWayAt});
      case 'POST /me/assignments/A1/check-in':
        final b = bodies[key] as Map;
        if (b['method'] == 'gps' && refuseGps) {
          return json({'status': 422, 'code': 'attendance.outside_geofence', 'message': 'أنت على بعد 220 م من موقع المهمة.', 'fallbacks': ['qr', 'supervisor']}, 422);
        }
        exec = 'in_progress';
        return json({'event': 'EV', 'execution_status': exec}, 201);
      case 'POST /me/assignments/A1/photos':
        photos++;
        return json({'id': 'E$photos'}, 201);
      case 'PUT /me/assignments/A1/form':
        return json({'status': 'draft_saved'});
      case 'POST /me/assignments/A1/submit':
        final answers = (bodies[key] as Map)['answers'] as Map;
        if (answers['facings'] == null) {
          return json({'status': 422, 'code': 'work.incomplete', 'message': 'أكمل الحقول والصور المطلوبة قبل الإرسال.', 'fields': {'facings': 'required'}}, 422);
        }
        exec = 'submitted';
        return json({'execution_status': 'submitted', 'review_status': 'under_review'});
      default:
        return json({}, 404);
    }
  }
}

void main() {
  Future<FakeServer> openWork(WidgetTester tester, {DateTime? from}) async {
    final server = FakeServer();
    if (from != null) server.onTheWayFrom = from;
    FieldDevice.store = MemoryOutboxStore();
    final api = ApiClient(baseUrl: 'http://x/api/v1', client: MockClient(server.handle))
      ..token = 't'
      ..context = 'worker';
    await tester.pumpWidget(SessionScope(
      session: Session(api: api, store: MemoryTokenStore()),
      child: const MaterialApp(
        locale: Locale('ar'),
        supportedLocales: [Locale('ar'), Locale('en')],
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
        home: WorkScreen(assignmentId: 'A1'),
      ),
    ));
    await tester.pumpAndSettle();
    return server;
  }

  testWidgets('directions open the task point, and "on my way" is sent once (ADR-075)', (tester) async {
    final opened = <Uri>[];
    final original = Directions.open;
    addTearDown(() => Directions.open = original);
    Directions.open = (u) async {
      opened.add(u);
      return opened.length == 1;
    };
    final server = await openWork(tester);
    await tester.tap(find.byKey(const Key('directions')));
    await tester.pumpAndSettle();
    expect(opened.single.toString(), 'https://www.google.com/maps/dir/?api=1&destination=33.312%2C44.42');
    expect(find.text('تعذّر فتح الخرائط على هذا الهاتف.'), findsNothing);
    await tester.tap(find.byKey(const Key('directions')));
    await tester.pumpAndSettle();
    expect(find.text('تعذّر فتح الخرائط على هذا الهاتف.'), findsOneWidget);

    await tester.tap(find.byKey(const Key('on-the-way')));
    await tester.pumpAndSettle();
    expect(server.calls.where((c) => c == 'POST /me/assignments/A1/on-the-way').length, 1);
    expect(find.byKey(const Key('on-the-way')), findsNothing);
    expect(find.text('بلّغنا الشركة الساعة 08:10 إنك بالطريق'), findsOneWidget);
    expect(find.byKey(const Key('check-in')), findsOneWidget); // still has to check in on arrival
  });

  testWidgets('"on my way" is hidden until its time comes', (tester) async {
    await openWork(tester, from: DateTime.now().add(const Duration(hours: 5)));
    expect(find.byKey(const Key('on-the-way')), findsNothing);
    expect(find.byKey(const Key('directions')), findsOneWidget);
  });

  testWidgets('check-in falls back to QR, photo queues offline and syncs, submit shows field errors', (tester) async {
    final server = FakeServer();
    FieldDevice.location = FakeLocation();
    FieldDevice.camera = FakeCamera();
    final store = MemoryOutboxStore();
    FieldDevice.store = store;
    final api = ApiClient(baseUrl: 'http://x/api/v1', client: MockClient(server.handle))
      ..token = 't'
      ..context = 'worker';
    final session = Session(api: api, store: MemoryTokenStore());
    await tester.pumpWidget(SessionScope(
      session: session,
      child: MaterialApp(
        locale: const Locale('ar'),
        supportedLocales: const [Locale('ar'), Locale('en')],
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
        home: WorkScreen(assignmentId: 'A1', scanQr: (_) async => 'T1.123.sig'),
      ),
    ));
    await tester.pumpAndSettle();

    // GPS refused → the reason and the QR fallback are shown (REQ-ATT-004, REQ-ATT-008).
    await tester.tap(find.byKey(const Key('check-in')));
    await tester.pumpAndSettle();
    expect(find.text('أنت على بعد 220 م من موقع المهمة.'), findsOneWidget);
    expect(find.text('الموقع غير دقيق؟ امسح رمز QR من المسؤول'), findsOneWidget);
    await tester.tap(find.byKey(const Key('scan-qr')));
    await tester.pumpAndSettle();
    final qr = server.bodies['POST /me/assignments/A1/check-in'] as Map;
    expect(qr['method'], 'qr');
    expect(qr['qr_token'], 'T1.123.sig');
    expect(qr['client_uuid'], isNotEmpty);
    expect(find.text('سُجّل حضورك.'), findsOneWidget);

    // No signal: the photo is kept on the phone and shown as pending (REQ-OFF-001).
    server.online = false;
    await tester.ensureVisible(find.byKey(const Key('photo-after_photos')));
    await tester.tap(find.byKey(const Key('photo-after_photos')));
    await tester.pumpAndSettle();
    expect(find.text('لا يوجد اتصال. حُفظ على الهاتف وسيُرسل تلقائياً.'), findsOneWidget);
    expect(find.text('1 عملية بانتظار الإرسال'), findsOneWidget);
    expect(find.text('1 من 1 صور'), findsOneWidget);
    expect(store.saved.single.kind, 'photo');

    // Back online: retry sends it and the banner clears.
    server.online = true;
    await tester.tap(find.descendant(of: find.byKey(const Key('pending-banner')), matching: find.byType(TextButton)));
    await tester.pumpAndSettle();
    expect(server.photos, 1);
    expect(find.byKey(const Key('pending-banner')), findsNothing);
    expect(store.saved, isEmpty);

    // Submitting without the required number: the server's field error is shown under the field.
    await tester.ensureVisible(find.byKey(const Key('submit-work')));
    await tester.tap(find.byKey(const Key('submit-work')));
    await tester.pumpAndSettle();
    expect(find.text('هذا الحقل مطلوب'), findsOneWidget);

    await tester.enterText(find.byKey(const Key('field-facings')), '12');
    await tester.ensureVisible(find.byKey(const Key('submit-work')));
    await tester.tap(find.byKey(const Key('submit-work')));
    await tester.pumpAndSettle();
    expect((server.bodies['POST /me/assignments/A1/submit'] as Map)['answers'], {'facings': 12});
    expect(find.text('عملك قيد المراجعة'), findsOneWidget);
  });
}
