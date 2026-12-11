import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../core/api_client.dart';
import '../../l10n/strings.dart';

/// First step for someone who signed up as a company: create it, then land in the company view.
class CreateCompanyScreen extends StatefulWidget {
  const CreateCompanyScreen({super.key});

  @override
  State<CreateCompanyScreen> createState() => _CreateCompanyScreenState();
}

class _CreateCompanyScreenState extends State<CreateCompanyScreen> {
  final form = GlobalKey<FormState>();
  final legal = TextEditingController();
  final trade = TextEditingController();
  final regNo = TextEditingController();
  final address = TextEditingController();
  String type = 'fmcg_company';
  String? governorate;
  List<Map<String, dynamic>> governorates = const [];
  bool busy = false;
  String? error;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (governorates.isEmpty) {
      SessionScope.of(context).api.get('/meta/governorates').then((r) {
        if (mounted) setState(() => governorates = (r['data'] as List).cast<Map<String, dynamic>>());
      }, onError: (_) {});
    }
  }

  Future<void> _save() async {
    if (!(form.currentState?.validate() ?? false)) return;
    final s = SessionScope.of(context);
    final nav = Navigator.of(context);
    setState(() {
      busy = true;
      error = null;
    });
    try {
      final r = await s.api.post('/organizations', {
        'type': type,
        'legal_name': legal.text.trim(),
        'trade_name': {'ar': trade.text.trim().isEmpty ? legal.text.trim() : trade.text.trim()},
        'governorate_code': governorate,
        if (regNo.text.trim().isNotEmpty) 'registration_number': regNo.text.trim(),
        if (address.text.trim().isNotEmpty) 'address': address.text.trim(),
      });
      await s.loadMe(preferred: 'org:${r['id']}');
      if (nav.canPop()) nav.pop();
    } on ApiException catch (e) {
      setState(() => error = e.errors.values.isNotEmpty ? e.errors.values.first.first : e.message);
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final lang = Localizations.localeOf(context).languageCode;
    String? req(String? v) => (v ?? '').trim().length < 2 ? tr(context, 'co.required') : null;
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'co.create'))),
      body: Form(
        key: form,
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            Text(tr(context, 'co.create_hint')),
            const SizedBox(height: 12),
            DropdownButtonFormField<String>(
              key: const Key('co-type'),
              initialValue: type,
              decoration: InputDecoration(labelText: tr(context, 'co.type')),
              items: [
                for (final t in ['fmcg_company', 'retailer', 'retail_chain']) DropdownMenuItem(value: t, child: Text(tr(context, 'co.type.$t'))),
              ],
              onChanged: (v) => setState(() => type = v!),
            ),
            const SizedBox(height: 12),
            TextFormField(
              key: const Key('co-legal'),
              controller: legal,
              decoration: InputDecoration(labelText: tr(context, 'co.legal')),
              validator: req,
            ),
            const SizedBox(height: 12),
            TextFormField(
              key: const Key('co-trade'),
              controller: trade,
              decoration: InputDecoration(labelText: tr(context, 'co.trade')),
            ),
            const SizedBox(height: 12),
            DropdownButtonFormField<String>(
              key: const Key('co-gov'),
              initialValue: governorate,
              decoration: InputDecoration(labelText: tr(context, 'wiz.governorate')),
              validator: (v) => v == null ? tr(context, 'co.required') : null,
              items: [for (final g in governorates) DropdownMenuItem(value: g['code'] as String, child: Text('${(g['name'] as Map)[lang] ?? (g['name'] as Map)['ar']}'))],
              onChanged: (v) => setState(() => governorate = v),
            ),
            const SizedBox(height: 12),
            TextFormField(
              key: const Key('co-reg'),
              controller: regNo,
              textDirection: TextDirection.ltr,
              decoration: InputDecoration(labelText: tr(context, 'co.reg_no')),
            ),
            const SizedBox(height: 12),
            TextFormField(
              key: const Key('co-address'),
              controller: address,
              decoration: InputDecoration(labelText: tr(context, 'co.address')),
            ),
            if (error != null)
              Padding(
                padding: const EdgeInsets.only(top: 12),
                child: Text(error!, style: TextStyle(color: Theme.of(context).colorScheme.error)),
              ),
            const SizedBox(height: 16),
            FilledButton(key: const Key('co-save'), onPressed: busy ? null : _save, child: Text(tr(context, 'co.create_btn'))),
          ],
        ),
      ),
    );
  }
}
