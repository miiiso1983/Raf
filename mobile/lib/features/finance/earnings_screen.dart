import 'package:intl/intl.dart';
import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../l10n/strings.dart';
import '../market/market_format.dart';
import '../../theme/rafgo_tokens.dart';
import '../../theme/rg_widgets.dart';
import 'receivable_screen.dart';

/// "My earnings": what each requester owes me for approved work (REQ-FIN-004). Money moves directly between the parties;
/// RafGo only records it, so the worker's own confirmation is what makes a receivable paid.
class EarningsScreen extends StatefulWidget {
  const EarningsScreen({super.key});

  @override
  State<EarningsScreen> createState() => _EarningsScreenState();
}

class _EarningsScreenState extends State<EarningsScreen> {
  Future<Map<String, dynamic>>? data;
  String tab = 'all';

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    data ??= SessionScope.of(context).api.get('/me/receivables');
  }

  Future<void> _reload() async {
    final f = SessionScope.of(context).api.get('/me/receivables');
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
            final expected = (totals['expected_iqd'] as num?) ?? 0;
            final received = (totals['received_iqd'] as num?) ?? 0;
            final sum = expected + received;
            final toConfirm = (totals['to_confirm'] as num?) ?? 0;
            final shown = items
                .where(
                  (r) => switch (tab) {
                    'confirmed' => r['status'] == 'paid',
                    'pending' => r['status'] != 'paid',
                    _ => true,
                  },
                )
                .toList();
            return ListView(
              padding: const EdgeInsets.all(16),
              children: [
                RgHeroCard(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        tr(context, 'fin.expected'),
                        style: theme.textTheme.bodyMedium?.copyWith(
                          color: theme.colorScheme.onSurfaceVariant,
                        ),
                      ),
                      const SizedBox(height: 4),
                      Text(
                        iqd(context, expected),
                        key: const Key('expected-total'),
                        style: rgNumStyle(
                          theme.textTheme.displaySmall,
                          size: 34,
                          weight: FontWeight.w800,
                        ),
                      ),
                      const SizedBox(height: 12),
                      ClipRRect(
                        borderRadius: BorderRadius.circular(RafGoRadius.pill),
                        child: LinearProgressIndicator(
                          value: sum == 0 ? 0 : received / sum,
                          minHeight: 8,
                        ),
                      ),
                      const SizedBox(height: 10),
                      Row(
                        children: [
                          Icon(
                            Icons.check_circle_rounded,
                            size: 16,
                            color: rgAccentText(context),
                          ),
                          const SizedBox(width: 4),
                          Flexible(
                            child: Text(
                              '${tr(context, 'fin.received')}: ${iqd(context, received)}',
                              style: theme.textTheme.labelSmall?.copyWith(
                                color: rgAccentText(context),
                              ),
                            ),
                          ),
                        ],
                      ),
                      if (toConfirm > 0)
                        Padding(
                          padding: const EdgeInsets.only(top: 10),
                          child: RgBadge(
                            tr(context, 'fin.to_confirm', {'n': '$toConfirm'}),
                            icon: Icons.hourglass_top_rounded,
                            tone: RgTone.warning,
                          ),
                        ),
                    ],
                  ),
                ),
                Padding(
                  padding: const EdgeInsets.symmetric(vertical: 12),
                  child: Text(
                    tr(context, 'fin.direct_note'),
                    style: theme.textTheme.bodySmall,
                  ),
                ),
                _Tabs(
                  selected: tab,
                  options: [
                    ('all', tr(context, 'sf.f_all')),
                    ('confirmed', tr(context, 'sf.f_confirmed')),
                    ('pending', tr(context, 'sf.f_pending')),
                  ],
                  onSelected: (v) => setState(() => tab = v),
                ),
                const SizedBox(height: 12),
                if (shown.isEmpty)
                  Padding(
                    padding: const EdgeInsets.all(24),
                    child: Text(
                      tr(context, 'fin.none'),
                      textAlign: TextAlign.center,
                    ),
                  ),
                if (shown.isNotEmpty)
                  Card(
                    margin: EdgeInsets.zero,
                    child: Padding(
                      padding: const EdgeInsets.all(10),
                      child: Column(
                        children: [
                          for (final r in shown)
                            Padding(
                              padding: const EdgeInsets.symmetric(vertical: 4),
                              child: _ReceivableRow(
                                r: r,
                                onTap: () async {
                                  await Navigator.of(context).push(
                                    MaterialPageRoute<void>(
                                      builder: (_) =>
                                          ReceivableScreen(id: '${r['id']}'),
                                    ),
                                  );
                                  await _reload();
                                },
                              ),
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
    );
  }
}

/// Segmented pill tabs (Soft Field): selected segment is a white pill on a tonal track.
class _Tabs extends StatelessWidget {
  const _Tabs({
    required this.selected,
    required this.options,
    required this.onSelected,
  });
  final String selected;
  final List<(String, String)> options;
  final ValueChanged<String> onSelected;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Container(
      padding: const EdgeInsets.all(4),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerHigh,
        borderRadius: BorderRadius.circular(RafGoRadius.pill),
      ),
      child: Row(
        children: [
          for (final (v, label) in options)
            Expanded(
              child: GestureDetector(
                key: Key('tab-$v'),
                onTap: () => onSelected(v),
                child: AnimatedContainer(
                  duration: const Duration(milliseconds: 200),
                  padding: const EdgeInsets.symmetric(vertical: 9),
                  decoration: BoxDecoration(
                    color: v == selected ? scheme.surface : Colors.transparent,
                    borderRadius: BorderRadius.circular(RafGoRadius.pill),
                    boxShadow: v == selected ? rgSoftShadow(context) : null,
                  ),
                  child: Text(
                    label,
                    textAlign: TextAlign.center,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: TextStyle(
                      fontSize: 13,
                      fontWeight: FontWeight.w700,
                      color: v == selected
                          ? scheme.onSurface
                          : scheme.onSurfaceVariant,
                    ),
                  ),
                ),
              ),
            ),
        ],
      ),
    );
  }
}

