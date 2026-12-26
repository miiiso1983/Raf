import 'dart:async';

import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../core/session.dart';
import '../../l10n/strings.dart';
import '../../theme/rafgo_tokens.dart';
import '../../theme/rg_widgets.dart';
import '../market/market_format.dart';
import '../market/notifications_screen.dart';
import '../shell/status_chip.dart';
import 'approvals_screen.dart';
import 'create_task_screen.dart';
import 'org_tasks_screen.dart';
import 'org_verification_screen.dart';
import 'review_queue_screen.dart';

/// Company side of the app (owner request): overview with live numbers, tasks to follow, work and photos to review.
class OrgHomeScreen extends StatefulWidget {
  const OrgHomeScreen({super.key, required this.account});
  final AccountContext account;

  @override
  State<OrgHomeScreen> createState() => _OrgHomeScreenState();
}

class _OrgHomeScreenState extends State<OrgHomeScreen> with WidgetsBindingObserver {
  int tab = 0;
  int unread = 0;
  Timer? poll;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    poll = Timer.periodic(const Duration(seconds: 60), (_) => _unread());
  }

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    _unread();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) _unread();
  }

  @override
  void dispose() {
    poll?.cancel();
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  Future<void> _unread() async {
    try {
      final r = await SessionScope.of(context).api.get('/me/notifications?unread=1&limit=1');
      final n = ((r['meta'] as Map?)?['unread'] as num?)?.toInt() ?? 0;
      if (mounted && n != unread) setState(() => unread = n);
    } on Exception catch (_) {}
  }

  @override
  Widget build(BuildContext context) {
    final org = widget.account.organizationId!;
    return Scaffold(
      appBar: AppBar(
        title: Text(tr(context, tab == 0 ? 'co.overview' : 'co.tasks')),
        actions: [
          IconButton(
            key: const Key('org-notifications'),
            tooltip: tr(context, 'market.notifications'),
            icon: Badge(isLabelVisible: unread > 0, label: Text('$unread'), child: const Icon(Icons.notifications_outlined)),
            onPressed: () async {
              await Navigator.of(context).push(MaterialPageRoute(builder: (_) => const NotificationsScreen()));
              _unread();
            },
          ),
          ...commonActions(context),
        ],
      ),
      body: IndexedStack(
        index: tab,
        children: [
          _Overview(account: widget.account, onOpenTasks: (status) => setState(() => tab = 1)),
          OrgTasksScreen(orgId: org),
        ],
      ),
      bottomNavigationBar: ClipRRect(
        borderRadius: const BorderRadius.vertical(top: Radius.circular(24)),
        child: NavigationBar(
          selectedIndex: tab,
          onDestinationSelected: (i) => setState(() => tab = i),
          destinations: [
            NavigationDestination(
              key: const Key('tab-overview'),
              icon: const Icon(Icons.dashboard_outlined),
              selectedIcon: const Icon(Icons.dashboard),
              label: tr(context, 'co.overview'),
            ),
            NavigationDestination(
              key: const Key('tab-tasks'),
              icon: const Icon(Icons.assignment_outlined),
              selectedIcon: const Icon(Icons.assignment),
              label: tr(context, 'co.tasks'),
            ),
          ],
        ),
      ),
    );
  }
}

class _Overview extends StatefulWidget {
  const _Overview({required this.account, required this.onOpenTasks});
  final AccountContext account;
  final void Function(String? status) onOpenTasks;

  @override
  State<_Overview> createState() => _OverviewState();
}

