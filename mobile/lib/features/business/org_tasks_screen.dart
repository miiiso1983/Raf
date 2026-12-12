import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../l10n/strings.dart';
import '../../theme/rg_widgets.dart';
import '../market/market_format.dart';
import '../shell/status_chip.dart';
import 'create_task_screen.dart';
import 'org_task_screen.dart';

/// The company's tasks, newest first, filterable by status (owner request: follow tasks from the phone).
class OrgTasksScreen extends StatefulWidget {
  const OrgTasksScreen({super.key, required this.orgId});
  final String orgId;

  @override
  State<OrgTasksScreen> createState() => _OrgTasksScreenState();
}

class _OrgTasksScreenState extends State<OrgTasksScreen> {
  static const statuses = ['published', 'filled', 'in_execution', 'completed', 'draft', 'cancelled'];
  List<Map<String, dynamic>>? tasks;
  String? status;
  String? error;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (tasks == null && error == null) _load();
  }

  Future<void> _load() async {
    try {
      final r = await SessionScope.of(context).api.get('/organizations/${widget.orgId}/tasks');
      if (mounted) setState(() => tasks = (r['data'] as List).cast<Map<String, dynamic>>());
    } on Exception catch (e) {
      if (mounted) setState(() => error = '$e');
    }
  }

  @override
  Widget build(BuildContext context) {
    final shown = (tasks ?? const <Map<String, dynamic>>[]).where((t) => status == null || t['posting_status'] == status).toList();
    return RefreshIndicator(
      onRefresh: _load,
      child: ListView(
        padding: const EdgeInsets.all(12),
        children: [
          SingleChildScrollView(
            scrollDirection: Axis.horizontal,
            child: Row(
              children: [
                Padding(
                  padding: const EdgeInsetsDirectional.only(end: 6),
                  child: ChoiceChip(label: Text(tr(context, 'co.all')), selected: status == null, onSelected: (_) => setState(() => status = null)),
                ),
                for (final s in statuses)
                  Padding(
                    padding: const EdgeInsetsDirectional.only(end: 6),
                    child: ChoiceChip(key: Key('filter-$s'), label: Text(tr(context, 'status.$s')), selected: status == s, onSelected: (_) => setState(() => status = status == s ? null : s)),
                  ),
              ],
            ),
          ),
          const SizedBox(height: 8),
          FilledButton.icon(
            key: const Key('new-task'),
            icon: const Icon(Icons.add),
            label: Text(tr(context, 'ct.title')),
            onPressed: () => Navigator.of(context).push<bool>(MaterialPageRoute(builder: (_) => CreateTaskScreen(orgId: widget.orgId))).then((r) {
              if (r == true) _load();
            }),
          ),
          const SizedBox(height: 8),
          if (tasks == null && error == null)
            const Padding(
              padding: EdgeInsets.all(32),
              child: Center(child: CircularProgressIndicator()),
            ),
          if (error != null) Text(error!, style: TextStyle(color: Theme.of(context).colorScheme.error)),
          if (tasks != null && shown.isEmpty)
            Padding(
              padding: const EdgeInsets.all(24),
              child: Center(child: Text(tr(context, 'co.no_tasks'))),
            ),
          for (final t in shown)
            Card(
              child: ListTile(
                key: Key('task-${t['id']}'),
                contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 6),
                title: Text('${t['title']}', style: const TextStyle(fontWeight: FontWeight.w700)),
                subtitle: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const SizedBox(height: 4),
                    Text(when(context, t['starts_at'] as String, t['ends_at'] as String)),
                    Text('${tr(context, 'co.booked')}: ${t['booked_count'] ?? 0}/${t['required_workers']} · ${iqd(context, t['pay_per_worker_iqd'] as num)}'),
                    const SizedBox(height: 4),
                    Wrap(spacing: 6, crossAxisAlignment: WrapCrossAlignment.center, children: [
                      StatusChip(t['posting_status'] as String),
                      if ((t['applications_count'] as num? ?? 0) > 0) RgMetaPill(Icons.how_to_reg_outlined, tr(context, 'app.waiting', {'n': '${t['applications_count']}'}), color: rgAccentText(context)),
                    ]),
                  ],
                ),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context)
                    .push(
                      MaterialPageRoute(
                        builder: (_) => OrgTaskScreen(orgId: widget.orgId, taskId: t['id'] as String),
                      ),
                    )
                    .then((_) => _load()),
              ),
            ),
        ],
      ),
    );
  }
}
