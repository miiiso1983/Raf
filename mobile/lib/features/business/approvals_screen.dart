import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../core/api_client.dart';
import '../../l10n/strings.dart';
import '../market/market_format.dart';

/// Unified Approval Center on mobile (REQ-APR-002): requests waiting for my decision, single or bulk approval,
/// and reject / return with a reason. The server enforces who may decide (never one's own request, REQ-APR-004).
class ApprovalsScreen extends StatefulWidget {
  const ApprovalsScreen({super.key, required this.orgId});
  final String orgId;

  @override
  State<ApprovalsScreen> createState() => _ApprovalsScreenState();
}

class _ApprovalsScreenState extends State<ApprovalsScreen> {
  Future<Map<String, dynamic>>? data;
  String? message;
  bool busy = false;

  String get base => '/organizations/${widget.orgId}/approvals';

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    data ??= SessionScope.of(context).api.get('$base?box=inbox');
  }

  Future<void> _reload() async {
    final f = SessionScope.of(context).api.get('$base?box=inbox');
    setState(() {
      data = f;
    });
    await f.catchError((_) => <String, dynamic>{});
  }

  Future<String?> _reason(String title) {
    final c = TextEditingController();
    return showDialog<String>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text(title),
        content: TextField(
          key: const Key('dialog-input'),
          controller: c,
          autofocus: true,
          maxLines: 3,
          decoration: InputDecoration(hintText: tr(ctx, 'apr.reason')),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(ctx),
            child: Text(tr(ctx, 'common.cancel')),
          ),
          FilledButton(
            key: const Key('dialog-ok'),
            onPressed: () => Navigator.pop(ctx, c.text.trim()),
            child: Text(tr(ctx, 'common.confirm')),
          ),
        ],
      ),
    );
  }

  Future<void> _run(
    Future<Map<String, dynamic>> Function() call,
    String Function(Map<String, dynamic>) ok,
  ) async {
    setState(() => busy = true);
    try {
      final r = await call();
      if (!mounted) return;
      setState(() => message = ok(r));
      await _reload();
    } on ApiException catch (e) {
      if (mounted) setState(() => message = e.message);
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<void> _decide(Map<String, dynamic> r, String decision) async {
    String? reason;
    if (decision != 'approve') {
      reason = await _reason(tr(context, 'apr.$decision'));
      if (reason == null || reason.isEmpty || !mounted) return;
    }
    final api = SessionScope.of(context).api;
    await _run(
      () => api.post('$base/${r['id']}/decision', {
        'decision': decision,
        'reason': reason,
      }),
      (res) => tr(
        context,
        res['status'] == 'pending'
            ? 'apr.done.next'
            : 'apr.done.${res['status']}',
      ),
    );
  }

  Future<void> _approveAll(List<Map<String, dynamic>> items) async {
    final api = SessionScope.of(context).api;
    await _run(
      () => api.post('$base/bulk', {
        'ids': items.map((r) => r['id']).toList(),
        'decision': 'approve',
      }),
      (res) => tr(context, 'apr.bulk_done', {
        'ok': '${res['succeeded']}',
        'failed': '${res['failed']}',
      }),
    );
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'apr.title'))),
      body: Column(
        children: [
          if (message != null)
            Padding(
              padding: const EdgeInsets.fromLTRB(16, 12, 16, 0),
              child: Card(
                child: Padding(
                  padding: const EdgeInsets.all(12),
                  child: Text(message!, key: const Key('apr-message')),
                ),
              ),
            ),
          Expanded(
            child: RefreshIndicator(
              onRefresh: _reload,
              child: FutureBuilder<Map<String, dynamic>>(
                future: data,
                builder: (context, snap) {
                  if (snap.connectionState != ConnectionState.done) {
                    return Center(child: Text(tr(context, 'common.loading')));
                  }
                  if (snap.hasError) {
                    return Center(
                      child: TextButton(
                        onPressed: _reload,
                        child: Text(tr(context, 'common.retry')),
                      ),
                    );
                  }
                  final items = ((snap.data!['data'] as List?) ?? const [])
                      .cast<Map<String, dynamic>>()
                      .where((r) => r['can_decide'] == true)
                      .toList();
                  if (items.isEmpty) {
                    return ListView(
                      children: [
                        Padding(
                          padding: const EdgeInsets.all(32),
                          child: Center(child: Text(tr(context, 'apr.none'))),
                        ),
                      ],
                    );
                  }
                  final theme = Theme.of(context);
                  return ListView(
                    padding: const EdgeInsets.fromLTRB(16, 16, 16, 96),
                    children: [
                      if (items.length > 1)
                        FilledButton(
                          key: const Key('approve-all'),
                          onPressed: busy ? null : () => _approveAll(items),
                          child: Text(
                            tr(context, 'apr.approve_all', {
                              'n': '${items.length}',
                            }),
                          ),
                        ),
                      for (final r in items)
                        Card(
                          key: Key('approval-${r['id']}'),
                          child: Padding(
                            padding: const EdgeInsets.all(16),
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(
                                  '${(r['task'] as Map?)?['title'] ?? ''}',
                                  style: theme.textTheme.titleMedium,
                                ),
                                Text(
                                  '${(r['requested_by'] as Map?)?['name'] ?? ''} · ${iqd(context, (r['amount_iqd'] as num?) ?? 0)}',
                                ),
                                Text(
                                  tr(context, 'apr.step_of', {
                                    'n': '${r['current_step']}',
                                    'total': '${r['steps_total']}',
                                  }),
                                  style: theme.textTheme.bodySmall,
                                ),
                                const SizedBox(height: 8),
                                Wrap(
                                  spacing: 8,
                                  children: [
                                    FilledButton(
                                      key: Key('approve-${r['id']}'),
                                      onPressed: busy
                                          ? null
                                          : () => _decide(r, 'approve'),
                                      child: Text(tr(context, 'apr.approve')),
                                    ),
                                    OutlinedButton(
                                      key: Key('return-${r['id']}'),
                                      onPressed: busy
                                          ? null
                                          : () => _decide(r, 'return'),
                                      child: Text(tr(context, 'apr.return')),
                                    ),
                                    TextButton(
                                      key: Key('reject-${r['id']}'),
                                      onPressed: busy
                                          ? null
                                          : () => _decide(r, 'reject'),
                                      child: Text(tr(context, 'apr.reject')),
                                    ),
                                  ],
                                ),
                              ],
                            ),
                          ),
                        ),
                    ],
                  );
                },
              ),
            ),
          ),
        ],
      ),
    );
  }
}
