import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:rafgo_mobile/app.dart';
import 'package:rafgo_mobile/core/api_client.dart';
import 'package:rafgo_mobile/core/session.dart';
import 'package:rafgo_mobile/features/trust/messages_screen.dart';

void main() {
  testWidgets('a chat can be reported, blocked and unblocked', (tester) async {
    final sent = <String>[];
    var blocked = false;
    Map<String, dynamic> conv() => {'id': 'c1', 'type': 'task', 'status': 'open', 'title': 'مهمة', 'can_block': true, 'blocked': blocked, 'blocked_by_me': blocked};
    http.Response json(Object b, [int s = 200]) => http.Response.bytes(utf8.encode(jsonEncode(b)), s, headers: {'content-type': 'application/json; charset=utf-8'});
    final client = MockClient((r) async {
      final path = r.url.path.replaceFirst('/api/v1', '');
      if (r.method != 'GET') sent.add('${r.method} $path ${r.body}');
      if (path.endsWith('/block')) {
        blocked = r.method == 'PUT';
        return json(conv());
      }
      if (path.endsWith('/report')) return json({'reported': true}, 201);
      return json({'conversation': conv(), 'data': <Object>[]});
    });
    final api = ApiClient(baseUrl: 'http://x/api/v1', client: client)
      ..token = 't'
      ..context = 'worker';
    await tester.pumpWidget(SessionScope(
      session: Session(api: api, store: MemoryTokenStore()),
      child: MaterialApp(
        locale: const Locale('ar'),
        supportedLocales: const [Locale('ar'), Locale('en')],
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
        home: const ChatScreen(conversationId: 'c1', title: 'مهمة'),
      ),
    ));
    await tester.pumpAndSettle();

    await tester.tap(find.byKey(const Key('chat-menu')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('الإبلاغ عن المحادثة'));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('report-fraud')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('report-send')));
    await tester.pumpAndSettle();
    expect(sent.single, allOf(contains('POST /conversations/c1/report'), contains('fraud')));

    await tester.tap(find.byKey(const Key('chat-menu')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('حظر المراسلة'));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('block-confirm')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('chat-input')), findsNothing);
    expect(find.text('حظرت المراسلة مع هذا الطرف.'), findsOneWidget);

    await tester.tap(find.byKey(const Key('chat-menu')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('إلغاء الحظر'));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('chat-input')), findsOneWidget);
  });
}
