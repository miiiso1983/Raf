import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:rafgo_mobile/app.dart';
import 'package:rafgo_mobile/core/api_client.dart';
import 'package:rafgo_mobile/core/session.dart';
import 'package:rafgo_mobile/features/business/approvals_screen.dart';

http.Response json(Object body, [int status = 200]) => http.Response.bytes(
  utf8.encode(jsonEncode(body)),
  status,
  headers: {'content-type': 'application/json; charset=utf-8'},
);

/// Three pending requests; the server decides and removes them from the inbox.
class FakeApprovals {
  final pending = {'A1', 'A2', 'A3'};
  final sent = <Map<String, dynamic>>[];

  Map<String, dynamic> row(String id) => {
    'id': id,
    'status': 'pending',
    'amount_iqd': 100000,
    'current_step': 1,
    'steps_total': 2,
    'can_decide': true,
    'requested_by': {'name': 'سارة'},
    'task': {'title': 'زيارة $id'},
  };

  Future<http.Response> handle(http.Request r) async {
    final path = r.url.path.replaceFirst('/api/v1/organizations/O1', '');
    if (r.method == 'GET' && path == '/approvals') {
      return json({
        'data': [for (final id in pending) row(id)],
        'counts': {'inbox': pending.length},
      });
    }
    final b = (jsonDecode(r.body) as Map).cast<String, dynamic>();
    sent.add({'path': path, ...b});
    if (path == '/approvals/bulk') {
      final ids = (b['ids'] as List).cast<String>();
      pending.removeAll(ids);
      return json({'succeeded': ids.length, 'failed': 0, 'results': []});
    }
    final id = path.split('/')[2];
    if (b['decision'] != 'approve' &&
        ((b['reason'] as String?) ?? '').isEmpty) {
      return json({
        'code': 'approvals.reason_required',
        'message': 'اكتب سبب الرفض أو الإرجاع.',
      }, 422);
    }
    pending.remove(id);
    return json({
      ...row(id),
      'status': b['decision'] == 'approve' ? 'pending' : 'returned',
    });
  }
}

void main() {
  testWidgets(
    'approval center: decide one with a reason, then approve the rest in bulk (REQ-APR-002, AT-42)',
    (tester) async {
      tester.view.physicalSize = const Size(800, 1800);
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.reset);
      final server = FakeApprovals();
      final api =
          ApiClient(
              baseUrl: 'http://x/api/v1',
              client: MockClient(server.handle),
            )
            ..token = 't'
            ..context = 'org:O1';
      await tester.pumpWidget(
        SessionScope(
          session: Session(api: api, store: MemoryTokenStore()),
          child: MaterialApp(
            locale: const Locale('ar'),
            supportedLocales: const [Locale('ar'), Locale('en')],
            localizationsDelegates: GlobalMaterialLocalizations.delegates,
            home: const ApprovalsScreen(orgId: 'O1'),
          ),
        ),
      );
      await tester.pumpAndSettle();
      expect(find.text('زيارة A1'), findsOneWidget);
      expect(find.text('المرحلة 1 من 2'), findsNWidgets(3));

      // Return needs a reason; cancelling the dialog sends nothing.
      await tester.tap(find.byKey(const Key('return-A1')));
      await tester.pumpAndSettle();
      expect(find.text('إلغاء'), findsOneWidget);
      await tester.tap(find.text('إلغاء'));
      await tester.pumpAndSettle();
      expect(server.sent, isEmpty);

      await tester.tap(find.byKey(const Key('return-A1')));
      await tester.pumpAndSettle();
      await tester.enterText(
        find.byKey(const Key('dialog-input')),
        'غيّر الفرع',
      );
      await tester.tap(find.byKey(const Key('dialog-ok')));
      await tester.pumpAndSettle();
      expect(server.sent.single, {
        'path': '/approvals/A1/decision',
        'decision': 'return',
        'reason': 'غيّر الفرع',
      });
      expect(find.text('أُعيد الطلب للتصحيح.'), findsOneWidget);
      expect(find.text('زيارة A1'), findsNothing);

      await tester.tap(find.byKey(const Key('approve-all')));
      await tester.pumpAndSettle();
      expect(server.sent.last['path'], '/approvals/bulk');
      expect((server.sent.last['ids'] as List).toSet(), {'A2', 'A3'});
      expect(find.text('تم: 2، تعذّر: 0'), findsOneWidget);
      expect(find.text('لا توجد طلبات بانتظار قرارك.'), findsOneWidget);
    },
  );
}
