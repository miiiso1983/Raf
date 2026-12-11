import 'package:material_ui/material_ui.dart';

import '../../l10n/strings.dart';
import '../../theme/rafgo_tokens.dart';
import '../../theme/rg_widgets.dart';
import 'common.dart';
import 'disputes_screen.dart';

/// Double-blind rating of the company after approved work (REQ-RAT-001): both ratings appear together.
class RatingScreen extends StatefulWidget {
  const RatingScreen({super.key, required this.assignmentId, required this.title});
  final String assignmentId;
  final String title;

  @override
  State<RatingScreen> createState() => _RatingScreenState();
}

class _RatingScreenState extends State<RatingScreen> {
  final scores = <String, int>{};
  final comment = TextEditingController();

  @override
  Widget build(BuildContext context) {
    final path = '/me/assignments/${widget.assignmentId}/rating';
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'rate.title'))),
      body: Loader(
        path: path,
        builder: (context, r, reload) {
          final theme = Theme.of(context);
          final criteria = ((r['criteria'] as List?) ?? const []).cast<String>();
          final mine = r['mine'] as Map?;
          final theirs = r['theirs'] as Map?;
          return ListView(
            padding: const EdgeInsets.fromLTRB(16, 4, 16, 24),
            children: [
              Text(widget.title, style: theme.textTheme.titleLarge),
              const SizedBox(height: 4),
              Text(tr(context, 'rate.blind'), style: theme.textTheme.bodySmall),
              const SizedBox(height: 12),
              if (r['can_rate'] == true) ...[
                for (final c in criteria)
                  Card(
                    child: Padding(
                      padding: const EdgeInsets.fromLTRB(16, 12, 16, 8),
                      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                        Text(tr(context, 'rate.c.$c'), style: theme.textTheme.titleSmall),
                        Row(children: [
                          for (var n = 1; n <= 5; n++)
                            IconButton(
                              key: Key('star-$c-$n'),
                              tooltip: '$n',
                              onPressed: () => setState(() => scores[c] = n),
                              icon: Icon((scores[c] ?? 0) >= n ? Icons.star_rounded : Icons.star_outline_rounded, color: (scores[c] ?? 0) >= n ? RafGoColors.brandTurquoise : theme.colorScheme.outline, size: 32),
                            ),
                        ]),
                      ]),
                    ),
                  ),
                const SizedBox(height: 8),
                TextField(controller: comment, maxLines: 3, maxLength: 1000, decoration: InputDecoration(labelText: tr(context, 'rate.comment'))),
                FilledButton(
                  key: const Key('rate-submit'),
                  onPressed: criteria.every(scores.containsKey)
                      ? () async {
                          if (await runAction(context, (api) => api.post(path, {'scores': scores, 'comment': comment.text.isEmpty ? null : comment.text}), successKey: 'rate.sent') != null) reload();
                        }
                      : null,
                  child: Text(tr(context, 'rate.submit')),
                ),
              ],
              if (mine != null) _RatingCard(title: tr(context, 'rate.mine'), r: mine),
              if (mine != null || theirs != null)
                theirs?['scores'] != null ? _RatingCard(title: tr(context, 'rate.theirs'), r: theirs!) : Card(child: ListTile(leading: const RgIconTile(Icons.lock_clock_rounded), title: Text(tr(context, 'rate.theirs')), subtitle: Text(tr(context, 'rate.hidden')))),
              if (theirs?['scores'] != null)
                Padding(
                  padding: const EdgeInsets.only(top: 12),
                  child: OutlinedButton.icon(
                    key: const Key('appeal-rating'),
                    onPressed: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => OpenDisputeScreen(assignmentId: widget.assignmentId, ratingId: theirs!['id'] as String, type: 'rating_appeal'))),
                    icon: const Icon(Icons.gavel_rounded),
                    label: Text(tr(context, 'rate.appeal')),
                  ),
                ),
            ],
          );
        },
      ),
    );
  }
}

class _RatingCard extends StatelessWidget {
  const _RatingCard({required this.title, required this.r});
  final String title;
  final Map r;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final s = (r['scores'] as Map?) ?? const {};
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Row(children: [Expanded(child: Text(title, style: theme.textTheme.titleSmall)), Text('${r['overall'] ?? '—'} / 5', style: theme.textTheme.titleMedium?.copyWith(color: rgAccentText(context)))]),
          const SizedBox(height: 6),
          for (final e in s.entries) Row(children: [Expanded(child: Text(tr(context, 'rate.c.${e.key}'), style: theme.textTheme.bodySmall)), Text('★' * (e.value as int), style: const TextStyle(color: RafGoColors.brandTeal))]),
          if (r['comment'] != null) Padding(padding: const EdgeInsets.only(top: 8), child: Text('“${r['comment']}”')),
        ]),
      ),
    );
  }
}
