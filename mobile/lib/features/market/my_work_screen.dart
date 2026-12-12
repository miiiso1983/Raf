import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../core/api_client.dart';
import '../../l10n/strings.dart';
import '../shell/status_chip.dart';
import '../trust/disputes_screen.dart';
import '../trust/rating_screen.dart';
import 'market_format.dart';
import '../field/work_screen.dart';
import 'tab_visit.dart';
import 'task_screen.dart';
import 'waitlist_screen.dart';
import 'work_calendar_screen.dart';

/// Offers waiting for an answer, then the worker's bookings in time order (REQ-ASG-012).
class MyWorkScreen extends StatefulWidget {
  const MyWorkScreen({super.key});

  @override
  State<MyWorkScreen> createState() => _MyWorkScreenState();
}

class _MyWorkScreenState extends State<MyWorkScreen> with RefreshOnVisit<List<Map<String, dynamic>>, MyWorkScreen> {
  Future<List<Map<String, dynamic>>>? data;
  String? error;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    data ??= fetch();
  }

  @override
  void show(Future<List<Map<String, dynamic>>> loaded) => data = loaded;

  @override
  Future<List<Map<String, dynamic>>> fetch() {
    final api = SessionScope.of(context).api;
    return Future.wait([api.get('/me/offers'), api.get('/me/assignments')]);
  }

  Future<void> _reload() async {
    final f = fetch();
    setState(() {
      data = f;
    });
    await f.catchError((_) => <Map<String, dynamic>>[]);
  }

  /// A booking or an offer may change in there, so the list is read again on the way back.
  Future<void> _push(Widget screen) async {
    await Navigator.of(context).push(MaterialPageRoute(builder: (_) => screen));
    if (mounted) await _reload();
  }

  Future<void> _decline(Map<String, dynamic> offer) async {
    try {
      await SessionScope.of(context).api.post('/offers/${offer['id']}/decline');
    } on ApiException catch (e) {
      setState(() => error = e.message);
    }
    await _reload();
  }

  Future<void> _cancel(Map<String, dynamic> a) async {
    final reason = TextEditingController();
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text(tr(ctx, 'market.cancel_booking')),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Text(tr(ctx, 'market.cancel_warning')),
            TextField(
              key: const Key('cancel-reason'),
              controller: reason,
              decoration: InputDecoration(labelText: tr(ctx, 'market.reason')),
            ),
          ],
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text(tr(ctx, 'common.back'))),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text(tr(ctx, 'market.cancel_booking'))),
        ],
      ),
    );
    if (ok != true || !mounted) return;
    try {
      await SessionScope.of(context).api.postIdempotent('/me/assignments/${a['id']}/cancel', {'reason': reason.text});
      setState(() => error = null);
    } on ApiException catch (e) {
      setState(() => error = e.message);
    }
    await _reload();
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'market.my_work')), actions: commonActions(context)),
      body: RefreshIndicator(
        onRefresh: _reload,
        child: FutureBuilder<List<Map<String, dynamic>>>(
          future: data,
          builder: (context, snap) {
            if (snap.connectionState != ConnectionState.done) return Center(child: Text(tr(context, 'common.loading')));
            if (snap.hasError) {
              return Center(
                child: TextButton(onPressed: _reload, child: Text(tr(context, 'common.retry'))),
              );
            }
            final offers = ((snap.data![0]['data'] as List?) ?? const []).cast<Map<String, dynamic>>();
            final bookings = ((snap.data![1]['data'] as List?) ?? const []).cast<Map<String, dynamic>>();
            return ListView(
              padding: const EdgeInsets.all(12),
              children: [
                if (error != null) Text(error!, style: TextStyle(color: theme.colorScheme.error)),
                Row(children: [
                  Expanded(child: OutlinedButton.icon(key: const Key('open-calendar'), icon: const Icon(Icons.calendar_month_outlined), label: Text(tr(context, 'cal.title')), onPressed: () => _push(const WorkCalendarScreen()))),
                  const SizedBox(width: 8),
                  Expanded(child: OutlinedButton.icon(key: const Key('open-waitlist'), icon: const Icon(Icons.hourglass_top), label: Text(tr(context, 'wait.title')), onPressed: () => _push(const WaitlistScreen()))),
                ]),
                const SizedBox(height: 12),
                Text(tr(context, 'market.offers'), style: theme.textTheme.titleMedium),
                if (offers.isEmpty) Padding(padding: const EdgeInsets.all(8), child: Text(tr(context, 'market.no_offers'))),
                for (final o in offers)
                  Card(
                    child: ListTile(
                      title: Text((o['task'] as Map)['title'] as String),
                      subtitle: Text(
                        '${iqd(context, (o['task'] as Map)['pay_per_worker_iqd'] as num)}\n${tr(context, 'market.offer_expires')} ${when(context, o['expires_at'] as String, o['expires_at'] as String).split(' · ').first} ${baghdad(o['expires_at'] as String).toIso8601String().substring(11, 16)}',
                      ),
                      isThreeLine: true,
                      onTap: () async {
                        await Navigator.of(context).push(
                          MaterialPageRoute(
                            builder: (_) => TaskScreen(taskId: (o['task'] as Map)['id'] as String, offer: o),
                          ),
                        );
                        _reload();
                      },
                      trailing: TextButton(onPressed: () => _decline(o), child: Text(tr(context, 'market.decline'))),
                    ),
                  ),
                const SizedBox(height: 16),
                Text(tr(context, 'market.bookings'), style: theme.textTheme.titleMedium),
                if (bookings.isEmpty) Padding(padding: const EdgeInsets.all(8), child: Text(tr(context, 'market.no_bookings'))),
                for (final a in bookings)
                  Card(
                    child: Column(mainAxisSize: MainAxisSize.min, children: [
                    ListTile(
                      title: Text((a['task'] as Map)['title'] as String),
                      subtitle: Text(when(context, a['starts_at'] as String, a['ends_at'] as String)),
                      onTap: () async {
                        // Active and finished bookings open the field-work screen; cancelled ones show the task.
                        await Navigator.of(context).push(
                          MaterialPageRoute(
                            builder: (_) => ['active', 'completed', 'no_show'].contains(a['status'])
                                ? WorkScreen(assignmentId: a['id'] as String)
                                : TaskScreen(taskId: (a['task'] as Map)['id'] as String),
                          ),
                        );
                        _reload();
                      },
                      trailing: a['status'] == 'active'
                          ? TextButton(key: Key('cancel-${a['id']}'), onPressed: () => _cancel(a), child: Text(tr(context, 'market.cancel_booking')))
                          : StatusChip(a['status'] as String),
                    ),
                    if (a['status'] == 'completed')
                      Padding(
                        padding: const EdgeInsetsDirectional.only(start: 8, end: 8, bottom: 8),
                        child: Wrap(spacing: 8, children: [
                          OutlinedButton.icon(
                            key: Key('rate-${a['id']}'),
                            icon: const Icon(Icons.star_outline_rounded, size: 18),
                            label: Text(tr(context, 'market.rate')),
                            onPressed: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => RatingScreen(assignmentId: a['id'] as String, title: (a['task'] as Map)['title'] as String))),
                          ),
                          TextButton.icon(
                            key: Key('dispute-${a['id']}'),
                            icon: const Icon(Icons.gavel_rounded, size: 18),
                            label: Text(tr(context, 'market.dispute')),
                            onPressed: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => OpenDisputeScreen(assignmentId: a['id'] as String))),
                          ),
                        ]),
                      ),
                    ]),
                  ),
              ],
            );
          },
        ),
      ),
    );
  }
}
