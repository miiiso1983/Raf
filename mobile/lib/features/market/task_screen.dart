import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../core/api_client.dart';
import '../../core/directions.dart';
import '../../l10n/strings.dart';
import '../../theme/rafgo_tokens.dart';
import '../../theme/rg_widgets.dart';
import 'company_trust.dart';
import 'market_format.dart';

/// Task detail with the exact terms the worker accepts (REQ-ASG-001). Booking sends the terms hash it showed,
/// so a task edited in between is rejected with booking.terms_changed instead of silently changing the deal.
class TaskScreen extends StatefulWidget {
  const TaskScreen({super.key, required this.taskId, this.offer});

  final String taskId;

  /// When opened from an offer: {id, kind, expires_at}. The main button then accepts the offer.
  final Map<String, dynamic>? offer;

  @override
  State<TaskScreen> createState() => _TaskScreenState();
}

class _TaskScreenState extends State<TaskScreen> {
  Future<List<Map<String, dynamic>>>? data;
  String? notice;
  String? error;
  bool busy = false;
  bool agreed = false;

  /// Reused on retry so a lost response never creates a second booking.
  String? _pendingKey;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    data ??= _load();
  }

  Future<List<Map<String, dynamic>>> _load() {
    final api = SessionScope.of(context).api;
    return Future.wait([api.get('/tasks/${widget.taskId}'), api.get('/tasks/${widget.taskId}/terms')]);
  }

  void _reload() {
    final f = _load();
    setState(() {
      data = f;
    });
  }

  Future<void> _act(Future<Map<String, dynamic>> Function(ApiClient api) call, String successKey) async {
    final api = SessionScope.of(context).api;
    final msg = tr(context, successKey);
    setState(() {
      busy = true;
      error = null;
    });
    try {
      await call(api);
      _pendingKey = null;
      setState(() => notice = msg);
      _reload();
    } on ApiException catch (e) {
      if (e.code == 'booking.terms_changed') _reload();
      setState(() => error = e.message);
    } finally {
      setState(() => busy = false);
    }
  }

  Future<void> _book(String hash) {
    _pendingKey ??= newIdempotencyKey();
    return _act((api) => api.postIdempotent('/tasks/${widget.taskId}/bookings', {'terms_hash': hash}, _pendingKey), 'market.booked');
  }

  Future<void> _accept(String hash) {
    _pendingKey ??= newIdempotencyKey();
    return _act((api) => api.postIdempotent('/offers/${widget.offer!['id']}/accept', {'terms_hash': hash}, _pendingKey), 'market.booked');
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return FutureBuilder<List<Map<String, dynamic>>>(
      future: data,
      builder: (context, snap) {
        Scaffold shell(Widget body, [Widget? bottom]) => Scaffold(
          appBar: AppBar(title: Text(tr(context, 'market.task'))),
          body: body,
          bottomNavigationBar: bottom,
        );
        if (snap.connectionState != ConnectionState.done) return shell(Center(child: Text(tr(context, 'common.loading'))));
        if (snap.hasError) {
          return shell(
            Center(
              child: TextButton(onPressed: _reload, child: Text(tr(context, 'common.retry'))),
            ),
          );
        }
        final task = snap.data![0];
        final terms = snap.data![1]['terms'] as Map<String, dynamic>;
        final hash = snap.data![1]['terms_hash'] as String;
        final mine = task['my_assignment'] as Map<String, dynamic>?;
        final app = task['my_application'] as Map<String, dynamic>?;
        final booked = mine?['status'] == 'active';
        final eligible = task['eligible'] == true;
        final full = (task['open_slots'] as num? ?? 0) == 0;
        final contact = task['site_contact'] as Map<String, dynamic>?;
        final place = [task['address'] ?? '', distance(context, task['distance_m'])].where((x) => '$x'.isNotEmpty).join(' · ');
        final duration = task['duration_min'];

        final actions = <Widget>[
          if (booked) ...[
            RgBadge(tr(context, 'market.you_are_booked'), icon: Icons.check_circle_rounded, tone: RgTone.success),
            if (contact != null) _row(context, Icons.phone_outlined, '${contact['name'] ?? ''} ${contact['phone'] ?? ''}'),
          ] else if (eligible || widget.offer != null) ...[
            CheckboxListTile(
              key: const Key('agree-terms'),
              contentPadding: EdgeInsets.zero,
              dense: true,
              controlAffinity: ListTileControlAffinity.leading,
              value: agreed,
              onChanged: (v) => setState(() => agreed = v ?? false),
              title: Text(tr(context, 'market.agree')),
            ),
            if (widget.offer != null)
              FilledButton.icon(
                key: const Key('accept-offer'),
                icon: const Icon(Icons.event_available_rounded),
                onPressed: busy || !agreed ? null : () => _accept(hash),
                label: Text(tr(context, 'market.accept_offer')),
              )
            else if (task['assignment_method'] == 'instant' && !full)
              FilledButton.icon(
                key: const Key('book'),
                icon: const Icon(Icons.event_available_rounded),
                onPressed: busy || !agreed ? null : () => _book(hash),
                label: Text(tr(context, 'market.book')),
              )
            else if (task['assignment_method'] == 'application' && app == null)
              FilledButton.icon(
                key: const Key('apply'),
                icon: const Icon(Icons.send_rounded),
                onPressed: busy || !agreed ? null : () => _act((api) => api.postIdempotent('/tasks/${widget.taskId}/applications', {}), 'market.applied'),
                label: Text(tr(context, 'market.apply')),
              ),
            if (app != null) Text(tr(context, 'market.application_status', {'s': tr(context, 'status.${app['status']}')})),
            if (full && widget.offer == null && task['on_waitlist'] != true)
              Padding(
                padding: const EdgeInsets.only(top: 8),
                child: OutlinedButton(
                  onPressed: busy ? null : () => _act((api) => api.post('/tasks/${widget.taskId}/waitlist'), 'market.waitlisted'),
                  child: Text(tr(context, 'market.join_waitlist')),
                ),
              ),
            if (task['on_waitlist'] == true) Text(tr(context, 'market.on_waitlist')),
          ],
        ];

        final bottom = Material(
          color: theme.colorScheme.surface,
          elevation: 8,
          shadowColor: RafGoColors.brandNavy.withValues(alpha: 0.25),
          shape: const RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(RafGoRadius.cardLg))),
          child: Padding(
            padding: const EdgeInsets.fromLTRB(16, 14, 16, 12),
            child: SafeArea(
              top: false,
              child: Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Row(
                    children: [
                      Text(tr(context, 'sf.agreed_pay'), style: theme.textTheme.bodySmall),
                      const Spacer(),
                      Text(iqd(context, terms['pay_per_worker_iqd'] as num), style: rgNumStyle(theme.textTheme.titleLarge, size: 20)),
                    ],
                  ),
                  ...actions,
                ],
              ),
            ),
          ),
        );

        return shell(
          ListView(
            padding: const EdgeInsets.all(16),
            children: [
              RgHeroCard(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    RgBadge(orgName(context, task), icon: Icons.storefront_rounded, tone: RgTone.accent),
                    const SizedBox(height: 10),
                    Text(task['title'] as String, style: theme.textTheme.headlineMedium),
                    if (task['description'] != null)
                      Padding(
                        padding: const EdgeInsets.only(top: 6),
                        child: Text(task['description'] as String, style: theme.textTheme.bodyMedium?.copyWith(color: theme.colorScheme.onSurfaceVariant)),
                      ),
                    const SizedBox(height: 12),
                    Wrap(
                      spacing: 8,
                      runSpacing: 8,
                      children: [
                        RgBadge(when(context, task['starts_at'] as String, task['ends_at'] as String), icon: Icons.schedule_rounded),
                        if (duration is num) RgBadge('$duration ${tr(context, 'sf.minutes')}', icon: Icons.timer_outlined),
                        if (task['is_urgent'] == true) RgBadge(tr(context, 'market.urgent'), icon: Icons.bolt_rounded, tone: RgTone.warning),
                      ],
                    ),
                  ],
                ),
              ),
              const SizedBox(height: 12),
              Card(
                margin: EdgeInsets.zero,
                child: Padding(
                  padding: const EdgeInsets.all(16),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      if (place.isNotEmpty) _tile(context, Icons.location_on_rounded, place),
                      Align(alignment: AlignmentDirectional.centerStart, child: DirectionsButton(task: task)),
                      _tile(context, Icons.group_outlined, tr(context, 'market.places', {'n': '${task['open_slots']}'})),
                      if (task['sop_summary'] != null) _tile(context, Icons.checklist_rounded, task['sop_summary'] as String),
                    ],
                  ),
                ),
              ),
              CompanyTrustSection(task: task),
              const SizedBox(height: 12),
              Card(
                margin: EdgeInsets.zero,
                child: Padding(
                  padding: const EdgeInsets.all(16),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(tr(context, 'market.terms'), style: theme.textTheme.titleMedium),
                      const SizedBox(height: 8),
                      _tile(context, Icons.payments_outlined, iqd(context, terms['pay_per_worker_iqd'] as num)),
                      _tile(context, Icons.event_available, tr(context, 'payment_term.${terms['payment_term']}', {'n': '${terms['payment_term_days'] ?? ''}'})),
                      _tile(context, Icons.info_outline, tr(context, 'market.money_note')),
                      _tile(context, Icons.policy_outlined, tr(context, 'market.cancel_policy')),
                    ],
                  ),
                ),
              ),
              if (!eligible && task['ineligible_reason'] != null && !booked)
                Padding(
                  padding: const EdgeInsets.only(top: 12),
                  child: RgBadge(tr(context, 'eligibility.${task['ineligible_reason']}'), icon: Icons.info_outline_rounded, tone: RgTone.danger),
                ),
              if (notice != null)
                Padding(
                  padding: const EdgeInsets.only(top: 12),
                  child: RgBadge(notice!, icon: Icons.check_circle_rounded, tone: RgTone.success),
                ),
              if (error != null)
                Padding(
                  padding: const EdgeInsets.only(top: 12),
                  child: Text(error!, style: TextStyle(color: theme.colorScheme.error)),
                ),
            ],
          ),
          bottom,
        );
      },
    );
  }

  Widget _tile(BuildContext context, IconData icon, String text) => Padding(
    padding: const EdgeInsets.symmetric(vertical: 6),
    child: Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        RgIconTile(icon, size: 32),
        const SizedBox(width: 10),
        Expanded(
          child: Padding(padding: const EdgeInsets.only(top: 6), child: Text(text)),
        ),
      ],
    ),
  );

  Widget _row(BuildContext context, IconData icon, String text) => Padding(
    padding: const EdgeInsets.symmetric(vertical: 4),
    child: Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Icon(icon, size: 20),
        const SizedBox(width: 8),
        Expanded(child: Text(text)),
      ],
    ),
  );
}
