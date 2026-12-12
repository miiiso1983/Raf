import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../l10n/strings.dart';
import '../market/market_format.dart';
import '../market/tab_visit.dart';
import 'receivable_screen.dart';

/// "My earnings": what each requester owes me for approved work (REQ-FIN-004). Money moves directly between the parties;
/// RafGo only records it, so the worker's own confirmation is what makes a receivable paid.
class EarningsScreen extends StatefulWidget {
  const EarningsScreen({super.key});

  @override
  State<EarningsScreen> createState() => _EarningsScreenState();
}

class _EarningsScreenState extends State<EarningsScreen> with RefreshOnVisit<Map<String, dynamic>, EarningsScreen> {
  Future<Map<String, dynamic>>? data;

  @override
  Future<Map<String, dynamic>> fetch() => SessionScope.of(context).api.get('/me/receivables');

  @override
  void show(Future<Map<String, dynamic>> loaded) => data = loaded;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    data ??= fetch();
  }

  Future<void> _reload() async {
    final f = fetch();
    setState(() {
      data = f;
    });
    await f.catchError((_) => <String, dynamic>{});
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'fin.title'))),
      body: RefreshIndicator(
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
            final totals =
                (snap.data!['totals'] as Map?)?.cast<String, dynamic>() ??
                const {};
            final items = ((snap.data!['data'] as List?) ?? const [])
                .cast<Map<String, dynamic>>();
            final theme = Theme.of(context);
            return ListView(
              padding: const EdgeInsets.all(16),
              children: [
                Card(
                  child: Padding(
                    padding: const EdgeInsets.all(16),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          tr(context, 'fin.expected'),
                          style: theme.textTheme.labelLarge,
                        ),
                        Text(
                          iqd(context, (totals['expected_iqd'] as num?) ?? 0),
                          key: const Key('expected-total'),
                          style: theme.textTheme.headlineSmall,
                        ),
                        if (((totals['to_confirm'] as num?) ?? 0) > 0)
                          Padding(
                            padding: const EdgeInsets.only(top: 8),
                            child: Text(
                              tr(context, 'fin.to_confirm', {
                                'n': '${totals['to_confirm']}',
                              }),
                              style: TextStyle(color: theme.colorScheme.error),
                            ),
                          ),
                        Padding(
                          padding: const EdgeInsets.only(top: 8),
                          child: Text(
                            '${tr(context, 'fin.received')}: ${iqd(context, (totals['received_iqd'] as num?) ?? 0)}',
                          ),
                        ),
                      ],
                    ),
                  ),
                ),
                Padding(
                  padding: const EdgeInsets.symmetric(vertical: 8),
                  child: Text(
                    tr(context, 'fin.direct_note'),
                    style: theme.textTheme.bodySmall,
                  ),
                ),
                if (items.isEmpty)
                  Padding(
                    padding: const EdgeInsets.all(24),
                    child: Text(
                      tr(context, 'fin.none'),
                      textAlign: TextAlign.center,
                    ),
                  ),
                for (final r in items)
                  Card(
                    child: ListTile(
                      key: Key('receivable-${r['id']}'),
                      title: Text('${(r['task'] as Map?)?['title'] ?? ''}'),
                      subtitle: Text(
                        [
                          '${(r['organization'] as Map?)?['name'] ?? ''}',
                          tr(context, 'status.${r['status']}'),
                          if (r['overdue'] == true) tr(context, 'fin.overdue'),
                          if (r['dispute_open'] == true)
                            tr(context, 'fin.disputed'),
                        ].where((s) => s.isNotEmpty).join(' · '),
                      ),
                      trailing: Text(
                        iqd(context, (r['outstanding_iqd'] as num?) ?? 0),
                      ),
                      onTap: () async {
                        await Navigator.of(context).push(
                          MaterialPageRoute<void>(
                            builder: (_) => ReceivableScreen(id: '${r['id']}'),
                          ),
                        );
                        await _reload();
                      },
                    ),
                  ),
              ],
            );
          },
        ),
      ),
    );
  }
}
