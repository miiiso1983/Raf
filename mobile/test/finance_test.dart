import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:rafgo_mobile/app.dart';
import 'package:rafgo_mobile/core/api_client.dart';
import 'package:rafgo_mobile/core/session.dart';
import 'package:rafgo_mobile/features/finance/earnings_screen.dart';

http.Response json(Object body, [int status = 200]) => http.Response.bytes(
  utf8.encode(jsonEncode(body)),
  status,
  headers: {'content-type': 'application/json; charset=utf-8'},
);

/// One receivable of 25,000 with a recorded payment of 25,000 waiting for the worker.
class FakeFinance {
  final sent = <Map<String, dynamic>>[];
  final keys = <String>[];
  Map<String, dynamic>? confirmation;
  bool dispute = false;

  Map<String, dynamic> receivable() => {
    'id': 'R1',
    'status': confirmation == null
        ? 'receipt_confirmation_pending'
        : (confirmation!['outcome'] == 'confirmed_full'
              ? 'paid'
              : 'partially_paid'),
    'total_iqd': 25000,
    'recorded_paid_iqd': 25000,
    'confirmed_paid_iqd': (confirmation?['amount_iqd'] as int?) ?? 0,
    'outstanding_iqd': 25000 - ((confirmation?['amount_iqd'] as int?) ?? 0),
    'unrecorded_iqd': 0,
    'payment_term': 'end_of_day',
    'due_at': '2026-12-11T20:59:00+00:00',
    'overdue': false,
    'dispute_open': dispute,
    'task': {
      'id': 'T1',
      'title': 'ترتيب رفوف المشروبات',
      'starts_at': '2026-12-11T06:00:00+00:00',
      'slot_no': 1,
    },
    'organization': {'name': 'أسواق الرافدين'},
    'lines': [
      {'kind': 'agreed', 'amount_iqd': 25000, 'note': null},
    ],
    'payments': [
      {
        'id': 'P1',
        'amount_iqd': 25000,
        'method': 'cash',
        'paid_on': '2026-12-11',
        'reference': null,
        'voided': false,
        'confirmation': confirmation,
      },
    ],
  };

  Future<http.Response> handle(http.Request r) async {
    final path = r.url.path.replaceFirst('/api/v1', '');
    if (r.method == 'GET' && path == '/me/receivables') {
      final x = receivable();
      return json({
        'data': [x],
        'totals': {
          'expected_iqd': x['outstanding_iqd'],
          'to_confirm': confirmation == null ? 1 : 0,
          'overdue_iqd': 0,
          'received_iqd': x['confirmed_paid_iqd'],
        },
      });
    }
    if (r.method == 'GET' && path == '/me/receivables/R1') {
      return json(receivable());
    }
    if (r.method == 'POST') {
      keys.add(r.headers['Idempotency-Key'] ?? '');
      final b = (jsonDecode(r.body) as Map).cast<String, dynamic>();
      sent.add({'path': path, ...b});
      if (path.endsWith('/confirmations')) {
        confirmation = {
          'outcome': b['outcome'],
          'amount_iqd': b['outcome'] == 'confirmed_partial'
              ? b['amount_iqd']
              : 25000,
          'note': null,
          'at': '2026-12-11T10:00:00Z',
        };
      } else if (path.endsWith('/disputes')) {
        dispute = true;
      }
      return json(receivable(), 201);
    }
    return json({}, 404);
  }
}

Future<FakeFinance> pumpEarnings(WidgetTester tester) async {
  // A tall phone screen so the whole detail page is on stage.
  tester.view.physicalSize = const Size(800, 1800);
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.reset);
  final server = FakeFinance();
  final api =
      ApiClient(baseUrl: 'http://x/api/v1', client: MockClient(server.handle))
        ..token = 't'
        ..context = 'worker';
  await tester.pumpWidget(
    SessionScope(
      session: Session(api: api, store: MemoryTokenStore()),
      child: MaterialApp(
        locale: const Locale('ar'),
        supportedLocales: const [Locale('ar'), Locale('en')],
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
        home: const EarningsScreen(),
      ),
    ),
  );
  await tester.pumpAndSettle();
  return server;
}

void main() {
  testWidgets(
    'earnings list shows what is expected and what waits for confirmation; worker confirms receipt (REQ-FIN-004)',
    (tester) async {
      final server = await pumpEarnings(tester);
      expect(find.text('25,000 د.ع'), findsWidgets);
      expect(find.text('1 دفعات تنتظر تأكيدك'), findsOneWidget);
      expect(find.textContaining('رف كو لا تستلم أموالك'), findsOneWidget);

      await tester.tap(find.byKey(const Key('receivable-R1')));
      await tester.pumpAndSettle();
      expect(find.text('هل استلمت هذا المبلغ؟'), findsOneWidget);
      await tester.tap(find.byKey(const Key('confirm-P1')));
      await tester.pumpAndSettle();
      expect(server.sent.single, {
        'path': '/me/receivables/R1/confirmations',
        'outcome': 'confirmed_full',
        'payment_id': 'P1',
      });
      expect(server.keys.single, matches(RegExp(r'^[0-9a-f-]{36}$')));
      expect(find.text('شكراً، سُجّل تأكيدك.'), findsOneWidget);
      expect(find.text('مدفوع ومؤكَّد'), findsOneWidget);
      expect(find.byKey(const Key('confirm-P1')), findsNothing);
    },
  );

  testWidgets(
    'partial receipt asks for the amount; a dispute needs a real reason',
    (tester) async {
      final server = await pumpEarnings(tester);
      await tester.tap(find.byKey(const Key('receivable-R1')));
      await tester.pumpAndSettle();

      await tester.tap(find.byKey(const Key('partial-P1')));
      await tester.pumpAndSettle();
      await tester.enterText(find.byKey(const Key('dialog-input')), '20,000');
      await tester.tap(find.byKey(const Key('dialog-ok')));
      await tester.pumpAndSettle();
      expect(server.sent.last, {
        'path': '/me/receivables/R1/confirmations',
        'outcome': 'confirmed_partial',
        'payment_id': 'P1',
        'amount_iqd': 20000,
      });
      expect(find.text('أكّدتَ استلام 20,000 د.ع فقط'), findsOneWidget);

      await tester.tap(find.byKey(const Key('open-dispute')));
      await tester.pumpAndSettle();
      await tester.enterText(find.byKey(const Key('dialog-input')), 'قصير');
      await tester.tap(find.byKey(const Key('dialog-ok')));
      await tester.pumpAndSettle();
      expect(find.text('اكتب سبباً أوضح (10 أحرف على الأقل).'), findsOneWidget);
      expect(
        server.sent.where((s) => '${s['path']}'.endsWith('/disputes')),
        isEmpty,
      );

      await tester.tap(find.byKey(const Key('open-dispute')));
      await tester.pumpAndSettle();
      await tester.enterText(
        find.byKey(const Key('dialog-input')),
        'استلمت 20 ألفاً فقط والباقي لم يصل',
      );
      await tester.tap(find.byKey(const Key('dialog-ok')));
      await tester.pumpAndSettle();
      expect(server.sent.last['path'], '/me/receivables/R1/disputes');
      expect(find.text('فُتح النزاع وسيراجعه فريق رف كو.'), findsOneWidget);
      expect(find.byKey(const Key('open-dispute')), findsNothing);
    },
  );
}
