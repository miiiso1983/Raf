import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:rafgo_mobile/app.dart';
import 'package:rafgo_mobile/core/api_client.dart';
import 'package:rafgo_mobile/core/session.dart';
import 'package:rafgo_mobile/features/market/worker_shell.dart';

void main() {
  testWidgets('a new booking shows when "My work" is opened, and stays when a later refresh fails', (tester) async {
    var booked = false;
    var offline = false;
    http.Response json(Object b) => http.Response.bytes(utf8.encode(jsonEncode(b)), 200, headers: {'content-type': 'application/json; charset=utf-8'});
    final client = MockClient((r) async {
      if (offline) throw http.ClientException('offline');
      final path = r.url.path.replaceFirst('/api/v1', '');
      if (path == '/me/verification') return json({'status': 'verified', 'can_book': true, 'documents': <Object>[]});
      if (path == '/me/assignments' && booked) {
        return json({
          'data': [
            {
              'id': 'a1',
              'status': 'active',
              'starts_at': '2026-12-25T09:00:00Z',
              'ends_at': '2026-12-25T13:00:00Z',
              'task': {'id': 't1', 'title': 'مهمة محجوزة'},
            },
          ],
        });
      }
      return json({'data': <Object>[]});
    });
    final api = ApiClient(baseUrl: 'http://x/api/v1', client: client)
      ..token = 't'
      ..context = 'worker';
    await tester.pumpWidget(SessionScope(
      session: Session(api: api, store: MemoryTokenStore()),
      child: AppLocale(
        notifier: ValueNotifier(const Locale('ar')),
        child: MaterialApp(
          locale: const Locale('ar'),
          supportedLocales: const [Locale('ar'), Locale('en')],
          localizationsDelegates: GlobalMaterialLocalizations.delegates,
          home: const WorkerShell(),
        ),
      ),
    ));
    await tester.pumpAndSettle();

    booked = true; // the worker books from another tab, after "My work" already loaded
    await tester.tap(find.byIcon(Icons.work_outline));
    await tester.pumpAndSettle();
    expect(find.text('مهمة محجوزة'), findsOneWidget);

    offline = true;
    await tester.tap(find.byIcon(Icons.travel_explore_outlined));
    await tester.pumpAndSettle();
    await tester.tap(find.byIcon(Icons.work_outline));
    await tester.pumpAndSettle();
    expect(find.text('مهمة محجوزة'), findsOneWidget);
  });
}
