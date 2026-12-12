import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../core/api_client.dart';
import '../../l10n/strings.dart';
import '../../theme/rg_widgets.dart';
import 'market_format.dart';
import 'task_screen.dart';

/// Every waitlist the worker joined and how it ended (REQ-ASG-008).
class WaitlistScreen extends StatefulWidget {
  const WaitlistScreen({super.key});

  @override
  State<WaitlistScreen> createState() => _WaitlistScreenState();
}

class _WaitlistScreenState extends State<WaitlistScreen> {
  List<Map<String, dynamic>>? rows;
  bool failed = false;
  bool busy = false;
  String? error;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (rows == null && !failed) _load();
  }

  Future<void> _load() async {
    try {
      final r = await SessionScope.of(context).api.get('/me/waitlist');
      if (!mounted) return;
      setState(() {
        rows = (r['data'] as List).cast<Map<String, dynamic>>();
        failed = false;
      });
    } on Exception {
      if (mounted) setState(() => failed = true);
    }
  }

  Future<void> _leave(String taskId) async {
    setState(() {
      busy = true;
      error = null;
    });
    try {
      await SessionScope.of(context).api.delete('/tasks/$taskId/waitlist');
    } on ApiException catch (e) {
      if (mounted) setState(() => error = e.message);
    } on Exception {
      if (mounted) setState(() => error = tr(context, 'field.failed'));
    }
    if (!mounted) return;
    setState(() => busy = false);
    await _load();
  }

  Future<void> _open(Map<String, dynamic> row) async {
    await Navigator.of(context).push(
      MaterialPageRoute(
        builder: (_) => TaskScreen(
          taskId: (row['task'] as Map)['id'] as String,
          offer: row['status'] == 'offered' ? row['offer'] as Map<String, dynamic>? : null,
        ),
      ),
    );
    if (mounted) await _load();
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final list = rows;
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'wait.title'))),
      body: list == null
          ? Center(child: failed ? TextButton(onPressed: _load, child: Text(tr(context, 'common.retry'))) : Text(tr(context, 'common.loading')))
          : RefreshIndicator(
              onRefresh: _load,
              child: ListView(
                padding: const EdgeInsets.all(12),
                children: [
                  Padding(padding: const EdgeInsets.all(8), child: Text(tr(context, 'wait.hint'))),
                  if (failed) TextButton(onPressed: _load, child: Text(tr(context, 'common.retry'))),
                  if (error != null) Padding(padding: const EdgeInsets.all(8), child: Text(error!, style: TextStyle(color: theme.colorScheme.error))),
                  if (list.isEmpty) Padding(padding: const EdgeInsets.all(24), child: Center(child: Text(tr(context, 'wait.none')))),
                  for (final r in list) _card(context, r),
                ],
              ),
            ),
    );
  }

  Widget _card(BuildContext context, Map<String, dynamic> r) {
    final task = r['task'] as Map<String, dynamic>;
    final status = r['status'] as String;
    final offer = r['offer'] as Map<String, dynamic>?;
    final live = status == 'waiting' || status == 'offered';
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text('${task['title']}', style: const TextStyle(fontWeight: FontWeight.w700)),
            const SizedBox(height: 4),
            Text(when(context, task['starts_at'] as String, task['ends_at'] as String)),
            const SizedBox(height: 8),
            RgMetaPill(
              switch (status) {
                'waiting' => Icons.hourglass_top,
                'offered' => Icons.local_offer_outlined,
                'booked' => Icons.verified,
                _ => Icons.do_not_disturb_on_outlined,
              },
              tr(context, 'wait.status.$status'),
              color: live || status == 'booked' ? rgAccentText(context) : null,
            ),
            if (status == 'offered' && offer != null)
              Padding(
                padding: const EdgeInsets.only(top: 6),
                child: Text('${tr(context, 'market.offer_expires')}: ${when(context, offer['expires_at'] as String, offer['expires_at'] as String).split('–').first}'),
              ),
            if (live || status == 'booked') const SizedBox(height: 6),
            if (live || status == 'booked')
              Wrap(spacing: 8, children: [
                if (status == 'offered')
                  FilledButton(key: Key('offer-${task['id']}'), onPressed: () => _open(r), child: Text(tr(context, 'wait.see_offer')))
                else
                  TextButton(onPressed: () => _open(r), child: Text(tr(context, 'wait.see_task'))),
                if (status == 'waiting') TextButton(key: Key('leave-${task['id']}'), onPressed: busy ? null : () => _leave(task['id'] as String), child: Text(tr(context, 'wait.leave'))),
              ]),
          ],
        ),
      ),
    );
  }
}
