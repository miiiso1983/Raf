import 'package:intl/intl.dart' show DateFormat;
import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../core/api_client.dart';
import '../../l10n/strings.dart';
import 'map_picker_screen.dart';

/// New task from the phone (owner request): the essentials, saved as a draft or published at once.
/// Advanced options (routes, products, courses, campaigns) stay on the business web portal.
class CreateTaskScreen extends StatefulWidget {
  const CreateTaskScreen({super.key, required this.orgId});
  final String orgId;

  @override
  State<CreateTaskScreen> createState() => _CreateTaskScreenState();
}

class _CreateTaskScreenState extends State<CreateTaskScreen> {
  final form = GlobalKey<FormState>();
  final title = TextEditingController();
  final description = TextEditingController();
  final workers = TextEditingController(text: '1');
  final pay = TextEditingController(text: '25000');
  final placeName = TextEditingController();
  String? serviceType;
  String? template;
  String? branch;
  String method = 'instant';
  String term = 'end_of_day';
  DateTime day = DateTime.now().add(const Duration(days: 1));
  TimeOfDay from = const TimeOfDay(hour: 9, minute: 0);
  TimeOfDay to = const TimeOfDay(hour: 13, minute: 0);
  ({double lat, double lng})? here;
  List<Map<String, dynamic>> services = const [];
  List<Map<String, dynamic>> templates = const [];
  List<Map<String, dynamic>> branches = const [];
  bool loading = true;
  bool busy = false;
  String? error;
  // One key per attempt so a retry after a lost answer cannot create the task twice.
  String idemKey = newIdempotencyKey();

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (loading) _load();
  }

  Future<void> _load() async {
    final api = SessionScope.of(context).api;
    try {
      final r = await Future.wait([
        api.get('/meta/service-types'),
        api.get('/organizations/${widget.orgId}/sop-templates'),
        api.get('/organizations/${widget.orgId}/branches').catchError((_) => <String, dynamic>{'data': []}),
      ]);
      if (!mounted) return;
      setState(() {
        services = (r[0]['data'] as List).cast<Map<String, dynamic>>();
        templates = (r[1]['data'] as List).cast<Map<String, dynamic>>().where((t) => t['latest_version'] != null).toList();
        branches = (r[2]['data'] as List).cast<Map<String, dynamic>>();
        branch = branches.isNotEmpty ? branches.first['id'] as String : null;
        loading = false;
      });
    } on Exception catch (e) {
      if (mounted) {
        setState(() {
          error = '$e';
          loading = false;
        });
      }
    }
  }

  String _name(Object? n) {
    final lang = Localizations.localeOf(context).languageCode;
    return n is Map ? '${n[lang] ?? n['ar'] ?? ''}' : '${n ?? ''}';
  }

  DateTime _at(TimeOfDay t) => DateTime(day.year, day.month, day.day, t.hour, t.minute);

  Future<void> _pickOnMap() async {
    final p = await Navigator.of(context).push<({double lat, double lng})>(
      MaterialPageRoute(builder: (_) => MapPickerScreen(initial: here)),
    );
    if (p != null && mounted) setState(() => here = p);
  }

  Future<void> _save({required bool publish}) async {
    if (!(form.currentState?.validate() ?? false)) return;
    final start = _at(from);
    var end = _at(to);
    if (!end.isAfter(start)) end = end.add(const Duration(days: 1));
    if (branch == null && here == null) {
      setState(() => error = tr(context, 'ct.need_place'));
      return;
    }
    final s = SessionScope.of(context);
    final nav = Navigator.of(context);
    final messenger = ScaffoldMessenger.of(context);
    final doneText = tr(context, publish ? 'ct.published' : 'ct.saved');
    final needsApproval = tr(context, 'ct.needs_approval');
    final notPublished = tr(context, 'ct.saved_not_published');
    setState(() {
      busy = true;
      error = null;
    });
    try {
      final base = '/organizations/${widget.orgId}/tasks';
      final t = await s.api.postIdempotent(base, {
        'title': title.text.trim(),
        'service_type': serviceType,
        'description': description.text.trim().isEmpty ? null : description.text.trim(),
        if (branch != null) 'branch_id': branch,
        if (branch == null && here != null) 'location': {'lat': here!.lat, 'lng': here!.lng},
        if (branch == null && placeName.text.trim().isNotEmpty) 'address': placeName.text.trim(),
        'starts_at': start.toUtc().toIso8601String(),
        'ends_at': end.toUtc().toIso8601String(),
        'required_workers': int.parse(workers.text),
        'pay_per_worker_iqd': int.parse(pay.text.replaceAll(RegExp(r'[^0-9]'), '')),
        'assignment_method': method,
        'payment_term': term,
        if (template != null) 'sop_template_id': template,
      }, idemKey);
      idemKey = newIdempotencyKey();
      if (publish) {
        try {
          final p = await s.api.post('$base/${t['id']}/publish');
          if (p['approval'] != null) {
            messenger.showSnackBar(SnackBar(content: Text(needsApproval)));
            nav.pop(true);
            return;
          }
        } on ApiException catch (e) {
          // Saved as a draft; tell why it could not go live.
          messenger.showSnackBar(SnackBar(content: Text('$notPublished ${e.message}')));
          nav.pop(true);
          return;
        }
      }
      messenger.showSnackBar(SnackBar(content: Text(doneText)));
      nav.pop(true);
    } on ApiException catch (e) {
      setState(() => error = e.errors.values.isNotEmpty ? e.errors.values.first.first : e.message);
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final lang = Localizations.localeOf(context).languageCode;
    String? req(String? v) => (v ?? '').trim().isEmpty ? tr(context, 'co.required') : null;
    String? intIn(String? v, int min, int max) {
      final n = int.tryParse((v ?? '').replaceAll(RegExp(r'[^0-9]'), ''));
      return n == null || n < min || n > max ? '$min – $max' : null;
    }

    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'ct.title'))),
      body: loading
          ? const Center(child: CircularProgressIndicator())
          : Form(
              key: form,
              child: ListView(padding: const EdgeInsets.all(16), children: [
                TextFormField(key: const Key('ct-title'), controller: title, decoration: InputDecoration(labelText: tr(context, 'ct.task_title')), validator: req),
                const SizedBox(height: 12),
                DropdownButtonFormField<String>(
                  key: const Key('ct-service'),
                  initialValue: serviceType,
                  isExpanded: true,
                  decoration: InputDecoration(labelText: tr(context, 'ct.service')),
                  validator: (v) => v == null ? tr(context, 'co.required') : null,
                  items: [for (final s in services) DropdownMenuItem(value: s['key'] as String, child: Text(_name(s['name'])))],
                  onChanged: (v) => setState(() => serviceType = v),
                ),
                const SizedBox(height: 12),
                if (templates.isNotEmpty) ...[
                  DropdownButtonFormField<String?>(
                    key: const Key('ct-template'),
                    initialValue: template,
                    isExpanded: true,
                    decoration: InputDecoration(labelText: tr(context, 'ct.template'), helperText: tr(context, 'ct.template_hint')),
                    items: [
                      DropdownMenuItem<String?>(value: null, child: Text(tr(context, 'ct.no_template'))),
                      for (final t in templates) DropdownMenuItem<String?>(value: t['id'] as String, child: Text(_name(t['name']))),
                    ],
                    onChanged: (v) => setState(() => template = v),
                  ),
                  const SizedBox(height: 12),
                ],
                Text(tr(context, 'ct.place'), style: Theme.of(context).textTheme.titleSmall),
                const SizedBox(height: 6),
                if (branches.isNotEmpty)
                  DropdownButtonFormField<String?>(
                    key: const Key('ct-branch'),
                    initialValue: branch,
                    isExpanded: true,
                    decoration: InputDecoration(labelText: tr(context, 'ct.branch')),
                    items: [
                      for (final b in branches) DropdownMenuItem<String?>(value: b['id'] as String, child: Text(_name(b['name']))),
                      DropdownMenuItem<String?>(value: null, child: Text(tr(context, 'ct.here_instead'))),
                    ],
                    onChanged: (v) => setState(() => branch = v),
                  ),
                if (branch == null) ...[
                  const SizedBox(height: 6),
                  TextFormField(
                    key: const Key('ct-place-name'),
                    controller: placeName,
                    decoration: InputDecoration(labelText: tr(context, 'ct.place_name'), hintText: tr(context, 'ct.place_name_hint')),
                    validator: (v) => branch == null && (v ?? '').trim().isEmpty ? tr(context, 'ct.place_name_required') : null,
                  ),
                  const SizedBox(height: 6),
                  OutlinedButton.icon(
                    key: const Key('ct-pick-map'),
                    onPressed: _pickOnMap,
                    icon: Icon(here == null ? Icons.map_outlined : Icons.check_circle, color: here == null ? null : Colors.green),
                    label: Text(here == null ? tr(context, 'ct.pick_on_map') : tr(context, 'ct.map_picked')),
                  ),
                ],
                const SizedBox(height: 12),
                Text(tr(context, 'ct.when'), style: Theme.of(context).textTheme.titleSmall),
                const SizedBox(height: 6),
                OutlinedButton.icon(
                  key: const Key('ct-day'),
                  icon: const Icon(Icons.event),
                  label: Text(DateFormat('EEEE d MMMM', lang).format(day)),
                  onPressed: () async {
                    final d = await showDatePicker(context: context, initialDate: day, firstDate: DateTime.now(), lastDate: DateTime.now().add(const Duration(days: 180)));
                    if (d != null) setState(() => day = d);
                  },
                ),
                const SizedBox(height: 6),
                Row(children: [
                  Expanded(
                    child: OutlinedButton(
                      key: const Key('ct-from'),
                      onPressed: () async {
                        final t = await showTimePicker(context: context, initialTime: from);
                        if (t != null) setState(() => from = t);
                      },
                      child: Text('${tr(context, 'ct.from')} ${from.format(context)}'),
                    ),
                  ),
                  const SizedBox(width: 8),
                  Expanded(
                    child: OutlinedButton(
                      key: const Key('ct-to'),
                      onPressed: () async {
                        final t = await showTimePicker(context: context, initialTime: to);
                        if (t != null) setState(() => to = t);
                      },
                      child: Text('${tr(context, 'ct.to')} ${to.format(context)}'),
                    ),
                  ),
                ]),
                const SizedBox(height: 12),
                Row(children: [
                  Expanded(
                    child: TextFormField(
                      key: const Key('ct-workers'),
                      controller: workers,
                      keyboardType: TextInputType.number,
                      textDirection: TextDirection.ltr,
                      decoration: InputDecoration(labelText: tr(context, 'ct.workers')),
                      validator: (v) => intIn(v, 1, 200),
                    ),
                  ),
                  const SizedBox(width: 8),
                  Expanded(
                    child: TextFormField(
                      key: const Key('ct-pay'),
                      controller: pay,
                      keyboardType: TextInputType.number,
                      textDirection: TextDirection.ltr,
                      decoration: InputDecoration(labelText: tr(context, 'ct.pay'), suffixText: tr(context, 'ct.iqd')),
                      validator: (v) => intIn(v, 1, 100000000),
                    ),
                  ),
                ]),
                const SizedBox(height: 12),
                DropdownButtonFormField<String>(
                  key: const Key('ct-method'),
                  initialValue: method,
                  isExpanded: true,
                  decoration: InputDecoration(labelText: tr(context, 'ct.method')),
                  items: [for (final m in ['instant', 'application']) DropdownMenuItem(value: m, child: Text(tr(context, 'ct.method.$m')))],
                  onChanged: (v) => setState(() => method = v!),
                ),
                const SizedBox(height: 12),
                DropdownButtonFormField<String>(
                  key: const Key('ct-term'),
                  initialValue: term,
                  isExpanded: true,
                  decoration: InputDecoration(labelText: tr(context, 'ct.term')),
                  items: [for (final m in ['immediate', 'end_of_day', 'weekly', 'biweekly', 'monthly']) DropdownMenuItem(value: m, child: Text(tr(context, 'ct.term.$m')))],
                  onChanged: (v) => setState(() => term = v!),
                ),
                const SizedBox(height: 12),
                TextFormField(key: const Key('ct-desc'), controller: description, maxLines: 4, decoration: InputDecoration(labelText: tr(context, 'ct.description'))),
                if (error != null) Padding(padding: const EdgeInsets.only(top: 12), child: Text(error!, style: TextStyle(color: Theme.of(context).colorScheme.error))),
                const SizedBox(height: 16),
                FilledButton(key: const Key('ct-publish'), onPressed: busy ? null : () => _save(publish: true), child: Text(tr(context, 'ct.publish'))),
                const SizedBox(height: 6),
                OutlinedButton(key: const Key('ct-draft'), onPressed: busy ? null : () => _save(publish: false), child: Text(tr(context, 'ct.draft'))),
              ]),
            ),
    );
  }
}
