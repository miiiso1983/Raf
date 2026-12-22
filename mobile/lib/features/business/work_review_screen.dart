import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../core/api_client.dart';
import '../../l10n/strings.dart';
import '../market/market_format.dart';
import '../shell/status_chip.dart';

/// One promoter's work on a task: arrival, proof photos, form answers and alerts; approve, ask for a correction or reject.
class WorkReviewScreen extends StatefulWidget {
  const WorkReviewScreen({super.key, required this.orgId, required this.taskId, required this.assignmentId});
  final String orgId;
  final String taskId;
  final String assignmentId;

  @override
  State<WorkReviewScreen> createState() => _WorkReviewScreenState();
}

class _WorkReviewScreenState extends State<WorkReviewScreen> {
  Map<String, dynamic>? w;
  String? error;
  bool busy = false;

  String get _base => '/organizations/${widget.orgId}/tasks/${widget.taskId}/assignments/${widget.assignmentId}';

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (w == null && error == null) _load();
  }

  Future<void> _load() async {
    try {
      final r = await SessionScope.of(context).api.get(_base);
      if (mounted) setState(() => w = r);
    } on Exception catch (e) {
      if (mounted) setState(() => error = '$e');
    }
  }

  Future<void> _act(String path, Map<String, dynamic> body, String doneKey) async {
    final messenger = ScaffoldMessenger.of(context);
    final done = tr(context, doneKey);
    setState(() => busy = true);
    try {
      await SessionScope.of(context).api.post('$_base$path', {'review_version': w!['review_version'], ...body});
      messenger.showSnackBar(SnackBar(content: Text(done)));
      await _load();
    } on ApiException catch (e) {
      messenger.showSnackBar(SnackBar(content: Text(e.errors.values.isNotEmpty ? e.errors.values.first.first : e.message)));
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  List<Map<String, dynamic>> get _fields => [
    for (final s in ((w!['sop'] as Map?)?['sections'] as List? ?? const []).cast<Map<String, dynamic>>()) ...(s['fields'] as List).cast<Map<String, dynamic>>(),
  ];

  Future<void> _decide(bool reject) async {
    final reason = TextEditingController();
    final items = <String>{};
    final fields = _fields;
    final ok = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setSheet) => Padding(
          padding: EdgeInsets.fromLTRB(16, 16, 16, MediaQuery.of(ctx).viewInsets.bottom + 16),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(tr(ctx, reject ? 'co.reject' : 'co.correct'), style: Theme.of(ctx).textTheme.titleMedium),
              if (!reject) ...[
                const SizedBox(height: 8),
                Text(tr(ctx, 'co.correct_what')),
                for (final f
                    in fields.isEmpty
                        ? [
                            {
                              'key': 'after_photos',
                              'label': {'ar': tr(ctx, 'co.after_photos'), 'en': tr(ctx, 'co.after_photos')},
                            },
                          ]
                        : fields)
                  CheckboxListTile(
                    dense: true,
                    value: items.contains(f['key']),
                    title: Text(_label(ctx, f['label'])),
                    onChanged: (v) => setSheet(() => v == true ? items.add(f['key'] as String) : items.remove(f['key'])),
                  ),
              ],
              const SizedBox(height: 8),
              TextField(
                key: const Key('decision-reason'),
                controller: reason,
                maxLines: 3,
                decoration: InputDecoration(labelText: tr(ctx, 'co.reason')),
              ),
              const SizedBox(height: 12),
              FilledButton(key: const Key('decision-send'), onPressed: () => Navigator.pop(ctx, true), child: Text(tr(ctx, 'co.send'))),
            ],
          ),
        ),
      ),
    );
    if (ok != true) return;
    if (reject) {
      await _act('/reject', {'reason': reason.text}, 'co.rejected');
    } else {
      await _act('/request-correction', {'reason': reason.text, 'items': items.toList()}, 'co.correction_sent');
    }
  }

  String _label(BuildContext context, Object? l) {
    final lang = Localizations.localeOf(context).languageCode;
    return l is Map ? '${l[lang] ?? l['ar'] ?? ''}' : '${l ?? ''}';
  }

  String _answer(BuildContext context, Map<String, dynamic> f, Object? v) {
    if (v == null) return '—';
    final opts = [...((f['options'] as List?) ?? const []), ...((f['items'] as List?) ?? const [])].cast<Map>();
    String one(Object? x) => _label(context, opts.where((o) => o['value'] == x).firstOrNull?['label'] ?? x);
    if (v is List) return v.map(one).join('، ');
    if (v is bool) return tr(context, v ? 'co.yes' : 'co.no');
    return one(v);
  }

  String _time(String? iso) => iso == null ? '—' : TimeOfDay.fromDateTime(baghdad(iso)).format(context);

  @override
  Widget build(BuildContext context) {
    final d = w;
    final theme = Theme.of(context);
    if (d == null) {
      return Scaffold(
        appBar: AppBar(),
        body: Center(child: error == null ? const CircularProgressIndicator() : Text(error!)),
      );
    }
    final evidence = (d['evidence'] as List).cast<Map<String, dynamic>>();
    final answers = (d['answers'] as Map?)?.cast<String, dynamic>() ?? const {};
    final timeline = (d['timeline'] as Map?)?.cast<String, dynamic>() ?? const {};
    final attendance = (d['attendance'] as List).cast<Map<String, dynamic>>();
    final alerts = (d['alerts'] as List).cast<Map<String, dynamic>>();
    final canReview = d['review_status'] == 'under_review';
    return Scaffold(
      appBar: AppBar(title: Text('${(d['worker'] as Map?)?['name'] ?? ''}')),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Text('${(d['task'] as Map)['title']}', style: theme.textTheme.titleMedium),
          const SizedBox(height: 6),
          Wrap(spacing: 6, children: [StatusChip(d['execution_status'] as String), StatusChip(d['review_status'] as String)]),
          const SizedBox(height: 10),
          Card(
            child: Padding(
              padding: const EdgeInsets.all(14),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(tr(context, 'co.timeline'), style: theme.textTheme.titleSmall),
                  const SizedBox(height: 6),
                  if (timeline['on_the_way_at'] != null) _kv(tr(context, 'co.on_the_way'), _time(timeline['on_the_way_at'] as String?)),
                  _kv(tr(context, 'co.arrived'), _time(timeline['arrived_at'] as String?)),
                  _kv(tr(context, 'co.started'), _time(timeline['work_started_at'] as String?)),
                  _kv(tr(context, 'co.submitted'), _time(timeline['submitted_at'] as String?)),
                  for (final a in attendance.take(2))
                    _kv(tr(context, 'co.checkin'), a['within_geofence'] == true ? tr(context, 'co.in_place', {'m': '${a['distance_m']}'}) : tr(context, 'co.out_place', {'m': '${a['distance_m']}'})),
                ],
              ),
            ),
          ),
          if (alerts.isNotEmpty)
            Card(
              color: theme.colorScheme.errorContainer,
              child: Padding(
                padding: const EdgeInsets.all(12),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    for (final a in alerts)
                      Row(
                        children: [
                          const Icon(Icons.warning_amber, size: 18),
                          const SizedBox(width: 6),
                          Expanded(child: Text(_label(context, a['message']))),
                        ],
                      ),
                  ],
                ),
              ),
            ),
          const SizedBox(height: 8),
          Text('${tr(context, 'co.photos')} (${evidence.length})', style: theme.textTheme.titleMedium),
          const SizedBox(height: 6),
          if (evidence.isEmpty) Text(tr(context, 'co.no_photos')),
          GridView.count(
            crossAxisCount: 3,
            shrinkWrap: true,
            physics: const NeverScrollableScrollPhysics(),
            mainAxisSpacing: 6,
            crossAxisSpacing: 6,
            children: [
              for (final e in evidence)
                InkWell(
                  key: Key('photo-${e['id']}'),
                  onTap: () => showDialog<void>(
                    context: context,
                    builder: (_) => Dialog(
                      child: InteractiveViewer(
                        child: Image.network(
                          '${e['url']}',
                          fit: BoxFit.contain,
                          errorBuilder: (_, _, _) => const Padding(padding: EdgeInsets.all(24), child: Icon(Icons.broken_image)),
                        ),
                      ),
                    ),
                  ),
                  child: Stack(
                    fit: StackFit.expand,
                    children: [
                      ClipRRect(
                        borderRadius: BorderRadius.circular(10),
                        child: Image.network(
                          '${e['url']}',
                          fit: BoxFit.cover,
                          errorBuilder: (_, _, _) => Container(color: theme.colorScheme.surfaceContainerHighest, child: const Icon(Icons.image_outlined)),
                        ),
                      ),
                      PositionedDirectional(
                        start: 4,
                        bottom: 4,
                        child: Container(
                          padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 2),
                          decoration: BoxDecoration(color: Colors.black54, borderRadius: BorderRadius.circular(8)),
                          child: Text(tr(context, 'co.cat_${e['category']}'), style: const TextStyle(color: Colors.white, fontSize: 11)),
                        ),
                      ),
                    ],
                  ),
                ),
            ],
          ),
          const SizedBox(height: 12),
          if (_fields.where((f) => f['type'] != 'photo').isNotEmpty) ...[
            Text(tr(context, 'co.answers'), style: theme.textTheme.titleMedium),
            Card(
              child: Column(
                children: [
                  for (final f in _fields.where((f) => f['type'] != 'photo')) ListTile(dense: true, title: Text(_label(context, f['label'])), subtitle: Text(_answer(context, f, answers[f['key']]))),
                ],
              ),
            ),
          ],
          const SizedBox(height: 12),
          if (canReview) ...[
            FilledButton.icon(key: const Key('approve'), onPressed: busy ? null : () => _act('/approve', {}, 'co.approved'), icon: const Icon(Icons.check), label: Text(tr(context, 'co.approve'))),
            const SizedBox(height: 6),
            OutlinedButton.icon(key: const Key('correct'), onPressed: busy ? null : () => _decide(false), icon: const Icon(Icons.edit_note), label: Text(tr(context, 'co.correct'))),
            TextButton.icon(
              key: const Key('reject'),
              onPressed: busy ? null : () => _decide(true),
              icon: Icon(Icons.block, color: theme.colorScheme.error),
              label: Text(tr(context, 'co.reject'), style: TextStyle(color: theme.colorScheme.error)),
            ),
          ],
        ],
      ),
    );
  }

  Widget _kv(String k, String v) => Padding(
    padding: const EdgeInsets.symmetric(vertical: 2),
    child: Row(
      children: [
        Expanded(child: Text(k)),
        Text(v, style: const TextStyle(fontWeight: FontWeight.w600)),
      ],
    ),
  );
}
