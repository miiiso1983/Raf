import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:rafgo_mobile/app.dart';
import 'package:rafgo_mobile/core/api_client.dart';
import 'package:rafgo_mobile/core/outbox.dart';
import 'package:rafgo_mobile/core/session.dart';
import 'package:rafgo_mobile/features/worker/worker_profile_wizard.dart';

http.Response json(Object body, [int status = 200]) => http.Response(jsonEncode(body), status, headers: {'content-type': 'application/json; charset=utf-8'});

void main() {
  testWidgets('home location comes from one GPS tap; outside Iraq is refused; manual entry stays available', (tester) async {
    tester.view.physicalSize = const Size(800, 1800);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    addTearDown(() => GeolocatorLocation.impl = null);
    final api = ApiClient(baseUrl: 'http://x/api/v1', client: MockClient((r) async => switch (r.url.path) {
          '/api/v1/meta/governorates' => json({'data': [{'code': 'BGD', 'name': {'ar': 'بغداد', 'en': 'Baghdad'}}]}),
          '/api/v1/meta/skills' => json({'data': []}),
          _ => json({'code': 'not_found', 'message': 'x'}, 404),
        }))
      ..token = 't';
    await tester.pumpWidget(SessionScope(
      session: Session(api: api, store: MemoryTokenStore()),
      child: MaterialApp(
        locale: const Locale('ar'),
        supportedLocales: const [Locale('ar'), Locale('en')],
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
        home: const WorkerProfileWizard(),
      ),
    ));
    await tester.pumpAndSettle();
    await tester.tap(find.text('منطقة العمل'));
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('lat')), findsNothing, reason: 'coordinates are hidden unless asked for');

    GeolocatorLocation.impl = () async => const Fix(51.5, -0.12, 10);
    await tester.tap(find.byKey(const Key('locate')));
    await tester.pumpAndSettle();
    expect(find.textContaining('خارج العراق'), findsOneWidget);

    GeolocatorLocation.impl = () async => const Fix(33.3152, 44.3661, 12);
    await tester.tap(find.byKey(const Key('locate')));
    await tester.pumpAndSettle();
    expect(find.textContaining('تم تحديد الموقع'), findsOneWidget);
    expect(find.textContaining('12'), findsOneWidget);

    await tester.tap(find.byKey(const Key('manual-location')));
    await tester.pumpAndSettle();
    expect(tester.widget<TextFormField>(find.byKey(const Key('lat'))).controller!.text, '33.315200');
  });
}
