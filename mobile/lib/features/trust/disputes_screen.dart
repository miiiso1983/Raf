import 'package:material_ui/material_ui.dart';

import '../../l10n/strings.dart';
import '../../theme/rafgo_tokens.dart';
import '../../theme/rg_widgets.dart';
import '../market/market_format.dart';
import 'common.dart';

const disputeTypes = ['attendance', 'quality', 'cancellation', 'overtime', 'safety'];

class DisputesScreen extends StatelessWidget {
  const DisputesScreen({super.key});

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'dsp.title'))),
      body: Loader(
        path: '/me/disputes',
        builder: (context, data, reload) {
          final items = ((data['data'] as List?) ?? const []).cast<Map<String, dynamic>>();
          if (items.isEmpty) return ListView(children: [EmptyNote(tr(context, 'dsp.none'))]);
          return ListView(
            padding: const EdgeInsets.fromLTRB(16, 4, 16, 24),
            children: [
              for (final d in items)
                Card(
                  child: ListTile(
                    leading: const RgIconTile(Icons.gavel_rounded),
                    title: Text(tr(context, 'dsp.type.${d['type']}')),
                    subtitle: Text(((d['task'] as Map?)?['title'] as String?) ?? (d['organization'] as String? ?? '')),
                    trailing: DisputeChip(status: d['status'] as String, outcome: d['outcome'] as String?),
                    onTap: () async {
                      await Navigator.of(context).push(MaterialPageRoute(builder: (_) => DisputeScreen(disputeId: d['id'] as String)));
                      reload();
                    },
                  ),
                ),
            ],
          );
        },
      ),
    );
  }
}

class DisputeChip extends StatelessWidget {
  const DisputeChip({super.key, required this.status, this.outcome});
  final String status;
  final String? outcome;

  @override
  Widget build(BuildContext context) {
    final open = ['open', 'awaiting_parties', 'under_review'].contains(status);
    final c = open ? (Theme.of(context).brightness == Brightness.dark ? RafGoColors.statusWarningDark : RafGoColors.statusWarning) : rgAccentText(context);
    return RgMetaPill(open ? Icons.schedule_rounded : Icons.check_circle_rounded, tr(context, outcome != null ? 'dsp.outcome.$outcome' : 'dsp.status.$status'), color: c);
  }
}

/// A dispute's timeline with replies; appeal within the window after a decision (REQ-DSP-004).
class DisputeScreen extends StatefulWidget {
  const DisputeScreen({super.key, required this.disputeId});
  final String disputeId;

  @override
  State<DisputeScreen> createState() => _DisputeScreenState();
}

class _DisputeScreenState extends State<DisputeScreen> {
  final reply = TextEditingController();
  final appeal = TextEditingController();
  int version = 0;

