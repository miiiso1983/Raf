import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../l10n/strings.dart';
import '../market/market_format.dart';
import '../shell/status_chip.dart';
import 'applications_screen.dart';
import 'work_review_screen.dart';

/// One task: details, and each booked promoter with where their work stands.
class OrgTaskScreen extends StatefulWidget {
  const OrgTaskScreen({super.key, required this.orgId, required this.taskId});
  final String orgId;
  final String taskId;

  @override
  State<OrgTaskScreen> createState() => _OrgTaskScreenState();
}

class _OrgTaskScreenState extends State<OrgTaskScreen> {
  Map<String, dynamic>? task;
  String? error;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (task == null && error == null) _load();
  }

  Future<void> _load() async {
    try {
      final r = await SessionScope.of(context).api.get('/organizations/${widget.orgId}/tasks/${widget.taskId}');
      if (mounted) setState(() => task = r);
    } on Exception catch (e) {
      if (mounted) setState(() => error = '$e');
    }
  }

  @override
  Widget build(BuildContext context) {
    final t = task;
    final theme = Theme.of(context);
    return Scaffold(
      appBar: AppBar(title: Text(t == null ? '' : '${t['title']}')),
      body: t == null
          ? Center(child: error == null ? const CircularProgressIndicator() : Text(error!))
          : RefreshIndicator(
              onRefresh: _load,
              child: ListView(
                padding: const EdgeInsets.all(16),
                children: [
                  Row(children: [StatusChip(t['posting_status'] as String)]),
                  const SizedBox(height: 8),
                  Card(
                    child: Padding(
                      padding: const EdgeInsets.all(14),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          _row(context, Icons.schedule, when(context, t['starts_at'] as String, t['ends_at'] as String)),
                          _row(context, Icons.people_outline, '${tr(context, 'co.booked')}: ${t['booked_count'] ?? 0}/${t['required_workers']}'),
                          _row(context, Icons.payments_outlined, '${iqd(context, t['pay_per_worker_iqd'] as num)} ${tr(context, 'co.per_worker')}'),
                          if (t['address'] != null) _row(context, Icons.place_outlined, '${t['address']}'),
                          if ((t['description'] ?? '').toString().isNotEmpty) Padding(padding: const EdgeInsets.only(top: 8), child: Text('${t['description']}')),
                        ],
                      ),
                    ),
                  ),
                  if (t['assignment_method'] == 'application' && t['posting_status'] != 'draft' && (SessionScope.of(context).active?.permissions.contains('applications.select') ?? false))
                    Card(
                      child: ListTile(
                        key: const Key('applications'),
                        leading: const Icon(Icons.how_to_reg_outlined),
                        title: Text(tr(context, 'app.title')),
                        subtitle: Text(tr(context, 'app.waiting', {'n': '${t['applications_count'] ?? 0}'})),
                        trailing: const Icon(Icons.chevron_right),
                        onTap: () => Navigator.of(context)
                            .push(
                              MaterialPageRoute(
                                builder: (_) => ApplicationsScreen(orgId: widget.orgId, taskId: widget.taskId, open: ['published', 'filled'].contains(t['posting_status'])),
                              ),
                            )
                            .then((_) => _load()),
                      ),
                    ),
                  const SizedBox(height: 12),
                  Text(tr(context, 'co.promoters'), style: theme.textTheme.titleMedium),
                  const SizedBox(height: 6),
                  if ((t['assignments'] as List).isEmpty) Padding(padding: const EdgeInsets.all(12), child: Text(tr(context, 'co.no_bookings'))),
                  for (final a in (t['assignments'] as List).cast<Map<String, dynamic>>())
                    Card(
                      child: ListTile(
                        key: Key('assignment-${a['id']}'),
                        leading: CircleAvatar(child: Text(_initial(a))),
                        title: Text('${(a['worker'] as Map?)?['name'] ?? '—'}'),
                        subtitle: Wrap(
                          spacing: 4,
                          children: [
                            if (a['execution_status'] != null) StatusChip(a['execution_status'] as String),
                            if (a['review_status'] != null && a['review_status'] != 'not_submitted') StatusChip(a['review_status'] as String),
                          ],
                        ),
                        trailing: const Icon(Icons.chevron_right),
                        onTap: () => Navigator.of(context)
                            .push(
                              MaterialPageRoute(
                                builder: (_) => WorkReviewScreen(orgId: widget.orgId, taskId: widget.taskId, assignmentId: a['id'] as String),
                              ),
                            )
                            .then((_) => _load()),
                      ),
                    ),
                ],
              ),
            ),
    );
  }

  String _initial(Map<String, dynamic> a) {
    final n = '${(a['worker'] as Map?)?['name'] ?? '?'}';
    return n.isEmpty ? '?' : n.characters.first;
  }

  Widget _row(BuildContext context, IconData icon, String text) => Padding(
    padding: const EdgeInsets.symmetric(vertical: 3),
    child: Row(
      children: [
        Icon(icon, size: 18),
        const SizedBox(width: 8),
        Expanded(child: Text(text)),
      ],
    ),
  );
}
