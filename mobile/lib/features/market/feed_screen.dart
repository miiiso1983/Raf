import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../l10n/strings.dart';
import 'market_format.dart';
import 'task_screen.dart';

/// Nearby tasks, eligible first (REQ-MAT-001). Ineligible tasks stay visible with the reason, so workers learn what to fix.
class FeedScreen extends StatefulWidget {
  const FeedScreen({super.key});

  @override
  State<FeedScreen> createState() => _FeedScreenState();
}

class _FeedScreenState extends State<FeedScreen> {
  Future<Map<String, dynamic>>? feed;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    feed ??= SessionScope.of(context).api.get('/tasks/feed');
  }

  Future<void> _reload() async {
    final f = SessionScope.of(context).api.get('/tasks/feed');
    setState(() {
      feed = f;
    });
    await f.catchError((_) => <String, dynamic>{});
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'market.feed')), actions: commonActions(context)),
      body: RefreshIndicator(
        onRefresh: _reload,
        child: FutureBuilder<Map<String, dynamic>>(
          future: feed,
          builder: (context, snap) {
            if (snap.connectionState != ConnectionState.done) return Center(child: Text(tr(context, 'common.loading')));
            if (snap.hasError) {
              return Center(
                child: TextButton(onPressed: _reload, child: Text(tr(context, 'common.retry'))),
              );
            }
            final items = ((snap.data!['data'] as List?) ?? const []).cast<Map<String, dynamic>>();
            if (items.isEmpty) {
              return ListView(
                children: [
                  Padding(
                    padding: const EdgeInsets.all(32),
                    child: Text(tr(context, 'market.empty'), textAlign: TextAlign.center),
                  ),
                ],
              );
            }
            return ListView.separated(
              padding: const EdgeInsets.all(12),
              itemCount: items.length,
              separatorBuilder: (_, _) => const SizedBox(height: 8),
              itemBuilder: (context, i) => TaskCardTile(task: items[i], onChanged: _reload),
            );
          },
        ),
      ),
    );
  }
}

class TaskCardTile extends StatelessWidget {
  const TaskCardTile({super.key, required this.task, this.onChanged});

  final Map<String, dynamic> task;
  final VoidCallback? onChanged;

  @override
  Widget build(BuildContext context) {
    final eligible = task['eligible'] != false;
    final reason = task['ineligible_reason'] as String?;
    final theme = Theme.of(context);
    return Card(
      child: InkWell(
        onTap: () async {
          await Navigator.of(context).push(MaterialPageRoute(builder: (_) => TaskScreen(taskId: task['id'] as String)));
          onChanged?.call();
        },
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  Expanded(child: Text(task['title'] as String, style: theme.textTheme.titleMedium)),
                  if (task['is_urgent'] == true) Chip(label: Text(tr(context, 'market.urgent')), visualDensity: VisualDensity.compact),
                ],
              ),
              Text('${orgName(context, task)}${(task['organization'] as Map?)?['verified'] == true ? ' ✓' : ''}', style: theme.textTheme.bodySmall),
              const SizedBox(height: 6),
              Text(when(context, task['starts_at'] as String, task['ends_at'] as String)),
              const SizedBox(height: 6),
              Row(
                children: [
                  Text(iqd(context, task['pay_per_worker_iqd'] as num), style: theme.textTheme.titleMedium?.copyWith(color: theme.colorScheme.primary)),
                  const Spacer(),
                  Text(distance(context, task['distance_m'])),
                  const SizedBox(width: 12),
                  Text(tr(context, 'market.places', {'n': '${task['open_slots']}'})),
                ],
              ),
              if (!eligible && reason != null)
                Padding(
                  padding: const EdgeInsets.only(top: 6),
                  child: Text(tr(context, 'eligibility.$reason'), style: TextStyle(color: theme.colorScheme.error)),
                ),
            ],
          ),
        ),
      ),
    );
  }
}