  @override
  Widget build(BuildContext context) {
    final path = '/me/disputes/${widget.disputeId}';
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'dsp.one'))),
      body: Loader(
        key: ValueKey(version),
        path: path,
        builder: (context, d, reload) {
          final theme = Theme.of(context);
          final events = ((d['events'] as List?) ?? const []).cast<Map<String, dynamic>>();
          void refresh() => setState(() => version++);
          return ListView(
            padding: const EdgeInsets.fromLTRB(16, 4, 16, 24),
            children: [
              Row(children: [Expanded(child: Text(tr(context, 'dsp.type.${d['type']}'), style: theme.textTheme.headlineSmall)), DisputeChip(status: d['status'] as String, outcome: d['outcome'] as String?)]),
              const SizedBox(height: 6),
              Text(((d['task'] as Map?)?['title'] as String?) ?? '', style: theme.textTheme.bodySmall),
              const SizedBox(height: 12),
              Card(child: Padding(padding: const EdgeInsets.all(16), child: Text(d['reason'] as String))),
              RgSectionHeader(tr(context, 'dsp.timeline')),
              for (final e in events)
                Card(
                  child: Padding(
                    padding: const EdgeInsets.all(14),
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Row(children: [
                        Expanded(child: Text(tr(context, 'dsp.event.${e['kind']}'), style: theme.textTheme.titleSmall)),
                        Text('${tr(context, 'dsp.side.${e['side'] ?? 'system'}')} · ${baghdad(e['at'] as String).toIso8601String().substring(5, 16).replaceFirst('T', ' ')}', style: theme.textTheme.bodySmall),
                      ]),
                      if (e['body'] != null) Padding(padding: const EdgeInsets.only(top: 6), child: Text(e['body'] as String)),
                      if ((e['data'] as Map?)?['outcome'] != null) Text(tr(context, 'dsp.outcome.${(e['data'] as Map)['outcome']}'), style: TextStyle(color: rgAccentText(context), fontWeight: FontWeight.w700)),
                    ]),
                  ),
                ),
              if (d['status'] != 'closed') ...[
                const SizedBox(height: 8),
                TextField(key: const Key('dispute-reply'), controller: reply, maxLines: 3, decoration: InputDecoration(labelText: tr(context, 'dsp.reply'))),
                const SizedBox(height: 8),
                OutlinedButton(
                  onPressed: () async {
                    if (reply.text.trim().isEmpty) return;
                    if (await runAction(context, (api) => api.post('$path/messages', {'body': reply.text.trim()})) != null) {
                      reply.clear();
                      refresh();
                    }
                  },
                  child: Text(tr(context, 'dsp.send')),
                ),
              ],
              if (d['can_appeal'] == true) ...[
                RgSectionHeader(tr(context, 'dsp.appeal')),
                Text(tr(context, 'dsp.appeal_until', {'d': (d['appeal_until'] as String).substring(0, 10)}), style: theme.textTheme.bodySmall),
                const SizedBox(height: 8),
                TextField(controller: appeal, maxLines: 3, decoration: InputDecoration(labelText: tr(context, 'dsp.appeal_reason'))),
                const SizedBox(height: 8),
                FilledButton(
                  onPressed: () async {
                    if (await runAction(context, (api) => api.post('$path/appeal', {'reason': appeal.text}), successKey: 'dsp.appealed') != null) refresh();
                  },
                  child: Text(tr(context, 'dsp.appeal')),
                ),
              ],
            ],
          );
        },
      ),
    );
  }
}

/// Opens a dispute about a booking (or a rating appeal). Payment disputes start from the earnings screen.
class OpenDisputeScreen extends StatefulWidget {
  const OpenDisputeScreen({super.key, required this.assignmentId, this.ratingId, this.type});
  final String assignmentId;
  final String? ratingId;
  final String? type;

  @override
  State<OpenDisputeScreen> createState() => _OpenDisputeScreenState();
}

class _OpenDisputeScreenState extends State<OpenDisputeScreen> {
  late String type = widget.type ?? 'quality';
  final reason = TextEditingController();

  @override
  Widget build(BuildContext context) {
    final types = widget.type == 'rating_appeal' ? const ['rating_appeal'] : disputeTypes;
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'dsp.open'))),
      body: ListView(
        padding: const EdgeInsets.fromLTRB(16, 4, 16, 24),
        children: [
          Text(tr(context, 'dsp.open_hint'), style: Theme.of(context).textTheme.bodySmall),
          const SizedBox(height: 12),
          Wrap(spacing: 8, runSpacing: 8, children: [
            for (final k in types) ChoiceChip(label: Text(tr(context, 'dsp.type.$k')), selected: type == k, onSelected: (_) => setState(() => type = k)),
          ]),
          const SizedBox(height: 16),
          TextField(key: const Key('dispute-reason'), controller: reason, maxLines: 5, maxLength: 1000, decoration: InputDecoration(labelText: tr(context, 'dsp.reason'))),
          FilledButton(
            key: const Key('dispute-submit'),
            onPressed: () async {
              final body = {'type': type, 'assignment_id': widget.assignmentId, 'reason': reason.text, if (widget.ratingId != null) 'rating_id': widget.ratingId};
              final d = await runAction(context, (api) => api.post('/me/disputes', body), successKey: 'dsp.opened');
              if (d != null && context.mounted) {
                Navigator.of(context).pushReplacement(MaterialPageRoute(builder: (_) => DisputeScreen(disputeId: d['id'] as String)));
              }
            },
            child: Text(tr(context, 'dsp.submit')),
          ),
        ],
      ),
    );
  }
}
