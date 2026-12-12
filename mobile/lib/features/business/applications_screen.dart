import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../core/api_client.dart';
import '../../l10n/strings.dart';
import '../../theme/rg_widgets.dart';
import '../shell/status_chip.dart';

/// Promoters who applied to a task, best match first: pick one (they get an offer) or decline (REQ-ASG-003).
class ApplicationsScreen extends StatefulWidget {
  const ApplicationsScreen({super.key, required this.orgId, required this.taskId, required this.open});
  final String orgId;
  final String taskId;

  /// Whether the task still takes people; otherwise the list is read-only.
  final bool open;

  @override
  State<ApplicationsScreen> createState() => _ApplicationsScreenState();
}

class _ApplicationsScreenState extends State<ApplicationsScreen> {
  List<Map<String, dynamic>>? rows;
  Object? loadError;
  String? notice;
  String? error;
  bool busy = false;

  /// One key per application, kept until the server answers, so a lost response never sends a second offer.
  final _keys = <String, String>{};

  String get _base => '/organizations/${widget.orgId}/tasks/${widget.taskId}/applications';

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (rows == null && loadError == null) _load();
  }

  Future<void> _load() async {
    try {
      final r = await SessionScope.of(context).api.get(_base);
      if (!mounted) return;
      setState(() {
        rows = (r['data'] as List).cast<Map<String, dynamic>>();
        loadError = null;
      });
    } on Exception catch (e) {
      if (mounted) setState(() => loadError = e);
    }
  }

  Future<void> _decide(Map<String, dynamic> a, bool select) async {
    final id = a['id'] as String;
    final name = '${(a['worker'] as Map)['name']}';
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text(tr(ctx, select ? 'app.select' : 'app.reject')),
        content: Text(tr(ctx, select ? 'app.select_confirm' : 'app.reject_confirm', {'name': name})),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text(tr(ctx, 'common.back'))),
          FilledButton(key: const Key('app-confirm'), onPressed: () => Navigator.pop(ctx, true), child: Text(tr(ctx, select ? 'app.select' : 'app.reject'))),
        ],
      ),
    );
    if (ok != true || !mounted) return;
    final api = SessionScope.of(context).api;
    final done = tr(context, select ? 'app.selected' : 'app.rejected', {'name': name});
    final failed = tr(context, 'field.failed');
    setState(() {
      busy = true;
      error = notice = null;
    });
    try {
      if (select) {
        await api.postIdempotent('$_base/$id/select', const {}, _keys[id] ??= newIdempotencyKey());
      } else {
        await api.post('$_base/$id/reject');
      }
      _keys.remove(id);
      notice = done;
    } on ApiException catch (e) {
      _keys.remove(id);
      error = e.message;
    } on Exception {
      error = failed;
    }
    if (!mounted) return;
    setState(() => busy = false);
    await _load();
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final list = rows;
    final e = loadError;
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'app.title'))),
      body: list == null
          ? Center(
              child: e == null
                  ? const CircularProgressIndicator()
                  : Column(mainAxisSize: MainAxisSize.min, children: [
                      if (e is ApiException) Text(e.message),
                      TextButton(onPressed: _load, child: Text(tr(context, 'common.retry'))),
                    ]),
            )
          : RefreshIndicator(
              onRefresh: _load,
              child: ListView(
                padding: const EdgeInsets.all(12),
                children: [
                  if (notice != null) Padding(padding: const EdgeInsets.all(8), child: Text(notice!, key: const Key('app-notice'), style: TextStyle(color: theme.colorScheme.primary))),
                  if (error != null) Padding(padding: const EdgeInsets.all(8), child: Text(error!, style: TextStyle(color: theme.colorScheme.error))),
                  if (list.isEmpty) Padding(padding: const EdgeInsets.all(24), child: Center(child: Text(tr(context, 'app.none')))),
                  for (final a in list) _card(context, a),
                ],
              ),
            ),
    );
  }

  Widget _card(BuildContext context, Map<String, dynamic> a) {
    final w = a['worker'] as Map<String, dynamic>;
    final rating = w['rating_avg'] as num?;
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text('${w['name']}', style: const TextStyle(fontWeight: FontWeight.w700)),
            const SizedBox(height: 8),
            Wrap(spacing: 6, runSpacing: 6, children: [
              RgMetaPill(Icons.join_inner, tr(context, 'app.match', {'n': '${((a['match_score'] as num) * 100).round()}'}), color: rgAccentText(context)),
              RgMetaPill(Icons.star_outline_rounded, rating == null ? tr(context, 'app.new') : '${rating.toStringAsFixed(1)} (${w['rating_count']})'),
              RgMetaPill(Icons.work_history_outlined, tr(context, 'app.years', {'n': '${w['experience_years']}'})),
              RgMetaPill(Icons.task_alt, tr(context, 'app.done', {'n': '${w['completed_slots']}'})),
            ]),
            if ((a['note'] ?? '').toString().isNotEmpty) Padding(padding: const EdgeInsets.only(top: 8), child: Text('${a['note']}')),
            const SizedBox(height: 10),
            if (a['status'] == 'submitted' && widget.open)
              Wrap(spacing: 8, children: [
                FilledButton(key: Key('select-${a['id']}'), onPressed: busy ? null : () => _decide(a, true), child: Text(tr(context, 'app.select'))),
                TextButton(key: Key('reject-${a['id']}'), onPressed: busy ? null : () => _decide(a, false), child: Text(tr(context, 'app.reject'))),
              ])
            else
              StatusChip(a['status'] as String),
          ],
        ),
      ),
    );
  }
}
