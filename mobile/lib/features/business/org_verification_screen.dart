import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../core/api_client.dart';
import '../../l10n/strings.dart';
import '../shell/status_chip.dart';

/// Company verification request from the phone (owner request), same as the business web portal:
/// complete the legal details, then send them to the RafGo review queue (REQ-VER-004/006).
class OrgVerificationScreen extends StatefulWidget {
  const OrgVerificationScreen({super.key, required this.orgId, this.canSubmit = true});
  final String orgId;
  final bool canSubmit;

  /// Statuses where a new request cannot be sent.
  static const locked = {'verification_pending', 'under_review', 'verified', 'suspended'};

  @override
  State<OrgVerificationScreen> createState() => _OrgVerificationScreenState();
}

class _OrgVerificationScreenState extends State<OrgVerificationScreen> {
  final form = GlobalKey<FormState>();
  final legal = TextEditingController();
  final regNo = TextEditingController();
  final address = TextEditingController();
  final billing = TextEditingController();
  String? status;
  bool loading = true;
  bool busy = false;
  String? error;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (loading && status == null) _load();
  }

  Future<void> _load() async {
    try {
      final o = await SessionScope.of(context).api.get('/organizations/${widget.orgId}');
      if (!mounted) return;
      setState(() {
        legal.text = '${o['legal_name'] ?? ''}';
        regNo.text = '${o['registration_number'] ?? ''}';
        address.text = '${o['address'] ?? ''}';
        billing.text = '${o['billing_email'] ?? ''}';
        status = o['verification_status'] as String?;
        loading = false;
      });
    } on Exception catch (e) {
      if (mounted) {
        setState(() {
          error = e is ApiException ? e.message : '$e';
          loading = false;
        });
      }
    }
  }

  Future<void> _submit() async {
    if (!(form.currentState?.validate() ?? false)) return;
    final s = SessionScope.of(context);
    final nav = Navigator.of(context);
    final messenger = ScaffoldMessenger.of(context);
    final sent = tr(context, 'ov.sent');
    setState(() {
      busy = true;
      error = null;
    });
    try {
      final base = '/organizations/${widget.orgId}';
      await s.api.patch(base, {
        'legal_name': legal.text.trim(),
        'registration_number': regNo.text.trim(),
        'address': address.text.trim(),
        'billing_email': billing.text.trim().isEmpty ? null : billing.text.trim(),
      });
      await s.api.post('$base/verification/submit');
      messenger.showSnackBar(SnackBar(content: Text(sent)));
      await s.loadMe();
      if (nav.canPop()) nav.pop(true);
    } on ApiException catch (e) {
      if (mounted) setState(() => error = e.errors.values.isNotEmpty ? e.errors.values.first.first : e.message);
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final editable = widget.canSubmit && status != null && !OrgVerificationScreen.locked.contains(status);
    String? req(String? v) => (v ?? '').trim().length < 2 ? tr(context, 'co.required') : null;
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'ov.title'))),
      body: loading
          ? const Center(child: CircularProgressIndicator())
          : Form(
              key: form,
              child: ListView(
                padding: const EdgeInsets.all(16),
                children: [
                  if (status != null) Align(alignment: AlignmentDirectional.centerStart, child: StatusChip(status!)),
                  const SizedBox(height: 8),
                  Text(tr(context, editable ? 'ov.hint' : (status == 'verified' ? 'ov.done' : 'ov.waiting'))),
                  const SizedBox(height: 12),
                  TextFormField(key: const Key('ov-legal'), controller: legal, enabled: editable, decoration: InputDecoration(labelText: tr(context, 'ov.legal_name')), validator: req),
                  const SizedBox(height: 8),
                  TextFormField(key: const Key('ov-reg'), controller: regNo, enabled: editable, textDirection: TextDirection.ltr, decoration: InputDecoration(labelText: tr(context, 'ov.registration_number')), validator: req),
                  const SizedBox(height: 8),
                  TextFormField(key: const Key('ov-address'), controller: address, enabled: editable, maxLines: 2, decoration: InputDecoration(labelText: tr(context, 'ov.address')), validator: req),
                  const SizedBox(height: 8),
                  TextFormField(
                    key: const Key('ov-billing'),
                    controller: billing,
                    enabled: editable,
                    keyboardType: TextInputType.emailAddress,
                    textDirection: TextDirection.ltr,
                    decoration: InputDecoration(labelText: tr(context, 'ov.billing_email')),
                    validator: (v) => (v ?? '').trim().isEmpty || RegExp(r'^[^@\s]+@[^@\s]+\.[^@\s]+$').hasMatch(v!.trim()) ? null : tr(context, 'ov.bad_email'),
                  ),
                  if (error != null) Padding(padding: const EdgeInsets.only(top: 12), child: Text(error!, style: TextStyle(color: Theme.of(context).colorScheme.error))),
                  const SizedBox(height: 16),
                  if (editable)
                    FilledButton.icon(
                      key: const Key('ov-submit'),
                      onPressed: busy ? null : _submit,
                      icon: const Icon(Icons.verified_outlined),
                      label: Text(tr(context, 'ov.submit')),
                    ),
                ],
              ),
            ),
    );
  }
}
