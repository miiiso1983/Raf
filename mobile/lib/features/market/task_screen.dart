import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../core/api_client.dart';
import '../../core/directions.dart';
import '../../l10n/strings.dart';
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
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'market.task'))),
      body: FutureBuilder<List<Map<String, dynamic>>>(
        future: data,
        builder: (context, snap) {
          if (snap.connectionState != ConnectionState.done) return Center(child: Text(tr(context, 'common.loading')));
          if (snap.hasError) {
            return Center(
              child: TextButton(onPressed: _reload, child: Text(tr(context, 'common.retry'))),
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
          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              Text(task['title'] as String, style: theme.textTheme.headlineSmall),
              Text(orgName(context, task)),
              const SizedBox(height: 12),
              _row(context, Icons.schedule, when(context, task['starts_at'] as String, task['ends_at'] as String)),
              _row(context, Icons.place_outlined, [task['address'] ?? '', distance(context, task['distance_m'])].where((x) => '$x'.isNotEmpty).join(' · ')),
              Align(alignment: AlignmentDirectional.centerStart, child: DirectionsButton(task: task)),
              _row(context, Icons.people_outline, tr(context, 'market.places', {'n': '${task['open_slots']}'})),
              if (task['sop_summary'] != null) _row(context, Icons.checklist, task['sop_summary'] as String),
              if (task['description'] != null) Padding(padding: const EdgeInsets.only(top: 8), child: Text(task['description'] as String)),
              CompanyTrustSection(task: task),
              const Divider(height: 32),
              Text(tr(context, 'market.terms'), style: theme.textTheme.titleMedium),
              const SizedBox(height: 8),
              _row(context, Icons.payments_outlined, iqd(context, terms['pay_per_worker_iqd'] as num)),
              _row(context, Icons.event_available, tr(context, 'payment_term.${terms['payment_term']}', {'n': '${terms['payment_term_days'] ?? ''}'})),
              _row(context, Icons.info_outline, tr(context, 'market.money_note')),
              _row(context, Icons.policy_outlined, tr(context, 'market.cancel_policy')),
              if (!eligible && task['ineligible_reason'] != null && !booked)
                Padding(
                  padding: const EdgeInsets.only(top: 12),
                  child: Text(tr(context, 'eligibility.${task['ineligible_reason']}'), style: TextStyle(color: theme.colorScheme.error)),
                ),
              if (notice != null)
                Padding(
                  padding: const EdgeInsets.only(top: 12),
                  child: Text(notice!, style: TextStyle(color: theme.colorScheme.primary)),
                ),
              if (error != null)
                Padding(
                  padding: const EdgeInsets.only(top: 12),
                  child: Text(error!, style: TextStyle(color: theme.colorScheme.error)),
                ),
              const SizedBox(height: 16),
              if (booked) ...[
                Text(tr(context, 'market.you_are_booked'), style: theme.textTheme.titleMedium),
                if (contact != null) _row(context, Icons.phone_outlined, '${contact['name'] ?? ''} ${contact['phone'] ?? ''}'),
              ] else if (eligible || widget.offer != null) ...[
                CheckboxListTile(
                  key: const Key('agree-terms'),
                  contentPadding: EdgeInsets.zero,
                  value: agreed,
                  onChanged: (v) => setState(() => agreed = v ?? false),
                  title: Text(tr(context, 'market.agree')),
                ),
                if (widget.offer != null)
                  FilledButton(
                    key: const Key('accept-offer'),
                    onPressed: busy || !agreed ? null : () => _accept(hash),
                    child: Text(tr(context, 'market.accept_offer')),
                  )
                else if (task['assignment_method'] == 'instant' && !full)
                  FilledButton(key: const Key('book'), onPressed: busy || !agreed ? null : () => _book(hash), child: Text(tr(context, 'market.book')))
                else if (task['assignment_method'] == 'application' && app == null)
                  FilledButton(
                    key: const Key('apply'),
                    onPressed: busy || !agreed ? null : () => _act((api) => api.postIdempotent('/tasks/${widget.taskId}/applications', {}), 'market.applied'),
                    child: Text(tr(context, 'market.apply')),
                  ),
                if (app != null) Text(tr(context, 'market.application_status', {'s': tr(context, 'status.${app['status']}')})),
                if (full && widget.offer == null && task['on_waitlist'] != true)
                  OutlinedButton(
                    onPressed: busy ? null : () => _act((api) => api.post('/tasks/${widget.taskId}/waitlist'), 'market.waitlisted'),
                    child: Text(tr(context, 'market.join_waitlist')),
                  ),
                if (task['on_waitlist'] == true) Text(tr(context, 'market.on_waitlist')),
              ],
            ],
          );
        },
      ),
    );
  }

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
