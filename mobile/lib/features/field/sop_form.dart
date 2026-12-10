import 'package:material_ui/material_ui.dart';

import '../../l10n/strings.dart';

/// Renders the shared SOP schema (REQ-SOP-005) — the same JSON the server validates. The server stays the final judge;
/// this widget only shows fields, applies `show_if`, and displays the server's per-field errors.
class SopForm extends StatelessWidget {
  const SopForm({
    super.key,
    required this.schema,
    required this.answers,
    required this.photoCounts,
    required this.onChanged,
    required this.onAddPhoto,
    this.errors = const {},
    this.highlight = const [],
    this.enabled = true,
  });

  final Map<String, dynamic> schema;
  final Map<String, dynamic> answers;
  final Map<String, int> photoCounts;
  final void Function(String key, Object? value) onChanged;
  final void Function(Map<String, dynamic> field) onAddPhoto;
  final Map<String, String> errors;

  /// Field keys the reviewer asked to correct.
  final List<String> highlight;
  final bool enabled;

  static bool visible(Map<String, dynamic> f, Map<String, dynamic> answers) {
    final c = f['show_if'] as Map?;
    if (c == null) return true;
    final v = answers[c['field']];
    if (c.containsKey('equals')) return v == c['equals'];
    if (c.containsKey('not_equals')) return v != c['not_equals'];
    if (c.containsKey('in')) return (c['in'] as List).contains(v);
    return true;
  }

  String _label(BuildContext context, Object? m) {
    if (m is! Map) return '';
    return (m[Localizations.localeOf(context).languageCode] ?? m['ar'] ?? '').toString();
  }

  @override
  Widget build(BuildContext context) {
    final sections = ((schema['sections'] as List?) ?? const []).cast<Map<String, dynamic>>();
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        for (final s in sections) ...[
          Padding(
            padding: const EdgeInsets.only(top: 16, bottom: 4),
            child: Text(_label(context, s['title']), style: Theme.of(context).textTheme.titleMedium),
          ),
          for (final f in ((s['fields'] as List?) ?? const []).cast<Map<String, dynamic>>())
            if (visible(f, answers)) _field(context, f),
        ],
      ],
    );
  }

  Widget _field(BuildContext context, Map<String, dynamic> f) {
    final key = f['key'] as String;
    final theme = Theme.of(context);
    final label = '${_label(context, f['label'])}${f['required'] == true ? ' *' : ''}';
    final error = errors[key] != null ? tr(context, 'field.error.${errors[key]}') : null;
    final flagged = highlight.contains(key);
    Widget input;
    switch (f['type']) {
      case 'yes_no':
        input = Row(
          children: [
            for (final v in [true, false])
              Padding(
                padding: const EdgeInsetsDirectional.only(end: 8),
                child: ChoiceChip(
                  key: Key('$key-$v'),
                  label: Text(tr(context, v ? 'field.yes' : 'field.no')),
                  selected: answers[key] == v,
                  onSelected: enabled ? (_) => onChanged(key, v) : null,
                ),
              ),
          ],
        );
      case 'single_choice':
        input = Wrap(
          spacing: 8,
          children: [
            for (final o in ((f['options'] as List?) ?? const []).cast<Map<String, dynamic>>())
              ChoiceChip(
                key: Key('$key-${o['value']}'),
                label: Text(_label(context, o['label'])),
                selected: answers[key] == o['value'],
                onSelected: enabled ? (_) => onChanged(key, o['value']) : null,
              ),
          ],
        );
      case 'multiple_choice':
      case 'checklist':
        final list = ((f['type'] == 'checklist' ? f['items'] : f['options']) as List? ?? const []).cast<Map<String, dynamic>>();
        final current = ((answers[key] as List?) ?? const []).toList();
        input = Column(
          children: [
            for (final o in list)
              CheckboxListTile(
                key: Key('$key-${o['value']}'),
                dense: true,
                contentPadding: EdgeInsets.zero,
                title: Text(_label(context, o['label'])),
                value: current.contains(o['value']),
                onChanged: enabled ? (on) => onChanged(key, on == true ? [...current, o['value']] : current.where((x) => x != o['value']).toList()) : null,
              ),
          ],
        );
      case 'number':
      case 'currency':
      case 'rating':
        input = TextFormField(
          key: Key('field-$key'),
          enabled: enabled,
          initialValue: answers[key]?.toString(),
          keyboardType: const TextInputType.numberWithOptions(decimal: true),
          decoration: InputDecoration(hintText: f['type'] == 'rating' ? '1 – 5' : null, suffixText: f['type'] == 'currency' ? tr(context, 'field.iqd') : null),
          onChanged: (v) => onChanged(key, f['type'] == 'number' ? num.tryParse(v) : int.tryParse(v)),
        );
      case 'date':
      case 'time':
        input = OutlinedButton(
          key: Key('field-$key'),
          onPressed: !enabled
              ? null
              : () async {
                  if (f['type'] == 'date') {
                    final d = await showDatePicker(context: context, firstDate: DateTime(2020), lastDate: DateTime(2100), initialDate: DateTime.now());
                    if (d != null) onChanged(key, d.toIso8601String().substring(0, 10));
                  } else {
                    final t = await showTimePicker(context: context, initialTime: TimeOfDay.now());
                    if (t != null) onChanged(key, '${t.hour.toString().padLeft(2, '0')}:${t.minute.toString().padLeft(2, '0')}');
                  }
                },
          child: Text(answers[key]?.toString() ?? tr(context, 'field.choose')),
        );
      case 'photo':
        final n = photoCounts[key] ?? photoCounts['_${f['category'] ?? 'other'}'] ?? 0;
        final min = (f['min_count'] as int?) ?? (f['required'] == true ? 1 : 0);
        input = Row(
          children: [
            Icon(n >= min ? Icons.check_circle : Icons.photo_camera_outlined, color: n >= min ? theme.colorScheme.primary : null),
            const SizedBox(width: 8),
            Text(tr(context, 'field.photos_count', {'n': '$n', 'min': '$min'})),
            const Spacer(),
            FilledButton.tonalIcon(
              key: Key('photo-$key'),
              onPressed: enabled ? () => onAddPhoto(f) : null,
              icon: const Icon(Icons.photo_camera),
              label: Text(tr(context, 'field.take_photo')),
            ),
          ],
        );
      default: // text, barcode
        input = TextFormField(
          key: Key('field-$key'),
          enabled: enabled,
          initialValue: answers[key]?.toString(),
          maxLines: f['type'] == 'text' ? null : 1,
          onChanged: (v) => onChanged(key, v),
        );
    }
    return Container(
      margin: const EdgeInsets.symmetric(vertical: 6),
      padding: const EdgeInsets.all(10),
      decoration: BoxDecoration(
        borderRadius: BorderRadius.circular(10),
        border: Border.all(color: error != null || flagged ? theme.colorScheme.error : theme.dividerColor),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(label, style: theme.textTheme.bodyLarge?.copyWith(fontWeight: FontWeight.w600)),
          if (flagged) Text(tr(context, 'field.fix_this'), style: TextStyle(color: theme.colorScheme.error)),
          const SizedBox(height: 6),
          input,
          if (error != null)
            Padding(
              padding: const EdgeInsets.only(top: 4),
              child: Text(error, style: TextStyle(color: theme.colorScheme.error)),
            ),
        ],
      ),
    );
  }
}
