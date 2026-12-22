import 'package:material_ui/material_ui.dart';

import '../../l10n/strings.dart';
import '../../theme/rg_widgets.dart';

/// What a worker can know about a company before booking (REQ-RAT-004): revealed worker ratings and how it has paid so far.
/// Both come from `task.organization`; an older server that does not send them shows nothing.
class _Trust {
  _Trust(Map<String, dynamic> task) : org = (task['organization'] as Map?) ?? const {};
  final Map<Object?, Object?> org;

  Map<Object?, Object?>? get rating => org['rating'] as Map?;
  Map<Object?, Object?>? get payment => org['payment'] as Map?;
  num? get average => rating?['average'] as num?;
  int get ratings => (rating?['count'] as num?)?.toInt() ?? 0;
  int get sample => (payment?['sample'] as num?)?.toInt() ?? 0;

  /// Null while the company has too few payments to judge.
  int? get onTime => (payment?['on_time_pct'] as num?)?.toInt();
  int? get days => (payment?['typical_days'] as num?)?.toInt();
}

/// Arabic needs its own wording for one, two, 3–10 and 11+ days.
String _usualDays(BuildContext context, int days) => tr(context, switch (days) {
  0 => 'trust.days_same',
  1 => 'trust.days_one',
  2 => 'trust.days_two',
  <= 10 => 'trust.days_few',
  _ => 'trust.days_many',
}, {'n': '$days'});

/// Compact pills for a task card in the feed.
class CompanyTrustPills extends StatelessWidget {
  const CompanyTrustPills({super.key, required this.task});
  final Map<String, dynamic> task;

  @override
  Widget build(BuildContext context) {
    final t = _Trust(task);
    final pills = [
      if (t.average != null) RgMetaPill(Icons.star_rounded, '${t.average!.toStringAsFixed(1)} (${t.ratings})'),
      if (t.payment != null)
        t.onTime == null
            ? RgMetaPill(Icons.payments_outlined, tr(context, 'trust.pill_new'))
            : RgMetaPill(Icons.payments_outlined, tr(context, 'trust.pill_on_time', {'p': '${t.onTime}'})),
    ];
    if (pills.isEmpty) return const SizedBox.shrink();
    return Padding(
      padding: const EdgeInsets.only(top: 12),
      child: Wrap(spacing: 6, runSpacing: 6, children: pills),
    );
  }
}

/// Full section on the task screen, above the terms the worker accepts.
class CompanyTrustSection extends StatelessWidget {
  const CompanyTrustSection({super.key, required this.task});
  final Map<String, dynamic> task;

  @override
  Widget build(BuildContext context) {
    final t = _Trust(task);
    if (t.rating == null && t.payment == null) return const SizedBox.shrink();
    final theme = Theme.of(context);
    Widget row(IconData icon, String text) => Padding(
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
    return Column(
      key: const Key('company-trust'),
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        const Divider(height: 32),
        Text(tr(context, 'trust.company_title'), style: theme.textTheme.titleMedium),
        const SizedBox(height: 8),
        if (t.rating != null)
          row(
            Icons.star_outline_rounded,
            t.average == null
                ? tr(context, 'trust.no_ratings')
                : tr(context, 'trust.rating', {'avg': t.average!.toStringAsFixed(1), 'n': '${t.ratings}'}),
          ),
        if (t.payment != null) ...[
          if (t.onTime == null)
            row(Icons.payments_outlined, tr(context, 'trust.not_enough'))
          else ...[
            row(Icons.event_available, tr(context, 'trust.on_time', {'p': '${t.onTime}', 'n': '${t.sample}'})),
            if (t.days != null) row(Icons.timelapse_rounded, _usualDays(context, t.days!)),
            Text(tr(context, 'trust.basis'), style: theme.textTheme.bodySmall),
          ],
        ],
      ],
    );
  }
}