class _OverviewState extends State<_Overview> with WidgetsBindingObserver {
  Map<String, dynamic>? kpis;
  // Fresh from the server, so a decision made in the admin panel shows without signing in again.
  String? status;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed && !loading) _load();
  }

  Map<String, int> byStatus = const {};
  List<Map<String, dynamic>> current = const [];
  int toReview = 0;
  bool loading = true;
  String? error;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (loading && kpis == null && error == null) _load();
  }

  Future<void> _load() async {
    final api = SessionScope.of(context).api;
    final org = widget.account.organizationId!;
    setState(() {
      loading = true;
      error = null;
    });
    try {
      final o = await api.get('/organizations/$org').catchError((_) => <String, dynamic>{});
      final fresh = o['verification_status'] as String?;
      if (mounted && fresh != null) {
        setState(() => status = fresh);
        // Keep the session's account list in step (task publishing checks it too).
        if (fresh != widget.account.verificationStatus) unawaited(SessionScope.of(context).loadMe().catchError((_) {}));
      }
      final k = await api.get('/organizations/$org/reports/kpis');
      final tasks = await api.get('/organizations/$org/tasks');
      final counts = <String, int>{};
      final all = (tasks['data'] as List).cast<Map<String, dynamic>>();
      for (final t in all) {
        final s = t['posting_status'] as String;
        counts[s] = (counts[s] ?? 0) + 1;
      }
      final review = await api.get('/organizations/$org/work/review-queue');
      if (!mounted) return;
      setState(() {
        kpis = (k['kpis'] as Map).cast<String, dynamic>();
        byStatus = counts;
        current = all.where((t) => const {'published', 'filled', 'in_execution'}.contains(t['posting_status'])).take(3).toList();
        toReview = (review['data'] as List).length;
        loading = false;
      });
    } on Exception catch (e) {
      if (mounted) {
        setState(() {
          error = '$e';
          loading = false;
        });
      }
    }
  }

  Widget _taskRow(BuildContext context, Map<String, dynamic> t) {
    final theme = Theme.of(context);
    final req = (t['required_workers'] as num?) ?? 0;
    final booked = req - ((t['open_slots'] as num?) ?? 0);
    final st = '${t['posting_status']}';
    final tone = switch (st) {
      'in_execution' => RgTone.success,
      'filled' => RgTone.accent,
      _ => RgTone.neutral,
    };
    return Container(
      margin: const EdgeInsets.only(top: 10),
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(color: theme.colorScheme.surfaceContainer, borderRadius: BorderRadius.circular(16)),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text('${t['title']}', style: theme.textTheme.titleSmall, maxLines: 1, overflow: TextOverflow.ellipsis),
                    if ((t['address'] as String?)?.isNotEmpty ?? false)
                      Text('${t['address']}', style: theme.textTheme.bodySmall, maxLines: 1, overflow: TextOverflow.ellipsis),
                  ],
                ),
              ),
              RgBadge(tr(context, 'status.$st'), icon: Icons.circle, tone: tone),
            ],
          ),
          const SizedBox(height: 10),
          Row(
            children: [
              Expanded(
                child: ClipRRect(
                  borderRadius: BorderRadius.circular(RafGoRadius.pill),
                  child: LinearProgressIndicator(value: req == 0 ? 0 : (booked / req).clamp(0, 1).toDouble(), minHeight: 8),
                ),
              ),
              const SizedBox(width: 10),
              Text(tr(context, 'sf.booked_of', {'b': '$booked', 'n': '$req'}), style: rgNumStyle(theme.textTheme.labelSmall, size: 12)),
            ],
          ),
        ],
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final a = widget.account;
    final vs = status ?? a.verificationStatus;
    final k = kpis ?? const {};
    final theme = Theme.of(context);
    String pct(Object? v) => v == null ? '—' : '${(v as num).round()}%';
    final active = (byStatus['published'] ?? 0) + (byStatus['filled'] ?? 0) + (byStatus['in_execution'] ?? 0);
    return RefreshIndicator(
      onRefresh: _load,
      child: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Row(
            children: [
              Container(
                width: 48,
                height: 48,
                decoration: BoxDecoration(color: RafGoColors.brandNavy, borderRadius: BorderRadius.circular(16)),
                child: const Icon(Icons.domain_rounded, color: RafGoColors.brandTurquoise),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(tr(context, 'org.home'), style: theme.textTheme.labelSmall?.copyWith(color: theme.colorScheme.onSurfaceVariant)),
                    Text(a.displayName(Localizations.localeOf(context).languageCode), style: theme.textTheme.titleLarge, overflow: TextOverflow.ellipsis),
                  ],
                ),
              ),
              if (vs != null) StatusChip(vs, key: Key('org-status-$vs')),
            ],
          ),
          if (vs != 'verified')
            Card(
              child: ListTile(
                key: const Key('open-verification'),
                leading: const RgIconTile(Icons.verified_outlined),
                title: Text(tr(context, 'ov.title')),
                subtitle: Text(tr(context, OrgVerificationScreen.locked.contains(vs) ? 'ov.waiting' : 'ov.card_hint')),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context)
                    .push(
                      MaterialPageRoute(
                        builder: (_) => OrgVerificationScreen(orgId: a.organizationId!, canSubmit: a.permissions.contains('org.verification.submit')),
                      ),
                    )
                    .then((_) => _load()),
              ),
            ),
          if (loading)
            const Padding(
              padding: EdgeInsets.all(24),
              child: Center(child: CircularProgressIndicator()),
            ),
          if (error != null)
            Padding(
              padding: const EdgeInsets.all(12),
              child: Text(error!, style: TextStyle(color: theme.colorScheme.error)),
            ),
          if (kpis != null) ...[
            const SizedBox(height: 12),
            GridView.count(
              crossAxisCount: 2,
              shrinkWrap: true,
              physics: const NeverScrollableScrollPhysics(),
              mainAxisSpacing: 12,
              crossAxisSpacing: 12,
              childAspectRatio: 1.25,
              children: [
                RgStatTile(icon: Icons.assignment_outlined, value: '$active', label: tr(context, 'sf.k_active')),
                RgStatTile(icon: Icons.photo_library_outlined, value: '$toReview', label: tr(context, 'sf.k_review'), tone: RgTone.warning),
                RgStatTile(icon: Icons.groups_outlined, value: '${k['active_workers'] ?? 0}', label: tr(context, 'co.k_workers')),
                RgStatTile(
                  icon: Icons.payments_outlined,
                  value: iqd(context, (k['gross_merchandise_value_iqd'] as num?) ?? 0),
                  label: tr(context, 'co.k_spend'),
                  tone: RgTone.success,
                ),
              ],
            ),
            const SizedBox(height: 8),
            Card(
              margin: EdgeInsets.zero,
              child: Padding(
                padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Text(tr(context, 'co.last_30'), style: theme.textTheme.labelSmall?.copyWith(color: theme.colorScheme.onSurfaceVariant)),
                  const SizedBox(height: 8),
                  Row(children: [
                    for (final (key, value) in [
                      ('co.k_posted', '${k['slots_posted'] ?? 0}'),
                      ('co.k_completed', '${k['slots_completed'] ?? 0}'),
                      ('co.k_fill', pct(k['fill_rate'])),
                    ])
                      Expanded(
                        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                          Text(value, style: rgNumStyle(theme.textTheme.titleLarge, size: 20)),
                          Text(tr(context, key), style: theme.textTheme.bodySmall),
                        ]),
                      ),
                  ]),
                ]),
              ),
            ),
            const SizedBox(height: 12),
            Card(
              margin: EdgeInsets.zero,
              child: Padding(
                padding: const EdgeInsets.all(14),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Row(
                      children: [
                        Expanded(child: Text(tr(context, 'co.tasks_now'), style: theme.textTheme.titleMedium)),
                        TextButton(onPressed: () => widget.onOpenTasks(null), child: Text(tr(context, 'sf.see_all'))),
                      ],
                    ),
                    if (current.isEmpty) Padding(padding: const EdgeInsets.symmetric(vertical: 8), child: Text(tr(context, 'co.no_tasks'))),
                    for (final t in current) _taskRow(context, t),
                  ],
                ),
              ),
            ),
          ],
          const SizedBox(height: 12),
          FilledButton.icon(
            key: const Key('home-new-task'),
            icon: const Icon(Icons.add_circle_outline_rounded),
            label: Text(tr(context, 'ct.title')),
            onPressed: () =>
                Navigator.of(context).push<bool>(MaterialPageRoute(builder: (_) => CreateTaskScreen(orgId: a.organizationId!))).then((_) => _load()),
          ),
          const SizedBox(height: 8),
          Card(
            child: ListTile(
              key: const Key('open-review'),
              leading: const RgIconTile(Icons.photo_library_outlined),
              title: Text(tr(context, 'co.to_review')),
              subtitle: Text(tr(context, 'co.to_review_hint')),
              trailing: toReview > 0 ? Badge(label: Text('$toReview')) : const Icon(Icons.chevron_right),
              onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => ReviewQueueScreen(orgId: a.organizationId!))).then((_) => _load()),
            ),
          ),
          Card(
            child: ListTile(
              key: const Key('open-approvals'),
              leading: const RgIconTile(Icons.fact_check_outlined),
              title: Text(tr(context, 'apr.open')),
              trailing: const Icon(Icons.chevron_right),
              onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => ApprovalsScreen(orgId: a.organizationId!))),
            ),
          ),
          const SizedBox(height: 8),
          Text(tr(context, 'co.web_more'), style: Theme.of(context).textTheme.bodySmall),
        ],
      ),
    );
  }
}
