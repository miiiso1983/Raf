import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../l10n/strings.dart';
import '../../theme/rafgo_tokens.dart';
import '../../theme/rg_widgets.dart';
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

  String filter = 'all';

  List<Map<String, dynamic>> _apply(List<Map<String, dynamic>> items) {
    final now = DateTime.now().toUtc().add(const Duration(hours: 3));
    final list = [...items];
    switch (filter) {
      case 'near':
        list.sort((a, b) => ((a['distance_m'] as num?) ?? 1e9).compareTo((b['distance_m'] as num?) ?? 1e9));
      case 'pay':
        list.sort((a, b) => ((b['pay_per_worker_iqd'] as num?) ?? 0).compareTo((a['pay_per_worker_iqd'] as num?) ?? 0));
      case 'today':
        return list.where((t) {
          final d = baghdad(t['starts_at'] as String);
          return d.year == now.year && d.month == now.month && d.day == now.day;
        }).toList();
      case 'urgent':
        return list.where((t) => t['is_urgent'] == true).toList();
    }
    return list;
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(toolbarHeight: 72, title: _Greeting(), actions: commonActions(context)),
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
            final shown = _apply(items);
            final theme = Theme.of(context);
            return ListView(
              padding: const EdgeInsets.fromLTRB(16, 4, 16, 24),
              children: [
                RgHeroCard(
                  child: Row(
                    children: [
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(tr(context, 'feed.hero_title'), style: theme.textTheme.titleLarge),
                            const SizedBox(height: 4),
                            Text(
                              tr(context, 'feed.hero_count', {'n': '$eligible'}),
                              style: theme.textTheme.bodyMedium?.copyWith(color: rgAccentText(context), fontWeight: FontWeight.w700),
                            ),
                            const SizedBox(height: 4),
                            Text(tr(context, 'feed.hero_hint'), style: theme.textTheme.bodySmall),
                          ],
                        ),
                      ),
                      const SizedBox(width: 12),
                      Container(
                        width: 56,
                        height: 56,
                        decoration: BoxDecoration(color: theme.colorScheme.primaryContainer, borderRadius: BorderRadius.circular(16)),
                        child: Icon(Icons.near_me_rounded, size: 28, color: rgAccentText(context)),
                      ),
                    ],
                  ),
                ),
                const SizedBox(height: 16),
                RgFilterChips<String>(
                  options: [
                    ('all', tr(context, 'sf.f_all')),
                    ('near', tr(context, 'sf.f_near')),
                    ('pay', tr(context, 'sf.f_pay')),
                    ('today', tr(context, 'sf.f_today')),
                    ('urgent', tr(context, 'sf.f_urgent')),
                  ],
                  selected: filter,
                  onSelected: (v) => setState(() => filter = v),
                ),
                const SizedBox(height: 8),
                if (shown.isEmpty)
                  Padding(
                    padding: const EdgeInsets.all(24),
                    child: Text(tr(context, 'sf.no_filter_match'), textAlign: TextAlign.center),
                  ),
                for (final t in shown) TaskCardTile(task: t, onChanged: _reload),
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
    final hour = DateTime.now().toUtc().add(const Duration(hours: 3)).hour;
    final theme = Theme.of(context);
    return Row(
      children: [
        CircleAvatar(
          radius: 22,
          backgroundColor: RafGoColors.brandTeal,
          child: Text(
            first.isEmpty ? 'R' : first.characters.first,
            style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 18, color: Colors.white),
          ),
        ),
        const SizedBox(width: 12),
        Flexible(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            mainAxisSize: MainAxisSize.min,
            children: [
              Text(
                tr(context, hour < 12 ? 'sf.morning' : 'sf.evening'),
                style: theme.textTheme.labelSmall?.copyWith(color: theme.colorScheme.onSurfaceVariant),
              ),
              Text(
                first.isEmpty ? tr(context, 'home.hello_anon') : tr(context, 'home.hello', {'name': first}),
                overflow: TextOverflow.ellipsis,
                style: theme.textTheme.titleLarge,
              ),
            ],
          ),
        ),
      ],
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
    final accent = rgAccentText(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final verified = (task['organization'] as Map?)?['verified'] == true;
    final address = (task['address'] as String?) ?? '';
    Widget meta(IconData icon, String text) => Row(
      mainAxisSize: MainAxisSize.min,
      children: [
        Icon(icon, size: 16, color: muted),
        const SizedBox(width: 4),
        Flexible(
          child: Text(text, style: theme.textTheme.bodySmall, overflow: TextOverflow.ellipsis),
        ),
      ],
    );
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
                  RgIconTile(Icons.storefront_rounded, color: eligible ? null : theme.colorScheme.outline),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(task['title'] as String, style: theme.textTheme.titleMedium),
                        const SizedBox(height: 2),
                        Row(
                          children: [
                            Flexible(
                              child: Text(orgName(context, task), style: theme.textTheme.bodySmall, overflow: TextOverflow.ellipsis),
                            ),
                            if (verified) ...[const SizedBox(width: 4), Icon(Icons.verified_rounded, size: 14, color: accent)],
                          ],
                        ),
                      ],
                    ),
                  ),
                  if (task['is_urgent'] == true) RgBadge(tr(context, 'market.urgent'), icon: Icons.bolt_rounded, tone: RgTone.warning),
                ],
              ),
              const SizedBox(height: 10),
              Wrap(
                spacing: 14,
                runSpacing: 6,
                children: [
                  if (address.isNotEmpty) meta(Icons.location_on_outlined, address),
                  if (task['distance_m'] is num) meta(Icons.near_me_outlined, distance(context, task['distance_m'])),
                  meta(Icons.schedule_rounded, when(context, task['starts_at'] as String, task['ends_at'] as String)),
                  meta(Icons.group_outlined, tr(context, 'market.places', {'n': '${task['open_slots']}'})),
                ],
              ),
              const SizedBox(height: 12),
              Row(
                children: [
                  Text(tr(context, 'sf.agreed_pay'), style: theme.textTheme.bodySmall),
                  const Spacer(),
                  Text(iqd(context, task['pay_per_worker_iqd'] as num), style: rgNumStyle(theme.textTheme.titleLarge, size: 20)),
                ],
              ),
              if (!eligible && reason != null)
                Container(
                  margin: const EdgeInsets.only(top: 12),
                  padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
                  decoration: BoxDecoration(color: theme.colorScheme.errorContainer, borderRadius: BorderRadius.circular(RafGoRadius.md)),
                  child: Row(
                    children: [
                      Icon(Icons.info_outline_rounded, size: 16, color: theme.colorScheme.onErrorContainer),
                      const SizedBox(width: 6),
                      Expanded(
                        child: Text(tr(context, 'eligibility.$reason'), style: TextStyle(color: theme.colorScheme.onErrorContainer)),
                      ),
                    ],
                  ),
                ),
            ],
          ),
        ),
      ),
    );
  }
}
