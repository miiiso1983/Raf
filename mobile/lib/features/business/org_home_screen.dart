import 'dart:async';

import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../core/session.dart';
import '../../l10n/strings.dart';
import '../../theme/rg_widgets.dart';
import '../market/market_format.dart';
import '../market/notifications_screen.dart';
import '../shell/status_chip.dart';
import 'approvals_screen.dart';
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
    final lang = Localizations.localeOf(context).languageCode;
    final org = widget.account.organizationId!;
    return Scaffold(
      appBar: AppBar(
        title: Text(widget.account.displayName(lang)),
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
      bottomNavigationBar: NavigationBar(
        selectedIndex: tab,
        onDestinationSelected: (i) => setState(() => tab = i),
        destinations: [
          NavigationDestination(key: const Key('tab-overview'), icon: const Icon(Icons.dashboard_outlined), selectedIcon: const Icon(Icons.dashboard), label: tr(context, 'co.overview')),
          NavigationDestination(key: const Key('tab-tasks'), icon: const Icon(Icons.assignment_outlined), selectedIcon: const Icon(Icons.assignment), label: tr(context, 'co.tasks')),
        ],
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
      for (final t in (tasks['data'] as List).cast<Map<String, dynamic>>()) {
        final s = t['posting_status'] as String;
        counts[s] = (counts[s] ?? 0) + 1;
      }
      final review = await api.get('/organizations/$org/work/review-queue');
      if (!mounted) return;
      setState(() {
        kpis = (k['kpis'] as Map).cast<String, dynamic>();
        byStatus = counts;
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

  Widget _stat(BuildContext context, String key, String value, IconData icon) => Expanded(
    child: Card(
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            RgIconTile(icon),
            const SizedBox(height: 10),
            Text(value, style: Theme.of(context).textTheme.headlineSmall?.copyWith(fontWeight: FontWeight.w800)),
            Text(tr(context, key), style: Theme.of(context).textTheme.bodySmall),
          ],
        ),
      ),
    ),
  );

  @override
  Widget build(BuildContext context) {
    final a = widget.account;
    final vs = status ?? a.verificationStatus;
    final k = kpis ?? const {};
    String pct(Object? v) => v == null ? '—' : '${(v as num).round()}%';
    return RefreshIndicator(
      onRefresh: _load,
      child: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          RgHeroCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(tr(context, 'org.home'), style: Theme.of(context).textTheme.titleLarge?.copyWith(color: Theme.of(context).colorScheme.onSurface)),
                const SizedBox(height: 6),
                Text(tr(context, 'co.hero_hint'), style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant)),
              ],
            ),
          ),
          const SizedBox(height: 8),
          if (vs != null) Align(key: Key('org-status-$vs'), alignment: AlignmentDirectional.centerStart, child: StatusChip(vs)),
          if (vs != 'verified')
            Card(
              child: ListTile(
                key: const Key('open-verification'),
                leading: const RgIconTile(Icons.verified_outlined),
                title: Text(tr(context, 'ov.title')),
                subtitle: Text(tr(context, OrgVerificationScreen.locked.contains(vs) ? 'ov.waiting' : 'ov.card_hint')),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context).push(MaterialPageRoute(
                  builder: (_) => OrgVerificationScreen(orgId: a.organizationId!, canSubmit: a.permissions.contains('org.verification.submit')),
                )).then((_) => _load()),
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
              child: Text(error!, style: TextStyle(color: Theme.of(context).colorScheme.error)),
            ),
          if (kpis != null) ...[
            const SizedBox(height: 8),
            Text(tr(context, 'co.last_30'), style: Theme.of(context).textTheme.titleMedium),
            const SizedBox(height: 6),
            Row(children: [_stat(context, 'co.k_posted', '${k['slots_posted'] ?? 0}', Icons.campaign_outlined), _stat(context, 'co.k_completed', '${k['slots_completed'] ?? 0}', Icons.task_alt)]),
            Row(children: [_stat(context, 'co.k_fill', pct(k['fill_rate']), Icons.people_alt_outlined), _stat(context, 'co.k_workers', '${k['active_workers'] ?? 0}', Icons.badge_outlined)]),
            Card(
              child: ListTile(
                leading: const RgIconTile(Icons.payments_outlined),
                title: Text(tr(context, 'co.k_spend')),
                trailing: Text(iqd(context, (k['gross_merchandise_value_iqd'] as num?) ?? 0), style: const TextStyle(fontWeight: FontWeight.w700)),
              ),
            ),
            const SizedBox(height: 8),
            Text(tr(context, 'co.tasks_now'), style: Theme.of(context).textTheme.titleMedium),
            Wrap(
              spacing: 8,
              runSpacing: 4,
              children: [
                for (final e in byStatus.entries) ActionChip(label: Text('${tr(context, 'status.${e.key}')} · ${e.value}'), onPressed: () => widget.onOpenTasks(e.key)),
                if (byStatus.isEmpty) Text(tr(context, 'co.no_tasks')),
              ],
            ),
          ],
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
