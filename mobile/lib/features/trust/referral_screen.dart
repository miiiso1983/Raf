import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';

import '../../l10n/strings.dart';
import '../../theme/rafgo_tokens.dart';
import '../market/market_format.dart';
import '../../theme/rg_widgets.dart';
import 'common.dart';

/// Worker referral code and invited people (REQ-GRW-001). Rewards are non-cash only (ADR-052).
class ReferralScreen extends StatefulWidget {
  const ReferralScreen({super.key});

  @override
  State<ReferralScreen> createState() => _ReferralScreenState();
}

class _ReferralScreenState extends State<ReferralScreen> {
  final code = TextEditingController();

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'ref.title'))),
      body: Loader(
        path: '/me/referral',
        builder: (context, r, reload) {
          final program = r['program'] as Map?;
          final rows = (r['data'] as List? ?? const []).cast<Map>();
          return ListView(padding: const EdgeInsets.all(16), children: [
            RgHeroCard(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text(tr(context, 'ref.code'), style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant)),
                const SizedBox(height: 6),
                Row(children: [
                  Expanded(
                    child: SelectableText(r['code'] as String? ?? '', key: const Key('ref-code'),
                        style: TextStyle(color: Theme.of(context).colorScheme.onSurface, fontSize: 28, fontWeight: FontWeight.w800, letterSpacing: 3)),
                  ),
                  IconButton.filledTonal(
                    tooltip: tr(context, 'ref.copy'),
                    onPressed: () {
                      Clipboard.setData(ClipboardData(text: r['code'] as String? ?? ''));
                      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(tr(context, 'ref.copied'))));
                    },
                    icon: const Icon(Icons.copy_rounded),
                  ),
                ]),
                const SizedBox(height: 8),
                Text(tr(context, 'ref.share'), style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant)),
              ]),
            ),
            RgSectionHeader(tr(context, 'ref.program')),
            Card(
              child: ListTile(
                leading: const RgIconTile(Icons.card_giftcard_rounded),
                title: Text(program == null ? tr(context, 'ref.no_program') : pick(context, program['name'])),
                subtitle: program?['ends_on'] == null ? null : Text(tr(context, 'ref.ends', {'d': '${program!['ends_on']}'.substring(0, 10)})),
              ),
            ),
            if (r['applied'] != true) ...[
              RgSectionHeader(tr(context, 'ref.apply')),
              Row(children: [
                Expanded(child: TextField(key: const Key('ref-apply-code'), controller: code, textCapitalization: TextCapitalization.characters, decoration: InputDecoration(labelText: tr(context, 'ref.code_label')))),
                const SizedBox(width: 8),
                FilledButton(
                  onPressed: () async {
                    if (code.text.trim().isEmpty) return;
                    if (await runAction(context, (api) => api.post('/me/referral/apply', {'code': code.text.trim().toUpperCase()}), successKey: 'ref.applied') != null) {
                      code.clear();
                      reload();
                    }
                  },
                  child: Text(tr(context, 'ref.apply_btn')),
                ),
              ]),
            ],
            RgSectionHeader(tr(context, 'ref.list')),
            if (rows.isEmpty) EmptyNote(tr(context, 'ref.none')),
            for (final x in rows)
              Card(
                child: ListTile(
                  title: Text('${x['referee']}'),
                  subtitle: Text(baghdad(x['created_at'] as String).toIso8601String().substring(0, 10), style: theme.textTheme.bodySmall),
                  trailing: RgMetaPill(
                    x['status'] == 'rewarded' ? Icons.card_giftcard_rounded : Icons.schedule_rounded,
                    tr(context, 'ref.status.${x['status']}'),
                    color: x['status'] == 'rewarded' || x['status'] == 'qualified' ? RafGoColors.brandTurquoise : null,
                  ),
                ),
              ),
          ]);
        },
      ),
    );
  }
}