class _ReceivableRow extends StatelessWidget {
  const _ReceivableRow({required this.r, required this.onTap});
  final Map<String, dynamic> r;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final status = '${r['status']}';
    final (tone, icon) = r['dispute_open'] == true || r['overdue'] == true
        ? (RgTone.danger, Icons.error_outline_rounded)
        : switch (status) {
            'paid' => (RgTone.success, Icons.check_circle_rounded),
            'receipt_confirmation_pending' ||
            'partially_paid' => (RgTone.warning, Icons.hourglass_top_rounded),
            _ => (RgTone.neutral, Icons.schedule_rounded),
          };
    final label = r['dispute_open'] == true
        ? tr(context, 'fin.disputed')
        : r['overdue'] == true
        ? tr(context, 'fin.overdue')
        : tr(context, 'status.$status');
    final task = r['task'] as Map?;
    final date = task?['starts_at'] is String
        ? DateFormat(
            'd MMMM',
            Localizations.localeOf(context).languageCode,
          ).format(baghdad(task!['starts_at'] as String))
        : '';
    return Material(
      color: theme.colorScheme.surfaceContainer,
      borderRadius: BorderRadius.circular(16),
      child: InkWell(
        key: Key('receivable-${r['id']}'),
        borderRadius: BorderRadius.circular(16),
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Row(
            children: [
              Container(
                width: 44,
                height: 44,
                decoration: BoxDecoration(
                  color: theme.colorScheme.surface,
                  borderRadius: BorderRadius.circular(14),
                ),
                child: Icon(
                  Icons.receipt_long_rounded,
                  color: rgAccentText(context),
                ),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      '${task?['title'] ?? ''}',
                      style: theme.textTheme.titleSmall,
                      maxLines: 2,
                      overflow: TextOverflow.ellipsis,
                    ),
                    const SizedBox(height: 2),
                    Text(
                      [
                        '${(r['organization'] as Map?)?['name'] ?? ''}',
                        date,
                      ].where((x) => x.isNotEmpty).join(' · '),
                      style: theme.textTheme.bodySmall,
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                    ),
                  ],
                ),
              ),
              const SizedBox(width: 8),
              Column(
                crossAxisAlignment: CrossAxisAlignment.end,
                children: [
                  Text(
                    iqd(context, (r['total_iqd'] as num?) ?? 0),
                    style: rgNumStyle(theme.textTheme.titleSmall, size: 15),
                  ),
                  const SizedBox(height: 6),
                  RgBadge(label, icon: icon, tone: tone),
                ],
              ),
            ],
          ),
        ),
      ),
    );
  }
}
