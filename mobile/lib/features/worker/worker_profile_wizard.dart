import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../core/api_client.dart';
import '../../core/outbox.dart';
import '../../l10n/strings.dart';

/// Three-step work profile (REQ-WRK-001..004). Saving an identity change sends a verified profile back to review (server rule).
class WorkerProfileWizard extends StatefulWidget {
  const WorkerProfileWizard({super.key});

  @override
  State<WorkerProfileWizard> createState() => _WorkerProfileWizardState();
}

class _WorkerProfileWizardState extends State<WorkerProfileWizard> {
  final _forms = [GlobalKey<FormState>(), GlobalKey<FormState>(), GlobalKey<FormState>()];
  final names = {for (final k in ['first_name', 'father_name', 'grandfather_name', 'family_name']) k: TextEditingController()};
  final experience = TextEditingController(text: '0');
  final lat = TextEditingController();
  final lng = TextEditingController();
  bool locating = false;
  bool manualLocation = false;
  int? accuracyM;
  String? locationError;
  DateTime? birthDate;
  String? gender;
  String transport = 'none';
  String? governorate;
  final skills = <String>{};
  List<Map<String, dynamic>> governorates = const [];
  List<Map<String, dynamic>> skillCatalog = const [];
  int step = 0;
  bool loading = true;
  bool saving = false;
  ApiException? error;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (loading) _load();
  }

  Future<void> _load() async {
    final api = SessionScope.of(context).api;
    final govs = await api.get('/meta/governorates');
    final sk = await api.get('/meta/skills');
    Map<String, dynamic>? p;
    try {
      p = await api.get('/me/worker-profile');
    } on ApiException catch (e) {
      if (e.status != 404) rethrow;
    }
    if (!mounted) return;
    setState(() {
      governorates = (govs['data'] as List).cast<Map<String, dynamic>>();
      skillCatalog = (sk['data'] as List).cast<Map<String, dynamic>>();
      if (p != null) {
        names.forEach((k, c) => c.text = (p![k] ?? '') as String);
        birthDate = DateTime.tryParse('${p['birth_date']}');
        gender = p['gender'] as String?;
        transport = p['transport_mode'] as String;
        governorate = p['governorate_code'] as String?;
        experience.text = '${p['experience_years']}';
        lat.text = '${p['home_location']['lat']}';
        lng.text = '${p['home_location']['lng']}';
        skills.addAll(((p['skills'] as List?) ?? const []).cast<String>());
      }
      loading = false;
    });
  }

  Future<void> _save() async {
    if (!_forms.every((f) => f.currentState?.validate() ?? true)) return;
    final s = SessionScope.of(context);
    final saved = tr(context, 'wiz.saved');
    final messenger = ScaffoldMessenger.of(context);
    final nav = Navigator.of(context);
    setState(() {
      saving = true;
      error = null;
    });
    try {
      await s.api.put('/me/worker-profile', {
        for (final e in names.entries) e.key: e.value.text.trim(),
        'birth_date': birthDate!.toIso8601String().substring(0, 10),
        'gender': gender,
        'governorate_code': governorate,
        'home_location': {'lat': double.parse(lat.text), 'lng': double.parse(lng.text)},
        'transport_mode': transport,
        'experience_years': int.parse(experience.text),
        'skills': skills.toList(),
        'preferred_areas': [
          {'governorate_code': governorate},
        ],
      });
      await s.loadMe(preferred: 'worker');
      messenger.showSnackBar(SnackBar(content: Text(saved)));
      if (nav.canPop()) nav.pop();
    } on ApiException catch (e) {
      setState(() => error = e);
    } finally {
      if (mounted) setState(() => saving = false);
    }
  }

  String? _required(String? v) => (v == null || v.trim().isEmpty) ? '—' : null;
  bool get _hasLocation => _coord(lat.text, 29, 38) == null && _coord(lng.text, 38, 49) == null;

  /// One tap fills the home location from the phone's GPS (owner request); manual entry stays as a fallback.
  Future<void> _locate() async {
    setState(() {
      locating = true;
      locationError = null;
    });
    try {
      final f = await GeolocatorLocation().current();
      if (!mounted) return;
      if (f.lat < 29 || f.lat > 38 || f.lng < 38 || f.lng > 49) {
        setState(() => locationError = tr(context, 'wiz.location_outside'));
        return;
      }
      setState(() {
        lat.text = f.lat.toStringAsFixed(6);
        lng.text = f.lng.toStringAsFixed(6);
        accuracyM = f.accuracyM;
      });
    } catch (_) {
      if (mounted) setState(() => locationError = tr(context, 'wiz.location_failed'));
    } finally {
      if (mounted) setState(() => locating = false);
    }
  }

  String? _coord(String? v, double min, double max) {
    final d = double.tryParse(v ?? '');
    return (d == null || d < min || d > max) ? '$min – $max' : null;
  }

  @override
  Widget build(BuildContext context) {
    final lang = Localizations.localeOf(context).languageCode;
    String label(Map<String, dynamic> m) => '${(m['name'] as Map)[lang] ?? (m['name'] as Map)['ar']}';
    if (loading) return Scaffold(appBar: AppBar(), body: Center(child: Text(tr(context, 'common.loading'))));
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'worker.complete_profile'))),
      body: Stepper(
        currentStep: step,
        onStepTapped: (i) => setState(() => step = i),
        onStepContinue: () {
          if (!(_forms[step].currentState?.validate() ?? true)) return;
          if (step == 0 && birthDate == null) return;
          step < 2 ? setState(() => step++) : _save();
        },
        onStepCancel: step == 0 ? null : () => setState(() => step--),
        controlsBuilder: (context, d) => Padding(
          padding: const EdgeInsets.only(top: 12),
          child: Row(children: [
            FilledButton(key: Key('wiz-next-$step'), onPressed: saving ? null : d.onStepContinue, child: Text(tr(context, step == 2 ? 'common.save' : 'common.next'))),
            const SizedBox(width: 8),
            if (step > 0) TextButton(onPressed: d.onStepCancel, child: Text(tr(context, 'common.back'))),
          ]),
        ),
        steps: [
          Step(
            title: Text(tr(context, 'wiz.personal')),
            isActive: step >= 0,
            content: Form(
              key: _forms[0],
              child: Column(children: [
                for (final e in names.entries)
                  Padding(
                    padding: const EdgeInsets.only(bottom: 8),
                    child: TextFormField(key: Key(e.key), controller: e.value, validator: _required, decoration: InputDecoration(labelText: tr(context, 'wiz.${e.key}'), errorText: error?.field(e.key))),
                  ),
                ListTile(
                  contentPadding: EdgeInsets.zero,
                  title: Text(tr(context, 'wiz.birth_date')),
                  subtitle: Text(birthDate == null ? '—' : birthDate!.toIso8601String().substring(0, 10), textDirection: TextDirection.ltr),
                  trailing: const Icon(Icons.calendar_month),
                  onTap: () async {
                    final now = DateTime.now();
                    final d = await showDatePicker(context: context, firstDate: DateTime(1941), lastDate: now, initialDate: birthDate ?? DateTime(now.year - 20));
                    if (d != null) setState(() => birthDate = d);
                  },
                ),
                if (error?.field('birth_date') != null) Text(error!.field('birth_date')!, style: TextStyle(color: Theme.of(context).colorScheme.error)),
                SegmentedButton<String?>(
                  segments: [
                    ButtonSegment(value: 'male', label: Text(tr(context, 'wiz.male'))),
                    ButtonSegment(value: 'female', label: Text(tr(context, 'wiz.female'))),
                  ],
                  selected: {gender},
                  emptySelectionAllowed: true,
                  onSelectionChanged: (v) => setState(() => gender = v.isEmpty ? null : v.first),
                ),
              ]),
            ),
          ),
          Step(
            title: Text(tr(context, 'wiz.work')),
            isActive: step >= 1,
            content: Form(
              key: _forms[1],
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                TextFormField(
                  controller: experience,
                  keyboardType: TextInputType.number,
                  decoration: InputDecoration(labelText: tr(context, 'wiz.experience')),
                  validator: (v) => (int.tryParse(v ?? '') ?? -1) < 0 ? '0 – 50' : null,
                ),
                const SizedBox(height: 8),
                DropdownButtonFormField<String>(
                  initialValue: transport,
                  decoration: InputDecoration(labelText: tr(context, 'wiz.transport')),
                  items: [for (final m in ['none', 'motorbike', 'car', 'public']) DropdownMenuItem(value: m, child: Text(tr(context, 'wiz.transport.$m')))],
                  onChanged: (v) => setState(() => transport = v!),
                ),
                const SizedBox(height: 12),
                Text(tr(context, 'wiz.skills')),
                Wrap(spacing: 8, children: [
                  for (final s in skillCatalog)
                    FilterChip(
                      label: Text(label(s)),
                      selected: skills.contains(s['key']),
                      onSelected: (on) => setState(() => on ? skills.add(s['key'] as String) : skills.remove(s['key'])),
                    ),
                ]),
              ]),
            ),
          ),
          Step(
            title: Text(tr(context, 'wiz.area')),
            isActive: step >= 2,
            content: Form(
              key: _forms[2],
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                DropdownButtonFormField<String>(
                  key: const Key('governorate'),
                  initialValue: governorate,
                  decoration: InputDecoration(labelText: tr(context, 'wiz.governorate')),
                  validator: _required,
                  items: [for (final g in governorates) DropdownMenuItem(value: g['code'] as String, child: Text(label(g)))],
                  onChanged: (v) => setState(() => governorate = v),
                ),
                const SizedBox(height: 12),
                Text(tr(context, 'wiz.home_location')),
                Text(tr(context, 'wiz.home_location_hint'), style: Theme.of(context).textTheme.bodySmall),
                const SizedBox(height: 8),
                FormField<bool>(
                  key: const Key('home-location'),
                  validator: (_) => _hasLocation ? null : tr(context, 'wiz.location_required'),
                  builder: (field) => Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                    if (_hasLocation)
                      Row(children: [
                        Icon(Icons.check_circle, color: Theme.of(context).colorScheme.primary),
                        const SizedBox(width: 8),
                        Expanded(child: Text(accuracyM == null ? tr(context, 'wiz.location_set') : tr(context, 'wiz.location_set_acc', {'m': '$accuracyM'}))),
                      ]),
                    const SizedBox(height: 8),
                    FilledButton.tonalIcon(
                      key: const Key('locate'),
                      onPressed: locating ? null : () async {
                        await _locate();
                        field.didChange(_hasLocation);
                      },
                      icon: locating ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2)) : const Icon(Icons.my_location),
                      label: Text(tr(context, _hasLocation ? 'wiz.locate_again' : 'wiz.locate')),
                    ),
                    if (locationError != null) Padding(padding: const EdgeInsets.only(top: 6), child: Text(locationError!, style: TextStyle(color: Theme.of(context).colorScheme.error))),
                    if (field.hasError) Padding(padding: const EdgeInsets.only(top: 6), child: Text(field.errorText!, style: TextStyle(color: Theme.of(context).colorScheme.error))),
                    TextButton(
                      key: const Key('manual-location'),
                      onPressed: () => setState(() => manualLocation = !manualLocation),
                      child: Text(tr(context, 'wiz.location_manual')),
                    ),
                    if (manualLocation)
                      Row(children: [
                        Expanded(child: TextFormField(key: const Key('lat'), controller: lat, textDirection: TextDirection.ltr, keyboardType: const TextInputType.numberWithOptions(decimal: true), decoration: InputDecoration(labelText: tr(context, 'wiz.lat')), validator: (v) => _coord(v, 29, 38), onChanged: (_) => setState(() => accuracyM = null))),
                        const SizedBox(width: 8),
                        Expanded(child: TextFormField(key: const Key('lng'), controller: lng, textDirection: TextDirection.ltr, keyboardType: const TextInputType.numberWithOptions(decimal: true), decoration: InputDecoration(labelText: tr(context, 'wiz.lng')), validator: (v) => _coord(v, 38, 49), onChanged: (_) => setState(() => accuracyM = null))),
                      ]),
                  ]),
                ),
                if (error != null && error!.errors.isEmpty) Padding(padding: const EdgeInsets.only(top: 8), child: Text(error!.message, style: TextStyle(color: Theme.of(context).colorScheme.error))),
              ]),
            ),
          ),
        ],
      ),
    );
  }
}
