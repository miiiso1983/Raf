import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:rafgo_mobile/app.dart';
import 'package:rafgo_mobile/core/api_client.dart';
import 'package:rafgo_mobile/core/session.dart';
import 'package:rafgo_mobile/features/market/notifications_screen.dart';

http.Response json(Object body, [int status = 200]) =>
    http.Response.bytes(utf8.encode(jsonEncode(body)), status, headers: {'content-type': 'application/json; charset=utf-8'});

void main() {
  // REQ-NTF-001/002: opening a notification marks it read; push kinds can be switched off except the required ones.
  testWidgets('tap marks read, and phone notification kinds can be switched', (tester) async {
    final calls = <String>[];
    var read = false;
    var tasksPush = true;
    final api = ApiClient(
      baseUrl: 'http://x/api/v1',
      client: MockClient((r) async {
        calls.add('${r.method} ${r.url.path}');
        if (r.method == 'POST' && r.url.path == '/api/v1/me/notifications/N1/read') {
          read = true;
          return http.Response('', 204);
        }
        if (r.url.path == '/api/v1/me/notification-preferences') {
          if (r.method == 'PUT') tasksPush = ((jsonDecode(r.body) as Map)['preferences'] as List).first['push'] as bool;
          return json({
            'data': [
              {'category': 'tasks', 'mandatory': false, 'push': tasksPush},
              {'category': 'booking', 'mandatory': true, 'push': true},
            ],
          });
        }
        if (r.url.path == '/api/v1/me/notifications') {
          return json({
            'data': [
              {'id': 'N1', 'type': 'work.submitted', 'data': {}, 'read_at': read ? '2026-12-19 10:00:00' : null, 'created_at': '2026-12-19 09:00:00'},
            ],
            'meta': {'unread': read ? 0 : 1},
          });
        }
        return json({}, 404);
      }),
    );
    final session = Session(api: api, store: MemoryTokenStore());
    await tester.pumpWidget(
      SessionScope(
        session: session,
        child: MaterialApp(
          locale: const Locale('ar'),
          supportedLocales: const [Locale('ar')],
          localizationsDelegates: GlobalMaterialLocalizations.delegates,
          home: const NotificationsScreen(),
        ),
      ),
    );
    await tester.pumpAndSettle();

    expect(find.text('أرسل عامل العمل للمراجعة'), findsOneWidget);
    expect(find.byIcon(Icons.circle), findsOneWidget);
    await tester.tap(find.text('أرسل عامل العمل للمراجعة'));
    await tester.pumpAndSettle();
    expect(read, isTrue);
    expect(find.byIcon(Icons.circle_outlined), findsOneWidget);

    await tester.tap(find.byKey(const Key('notification-settings')));
    await tester.pumpAndSettle();
    expect(find.text('المهام القريبة'), findsOneWidget);
    expect(find.text('إلزامي — لا يمكن إيقافه'), findsOneWidget);
    await tester.tap(find.text('المهام القريبة'));
    await tester.pumpAndSettle();
    expect(tasksPush, isFalse);
    expect(calls, contains('PUT /api/v1/me/notification-preferences'));
  });
}
