import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../core/api_client.dart';
import '../../l10n/strings.dart';
import '../market/market_format.dart';

/// One receivable: breakdown, the requester's payment records, and my answer to each (confirm, partial, not received),
/// or a dispute. Each answer is sent once with its own Idempotency-Key.
class ReceivableScreen extends StatefulWidget {
  const ReceivableScreen({super.key, required this.id});

  final String id;

  @override
  State<ReceivableScreen> createState() => _ReceivableScreenState();
}

class _ReceivableScreenState extends State<ReceivableScreen> {
  Map<String, dynamic>? r;
  String? message;
  bool busy = false;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (r == null) _load();
  }

  Future<void> _load() async {
    final api = SessionScope.of(context).api;
    try {
      final d = await api.get('/me/receivables/${widget.id}');
      if (mounted) setState(() => r = d);
    } on ApiException catch (e) {
      if (mounted) setState(() => message = e.message);
    }
  }

  Future<void> _send(
    String path,
    Map<String, dynamic> body,
    String done,
  ) async {
    final api = SessionScope.of(context).api;
    setState(() => busy = true);
    try {
      final d = await api.postIdempotent(
        '/me/receivables/${widget.id}/$path',
        body,
      );
      if (mounted) {
        setState(() {
          r = d;
          message = done;
        });
      }
    } on ApiException catch (e) {
      if (mounted) setState(() => message = e.message);
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<String?> _ask(String title, {bool number = false, String? hint}) {
    final c = TextEditingController();
    return showDialog<String>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text(title),
        content: TextField(
          key: const Key('dialog-input'),
          controller: c,
          autofocus: true,
          keyboardType: number ? TextInputType.number : TextInputType.multiline,
          maxLines: number ? 1 : 3,
          decoration: InputDecoration(hintText: hint),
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

  Future<void> _partial(Map<String, dynamic> p) async {
    final v = await _ask(tr(context, 'fin.how_much'), number: true);
    final amount = int.tryParse((v ?? '').replaceAll(',', ''));
    if (amount == null || !mounted) return;
    await _send('confirmations', {
      'outcome': 'confirmed_partial',
      'payment_id': p['id'],
      'amount_iqd': amount,
    }, tr(context, 'fin.sent'));
  }

  Future<void> _dispute() async {
    final reason = await _ask(
      tr(context, 'fin.dispute'),
      hint: tr(context, 'fin.dispute_hint'),
    );
    if (reason == null || reason.length < 10 || !mounted) {
      if (reason != null && mounted) {
        setState(() => message = tr(context, 'fin.reason_short'));
      }
      return;
    }
    await _send('disputes', {
      'reason': reason,
    }, tr(context, 'fin.dispute_sent'));
  }

  @override
  Widget build(BuildContext context) {
    final d = r;
    final theme = Theme.of(context);
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'fin.receivable'))),
      body: d == null
          ? Center(child: Text(message ?? tr(context, 'common.loading')))
          : Column(
              children: [
                // Kept outside the list so the latest result stays visible wherever the list is scrolled.
                if (message != null)
                  Card(
                    key: const Key('fin-message'),
                    margin: const EdgeInsets.all(12),
                    child: Padding(
                      padding: const EdgeInsets.all(12),
                      child: Text(message!),
                    ),
                  ),
                Expanded(child: _details(context, d, theme)),
              ],
            ),
    );
  }

  Widget _details(
    BuildContext context,
    Map<String, dynamic> d,
    ThemeData theme,
  ) => ListView(
    padding: const EdgeInsets.fromLTRB(16, 16, 16, 96),
    children: [
      Text(
        '${(d['task'] as Map?)?['title'] ?? ''}',
        style: theme.textTheme.titleLarge,
      ),
      Text('${(d['organization'] as Map?)?['name'] ?? ''}'),
      const SizedBox(height: 8),
      Chip(label: Text(tr(context, 'status.${d['status']}'))),
      _row(context, 'fin.total', iqd(context, d['total_iqd'] as num)),
      _row(
        context,
        'fin.confirmed',
        iqd(context, d['confirmed_paid_iqd'] as num),
      ),
      _row(
        context,
        'fin.outstanding',
        iqd(context, d['outstanding_iqd'] as num),
      ),
      if (d['due_at'] != null)
        _row(
          context,
          'fin.due',
          baghdad('${d['due_at']}')
              .toIso8601String()
              .substring(0, 16)
              .replaceFirst('T', ' '),
        ),
      const Divider(),
      for (final l
          in ((d['lines'] as List?) ?? const []).cast<Map<String, dynamic>>())
        _row(
          context,
          'fin.line.${l['kind']}',
          iqd(context, l['amount_iqd'] as num),
        ),
      const Divider(),
      Text(tr(context, 'fin.payments'), style: theme.textTheme.titleMedium),
      if (((d['payments'] as List?) ?? const []).isEmpty)
        Padding(
          padding: const EdgeInsets.all(8),
          child: Text(tr(context, 'fin.no_payments')),
        ),
      for (final p
          in ((d['payments'] as List?) ?? const [])
              .cast<Map<String, dynamic>>())
        _payment(context, p),
      const SizedBox(height: 16),
      if (d['status'] != 'paid' &&
          d['status'] != 'written_off' &&
          (d['outstanding_iqd'] as num) > 0) ...[
        OutlinedButton(
          key: const Key('confirm-all'),
          onPressed: busy
              ? null
              : () => _send('confirmations', {
                  'outcome': 'confirmed_full',
                }, tr(context, 'fin.thanks')),
          child: Text(tr(context, 'fin.received_all')),
        ),
        if (d['dispute_open'] != true)
          TextButton(
            key: const Key('open-dispute'),
            onPressed: busy ? null : _dispute,
            child: Text(tr(context, 'fin.dispute')),
          ),
      ],
      if (d['dispute_open'] == true)
        Text(
          tr(context, 'fin.dispute_open'),
          style: TextStyle(color: theme.colorScheme.error),
        ),
      Padding(
        padding: const EdgeInsets.only(top: 16),
        child: Text(
          tr(context, 'fin.direct_note'),
          style: theme.textTheme.bodySmall,
        ),
      ),
    ],
  );

  Widget _row(BuildContext context, String label, String value) => Padding(
    padding: const EdgeInsets.symmetric(vertical: 4),
    child: Row(
      children: [
        Expanded(child: Text(tr(context, label))),
        Text(value),
      ],
    ),
  );

  Widget _payment(BuildContext context, Map<String, dynamic> p) {
    final confirmation = p['confirmation'] as Map?;
    final open = p['voided'] != true && confirmation == null;
    return Card(
      key: Key('payment-${p['id']}'),
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              '${iqd(context, p['amount_iqd'] as num)} · ${tr(context, 'fin.method.${p['method']}')} · ${p['paid_on']}',
            ),
            if (p['voided'] == true) Text(tr(context, 'fin.voided')),
            if (confirmation != null)
              Text(
                tr(context, 'fin.outcome.${confirmation['outcome']}', {
                  'amount': iqd(context, confirmation['amount_iqd'] as num),
                }),
              ),
            if (open) ...[
              Text(tr(context, 'fin.did_you_receive')),
              Wrap(
                spacing: 8,
                children: [
                  FilledButton(
                    key: Key('confirm-${p['id']}'),
                    onPressed: busy
                        ? null
                        : () => _send('confirmations', {
                            'outcome': 'confirmed_full',
                            'payment_id': p['id'],
                          }, tr(context, 'fin.thanks')),
                    child: Text(tr(context, 'fin.yes_received')),
                  ),
                  OutlinedButton(
                    key: Key('partial-${p['id']}'),
                    onPressed: busy ? null : () => _partial(p),
                    child: Text(tr(context, 'fin.partial')),
                  ),
                  TextButton(
                    key: Key('not-received-${p['id']}'),
                    onPressed: busy
                        ? null
                        : () => _send('confirmations', {
                            'outcome': 'not_received',
                            'payment_id': p['id'],
                          }, tr(context, 'fin.sent')),
                    child: Text(tr(context, 'fin.not_received')),
                  ),
                ],
              ),
            ],
          ],
        ),
      ),
    );
  }
}
