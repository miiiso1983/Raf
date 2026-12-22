import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:rafgo_mobile/features/market/company_trust.dart';
import 'package:rafgo_mobile/l10n/strings.dart';

Map<String, dynamic> task(Object? rating, Object? payment) => {
  'organization': {'name': {'ar': 'شركة'}, 'verified': true, 'rating': ?rating, 'payment': ?payment},
};

Future<void> pump(WidgetTester tester, Map<String, dynamic> t) => tester.pumpWidget(
  MaterialApp(
    locale: const Locale('ar'),
    supportedLocales: const [Locale('ar'), Locale('en')],
    localizationsDelegates: GlobalMaterialLocalizations.delegates,
    home: Scaffold(
      body: ListView(children: [CompanyTrustPills(task: t), CompanyTrustSection(task: t)]),
    ),
  ),
);

void main() {
  testWidgets('shows rating, on-time share and usual days', (tester) async {
    await pump(tester, task({'average': 4.6, 'count': 12}, {'sample': 24, 'on_time_pct': 92, 'typical_days': 2}));
    expect(find.text('4.6 (12)'), findsOneWidget);
    expect(find.text('دفع بالموعد 92%'), findsOneWidget);
    expect(find.text('تقييم العمال للشركة: 4.6 من 5 (عدد التقييمات: 12)'), findsOneWidget);
    expect(find.text('دفعت بالموعد: 92% (عدد المستحقات: 24)'), findsOneWidget);
    expect(find.text('تدفع عادةً خلال يومين من الموافقة على العمل'), findsOneWidget);
  });

  testWidgets('a new company is described as new, never as bad', (tester) async {
    await pump(tester, task({'average': null, 'count': 0}, {'sample': 1, 'on_time_pct': null, 'typical_days': null}));
    expect(find.text('سجل الدفع قليل'), findsOneWidget);
    expect(find.text('لا توجد تقييمات من العمال بعد'), findsOneWidget);
    expect(find.text('لا توجد مدفوعات كافية بعد للحكم على سرعة الدفع'), findsOneWidget);
    expect(find.textContaining('%'), findsNothing);
  });

  testWidgets('no usual time when most work is unpaid, and nothing from an older server', (tester) async {
    await pump(tester, task(null, {'sample': 5, 'on_time_pct': 20, 'typical_days': null}));
    expect(find.text('دفعت بالموعد: 20% (عدد المستحقات: 5)'), findsOneWidget);
    expect(find.textContaining('تدفع عادةً'), findsNothing);
    await pump(tester, task(null, null));
    expect(find.byKey(const Key('company-trust')), findsNothing);
  });

  test('every trust string is translated', () => expect(missingTranslations(), isEmpty));
}
