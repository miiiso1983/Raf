import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../l10n/strings.dart';
import '../../theme/rafgo_tokens.dart';
import '../../theme/rg_widgets.dart';
import 'company_trust.dart';
import 'feed_filters.dart';
import 'feed_map.dart';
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
  FeedFilters filters = const FeedFilters();
  bool onMap = false;

  /// The server's own distance, learned from the first answer that did not ask for one.
  int? defaultRadiusM;

  /// The filters of the answer on screen. The map keeps its place while the same search refreshes.
  FeedFilters? loaded;

  Future<Map<String, dynamic>> _fetch() async {
    final asked = filters;
    final r = await SessionScope.of(context).api.get(asked.path());
    if (asked.radiusM == null) defaultRadiusM = ((r['meta'] as Map?)?['radius_m'] as num?)?.toInt() ?? defaultRadiusM;
    loaded = asked;
    return r;
  }

  @override
  Future<Map<String, dynamic>> fetch() => _fetch();

  @override
  void show(Future<Map<String, dynamic>> next) => feed = next;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    feed ??= _fetch();
  }

  Future<void> _reload() async {
    final f = _fetch();
    setState(() {
      feed = f;
    });
    await f.catchError((_) => <String, dynamic>{});
  }

  void _use(FeedFilters f) {
    filters = f;
    _reload();
  }

  Future<void> _openFilters() async {
    final f = await showFeedFilters(context, filters, defaultRadiusM: defaultRadiusM);
    if (f != null && mounted) _use(f);
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: _Greeting(), actions: commonActions(context)),
      body: Column(children: [
        _FeedBar(count: filters.count, onMap: onMap, onFilters: _openFilters, onView: (v) => setState(() => onMap = v)),
        Expanded(
          child: RefreshIndicator(
            onRefresh: _reload,
            child: FutureBuilder<Map<String, dynamic>>(
              future: feed,
              builder: (context, snap) {
                final refreshingMap = onMap && snap.hasData && loaded == filters;
                if (snap.connectionState != ConnectionState.done && !refreshingMap) return Center(child: Text(tr(context, 'common.loading')));
                if (snap.hasError) {
                  return Center(
                    child: TextButton(onPressed: _reload, child: Text(tr(context, 'common.retry'))),
                  );
                }
                final items = ((snap.data!['data'] as List?) ?? const []).cast<Map<String, dynamic>>();
                if (items.isEmpty) {
                  return _EmptyFeed(
                    filtered: filters.count > 0,
                    wider: ((snap.data!['meta'] as Map?)?['wider'] as Map?)?.cast<String, dynamic>(),
                    onWiden: (m) => _use(filters.withRadius(m)),
                    onClear: () => _use(const FeedFilters()),
                  );
                }
                if (onMap) return FeedMap(key: ObjectKey(loaded), tasks: items, onChanged: _reload);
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
        ),
      ]),
    );
  }
}

/// Filter button and the list/map switch, always visible above the feed.
class _FeedBar extends StatelessWidget {
  const _FeedBar({required this.count, required this.onMap, required this.onFilters, required this.onView});

  final int count;
  final bool onMap;
  final VoidCallback onFilters;
  final ValueChanged<bool> onView;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.fromLTRB(16, 4, 16, 8),
      child: SizedBox(
        width: double.infinity,
        // Wraps to two lines on narrow phones and large text sizes.
        child: Wrap(alignment: WrapAlignment.spaceBetween, crossAxisAlignment: WrapCrossAlignment.center, spacing: 8, runSpacing: 4, children: [
        Badge(
          isLabelVisible: count > 0,
          label: Text('$count'),
          child: OutlinedButton.icon(key: const Key('feed-filter'), onPressed: onFilters, icon: const Icon(Icons.tune_rounded, size: 20), label: Text(tr(context, 'filter.button'))),
        ),
        SegmentedButton<bool>(
          key: const Key('feed-view'),
          showSelectedIcon: false,
          segments: [
            ButtonSegment(value: false, icon: const Icon(Icons.view_list_rounded), label: Text(tr(context, 'map.list'))),
            ButtonSegment(value: true, icon: const Icon(Icons.map_outlined), label: Text(tr(context, 'map.map'))),
          ],
          selected: {onMap},
          onSelectionChanged: (s) => onView(s.first),
        ),
        ]),
      ),
    );
  }
}

/// Nothing matched: offer the next distance that has tasks, and a way back from the filters.
class _EmptyFeed extends StatelessWidget {
  const _EmptyFeed({required this.filtered, required this.wider, required this.onWiden, required this.onClear});

  final bool filtered;
  final Map<String, dynamic>? wider;
  final ValueChanged<int> onWiden;
  final VoidCallback onClear;

  @override
  Widget build(BuildContext context) {
    final metres = (wider?['radius_m'] as num?)?.toInt();
    return ListView(
      padding: const EdgeInsets.all(32),
      children: [
        Icon(Icons.travel_explore_rounded, size: 48, color: Theme.of(context).colorScheme.outline),
        const SizedBox(height: 12),
        Text(tr(context, filtered ? 'filter.no_match' : 'market.empty'), textAlign: TextAlign.center),
        if (metres != null) ...[
          const SizedBox(height: 16),
          Text(tr(context, 'filter.wider_hint', {'n': '${wider!['count']}', 'km': '${metres ~/ 1000}'}), textAlign: TextAlign.center),
          const SizedBox(height: 8),
          FilledButton(key: const Key('feed-widen'), onPressed: () => onWiden(metres), child: Text(tr(context, 'filter.widen', {'km': '${metres ~/ 1000}'}))),
        ],
        if (filtered) ...[
          const SizedBox(height: 8),
          TextButton(key: const Key('feed-clear'), onPressed: onClear, child: Text(tr(context, 'filter.clear'))),
        ],
      ],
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
              CompanyTrustPills(task: task),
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
