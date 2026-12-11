import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:rafgo_mobile/app.dart';
import 'package:rafgo_mobile/core/api_client.dart';
import 'package:rafgo_mobile/core/session.dart';
import 'package:rafgo_mobile/features/trust/passport_screen.dart';
import 'package:rafgo_mobile/features/trust/rating_screen.dart';
import 'package:rafgo_mobile/features/trust/referral_screen.dart';
import 'package:rafgo_mobile/l10n/strings.dart';

http.Response json(Object body, [int status = 200]) => http.Response.bytes(
  utf8.encode(jsonEncode(body)),
  status,
  headers: {'content-type': 'application/json; charset=utf-8'},
);

const assignment = '01JASSIGNMENT0000000000001';
const ratingId = '01JRATING00000000000000001';

/// A tiny in-memory backend for the worker trust screens.
class FakeTrust {
  final sent = <Map<String, dynamic>>[];
  Map<String, dynamic>? mine;
  bool applied = false;

  Future<http.Response> handle(http.Request r) async {
    final path = r.url.path.replaceFirst('/api/v1', '');
    final body = r.body.isEmpty ? <String, dynamic>{} : jsonDecode(r.body) as Map<String, dynamic>;
    if (r.method != 'GET') sent.add({'method': r.method, 'path': path, ...body});
    switch ((r.method, path)) {
      case ('GET', '/me/assignments/$assignment/rating'):
        return json(_rating());
      case ('POST', '/me/assignments/$assignment/rating'):
        mine = {'id': '01JMINE0000000000000000001', 'mine': true, 'scores': body['scores'], 'overall': 4.5, 'comment': body['comment']};
        return json(_rating(), 201);
      case ('POST', '/me/disputes'):
        return json({'id': '01JDISPUTE0000000000000001'}, 201);
      case ('GET', '/me/passport'):
        return json({
          'worker': {'name': 'علي حسن', 'member_since': '2026-11'},
          'level': 'trainee',
          'next_level': {'level': 'bronze', 'criteria': {'tasks': 5, 'orientation': true}, 'facts': {'tasks': 2, 'orientation': false}},
          'rating': {'average': null, 'count': 0},
          'reliability': {'score': null, 'counted': <Object>[]}, // PHP sends an empty map as []
          'stats': {'completed': 2},
          'certificates': <Object>[],
          'skills': <Object>[],
          'gamification_enabled': true,
        });
      case ('GET', '/me/referral'):
        return json({'code': 'RG7KQ2', 'program': null, 'applied': applied, 'data': <Object>[]});
      case ('POST', '/me/referral/apply'):
        applied = true;
        return json({'id': 'x', 'status': 'pending', 'referee': '—', 'created_at': '2026-12-11T10:00:00Z'}, 201);
    }
    return json({'status': 404, 'code': 'not_found', 'message': 'غير موجود'}, 404);
  }

  Map<String, dynamic> _rating() => {
    'window_ends_at': '2026-12-20T00:00:00Z',
    'can_rate': mine == null,
    'criteria': ['payment_reliability', 'instruction_clarity'],
    'mine': mine,
    // The organization's rating exists but stays hidden until both sides rate (double-blind).
    'theirs': mine == null
        ? null
        : {'id': ratingId, 'mine': false, 'scores': {'quality': 5}, 'overall': 5.0, 'comment': null},
  };
}

Future<FakeTrust> pump(WidgetTester tester, Widget home) async {
  tester.view.physicalSize = const Size(800, 2000);
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.reset);
  final server = FakeTrust();
  final api = ApiClient(baseUrl: 'http://x/api/v1', client: MockClient(server.handle))
    ..token = 't'
    ..context = 'worker';
  await tester.pumpWidget(
    SessionScope(
      session: Session(api: api, store: MemoryTokenStore()),
      child: MaterialApp(
        locale: const Locale('ar'),
        supportedLocales: const [Locale('ar'), Locale('en')],
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
        home: home,
      ),
    ),
  );
  await tester.pumpAndSettle();
  return server;
}

void main() {
  test('Arabic and English trust strings match', () => expect(missingTranslations(), isEmpty));

  test('every literal tr() key used in the app exists', () {
    final used = <String>{};
    final re = RegExp(r"tr\((?:ctx|context), '([^'$]+)'");
    for (final f in Directory('lib').listSync(recursive: true).whereType<File>().where((f) => f.path.endsWith('.dart'))) {
      used.addAll(re.allMatches(f.readAsStringSync()).map((m) => m.group(1)!));
    }
    expect(used.where((k) => !hasString(k)).toList(), isEmpty);
  });

  testWidgets('worker rates the organization on every criterion, then can appeal the revealed rating (REQ-RAT-001)', (tester) async {
    final server = await pump(tester, const RatingScreen(assignmentId: assignment, title: 'جرد مستودع'));
    expect(find.text('الالتزام بالدفع'), findsOneWidget);
    // Submit stays disabled until every criterion has a star.
    await tester.tap(find.byKey(const Key('star-payment_reliability-4')));
    await tester.pump();
    expect(tester.widget<FilledButton>(find.byKey(const Key('rate-submit'))).onPressed, isNull);
    await tester.tap(find.byKey(const Key('star-instruction_clarity-5')));
    await tester.pump();
    await tester.tap(find.byKey(const Key('rate-submit')));
    await tester.pumpAndSettle();
    expect(server.sent.single['scores'], {'payment_reliability': 4, 'instruction_clarity': 5});
    expect(find.text('تقييمك'), findsOneWidget);

    await tester.tap(find.byKey(const Key('appeal-rating')));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('dispute-reason')), 'التقييم لا يعكس العمل المنجز');
    await tester.tap(find.byKey(const Key('dispute-submit')));
    await tester.pump();
    expect(server.sent.last, {
      'method': 'POST',
      'path': '/me/disputes',
      'type': 'rating_appeal',
      'assignment_id': assignment,
      'reason': 'التقييم لا يعكس العمل المنجز',
      'rating_id': ratingId,
    });
  });

  testWidgets('passport shows level progress and accepts an empty reliability breakdown', (tester) async {
    await pump(tester, const PassportScreen());
    expect(find.text('متدرب'), findsOneWidget);
    expect(find.text('المستوى التالي: برونزي'), findsOneWidget);
    expect(find.text('2 من 5 مهمة مكتملة'), findsOneWidget);
    expect(find.text('لا توجد أحداث محسوبة بعد.'), findsOneWidget);
  });

  testWidgets('referral shows the code and applies a friend code once', (tester) async {
    final server = await pump(tester, const ReferralScreen());
    expect(find.text('RG7KQ2'), findsOneWidget);
    expect(find.textContaining('غير نقدية'), findsOneWidget);
    await tester.enterText(find.byKey(const Key('ref-apply-code')), 'abc123');
    await tester.tap(find.text('تطبيق'));
    await tester.pumpAndSettle();
    expect(server.sent.single, {'method': 'POST', 'path': '/me/referral/apply', 'code': 'ABC123'});
    expect(find.byKey(const Key('ref-apply-code')), findsNothing);
  });
}
