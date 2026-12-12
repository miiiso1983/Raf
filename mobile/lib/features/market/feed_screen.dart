import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../l10n/strings.dart';
import '../../theme/rafgo_tokens.dart';
import '../../theme/rg_widgets.dart';
import 'market_format.dart';
import 'tab_visit.dart';
import 'task_screen.dart';

/// Nearby tasks, eligible first (REQ-MAT-001). Ineligible tasks stay visible with the reason, so workers learn what to fix.
class FeedScreen extends StatefulWidget {
  const FeedScreen({super.key});

  @override
  State<FeedScreen> createState() => _FeedScreenState();
}

class _FeedScreenState extends State<FeedScreen> with RefreshOnVisit<Map<String, dynamic>, FeedScreen> {
  Future<Map<String, dynamic>>? feed;

  @override
  Future<Map<String, dynamic>> fetch() => SessionScope.of(context).api.get('/tasks/feed');

  @override
  void show(Future<Map<String, dynamic>> loaded) => feed = loaded;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    feed ??= fetch();
  }

  Future<void> _reload() async {
    final f = fetch();
    setState(() {
      feed = f;
    });
    await f.catchError((_) => <String, dynamic>{});
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: _Greeting(), actions: commonActions(context)),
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
            final eligible = items.where((t) => t['eligible'] != false).length;
            return ListView(
              padding: const EdgeInsets.fromLTRB(16, 4, 16, 24),
              children: [
                RgHeroCard(
                  child: Row(children: [
                    Expanded(
                      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                        Text(tr(context, 'feed.hero_title'), style: Theme.of(context).textTheme.titleLarge?.copyWith(color: Colors.white)),
                        const SizedBox(height: 6),
                        Text(tr(context, 'feed.hero_count', {'n': '$eligible'}),
                            style: Theme.of(context).textTheme.titleMedium?.copyWith(color: RafGoColors.brandTurquoise, fontWeight: FontWeight.w800)),
                        const SizedBox(height: 6),
                        Text(tr(context, 'feed.hero_hint'), style: TextStyle(color: Colors.white.withValues(alpha: .75), fontSize: 13)),
                      ]),
                    ),
                    const SizedBox(width: 12),
                    Container(
                      width: 64,
                      height: 64,
                      decoration: BoxDecoration(color: RafGoColors.brandTurquoise.withValues(alpha: .16), borderRadius: BorderRadius.circular(20)),
                      child: const Icon(Icons.near_me_rounded, size: 32, color: RafGoColors.brandTurquoise),
                    ),
                  ]),
                ),
                const SizedBox(height: 16),
                RgSectionHeader(tr(context, 'feed.section')),
                for (final t in items) TaskCardTile(task: t, onChanged: _reload),
              ],
            );
          },
        ),
      ),
    );
  }
}

class _Greeting extends StatelessWidget {
  @override
  Widget build(BuildContext context) {
    final me = SessionScope.of(context).me;
    final name = ((me?['full_name_ar'] ?? me?['full_name_en'] ?? '') as String).trim();
    final first = name.split(' ').first;
    return Row(children: [
      CircleAvatar(
        radius: 18,
        backgroundColor: rgAccentText(context).withValues(alpha: .12),
        child: Text(first.isEmpty ? 'R' : first.characters.first, style: TextStyle(fontWeight: FontWeight.w800, color: rgAccentText(context))),
      ),
      const SizedBox(width: 10),
      Flexible(child: Text(first.isEmpty ? tr(context, 'home.hello_anon') : tr(context, 'home.hello', {'name': first}), overflow: TextOverflow.ellipsis)),
    ]);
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
    final accent = rgAccentText(context);
    final verified = (task['organization'] as Map?)?['verified'] == true;
    return Card(
      child: InkWell(
        onTap: () async {
          await Navigator.of(context).push(MaterialPageRoute(builder: (_) => TaskScreen(taskId: task['id'] as String)));
          onChanged?.call();
        },
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  RgIconTile(Icons.storefront_rounded, color: eligible ? accent : theme.colorScheme.outline),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Text(task['title'] as String, style: theme.textTheme.titleMedium),
                      const SizedBox(height: 2),
                      Row(children: [
                        Flexible(child: Text(orgName(context, task), style: theme.textTheme.bodySmall, overflow: TextOverflow.ellipsis)),
                        if (verified) ...[const SizedBox(width: 4), Icon(Icons.verified_rounded, size: 14, color: accent)],
                      ]),
                    ]),
                  ),
                  if (task['is_urgent'] == true) RgMetaPill(Icons.bolt_rounded, tr(context, 'market.urgent'), color: theme.colorScheme.error),
                ],
              ),
              const SizedBox(height: 12),
              Row(children: [
                Icon(Icons.schedule_rounded, size: 16, color: theme.textTheme.bodySmall?.color),
                const SizedBox(width: 6),
                Expanded(child: Text(when(context, task['starts_at'] as String, task['ends_at'] as String), style: theme.textTheme.bodyMedium)),
              ]),
              const Divider(height: 24),
              Row(
                children: [
                  Text(iqd(context, task['pay_per_worker_iqd'] as num), style: theme.textTheme.titleMedium?.copyWith(color: accent, fontWeight: FontWeight.w800)),
                  const Spacer(),
                  if (task['distance_m'] is num) ...[RgMetaPill(Icons.place_outlined, distance(context, task['distance_m'])), const SizedBox(width: 6)],
                  RgMetaPill(Icons.group_outlined, tr(context, 'market.places', {'n': '${task['open_slots']}'})),
                ],
              ),
              if (!eligible && reason != null)
                Container(
                  margin: const EdgeInsets.only(top: 12),
                  padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
                  decoration: BoxDecoration(color: theme.colorScheme.error.withValues(alpha: .08), borderRadius: BorderRadius.circular(RafGoRadius.md)),
                  child: Row(children: [
                    Icon(Icons.info_outline_rounded, size: 16, color: theme.colorScheme.error),
                    const SizedBox(width: 6),
                    Expanded(child: Text(tr(context, 'eligibility.$reason'), style: TextStyle(color: theme.colorScheme.error))),
                  ]),
                ),
            ],
          ),
        ),
      ),
    );
  }
}
