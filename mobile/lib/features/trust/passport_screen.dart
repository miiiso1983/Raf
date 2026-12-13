import 'package:material_ui/material_ui.dart';

import '../../l10n/strings.dart';
import '../../theme/rafgo_tokens.dart';
import '../../theme/rg_widgets.dart';
import 'common.dart';

/// Worker passport (REQ-ACA-004): level, next level, rating, reliability with its explanation, certificates, portfolio.
class PassportScreen extends StatelessWidget {
  const PassportScreen({super.key});

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'pass.title'))),
      body: Loader(
        path: '/me/passport',
        builder: (context, p, reload) {
          final theme = Theme.of(context);
          final w = p['worker'] as Map;
          final rating = p['rating'] as Map;
          final rel = p['reliability'] as Map;
          final next = p['next_level'] as Map?;
          final certs = ((p['certificates'] as List?) ?? const []).cast<Map>();
          final skills = ((p['skills'] as List?) ?? const []).cast<Map>();
          // PHP encodes an empty map as [], so accept both.
          final counted = rel['counted'] is Map ? rel['counted'] as Map : (rel['counted'] is List ? const {} : null);
          final gamify = p['gamification_enabled'] == true;
          return ListView(
            padding: const EdgeInsets.fromLTRB(16, 4, 16, 24),
            children: [
              RgHeroCard(
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Row(children: [
                    CircleAvatar(
                      radius: 28,
                      backgroundColor: Theme.of(context).colorScheme.primaryContainer,
                      child: Text((w['name'] as String).characters.first, style: TextStyle(fontSize: 22, fontWeight: FontWeight.w800, color: rgAccentText(context))),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                        Text(w['name'] as String, style: theme.textTheme.titleLarge?.copyWith(color: Theme.of(context).colorScheme.onSurface)),
                        Text(tr(context, 'pass.member_since', {'d': '${w['member_since']}'}), style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant, fontSize: 12)),
                      ]),
                    ),
                    if (gamify)
                      Container(
                        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
                        decoration: BoxDecoration(color: RafGoColors.brandTurquoise, borderRadius: BorderRadius.circular(RafGoRadius.pill)),
                        child: Text(tr(context, 'level.${p['level']}'), style: const TextStyle(color: RafGoColors.brandNavy, fontWeight: FontWeight.w800)),
                      ),
                  ]),
                  if (gamify && next != null) ...[
                    const SizedBox(height: 16),
                    Text(tr(context, 'pass.next', {'l': tr(context, 'level.${next['level']}')}), style: TextStyle(color: Theme.of(context).colorScheme.onSurface, fontWeight: FontWeight.w700)),
                    const SizedBox(height: 6),
                    for (final e in ((next['criteria'] as Map?) ?? const {}).entries)
                      _NeedRow(k: e.key as String, need: e.value, have: (next['facts'] as Map?)?[e.key]),
                  ],
                ]),
              ),
              const SizedBox(height: 12),
              Row(children: [
                Expanded(child: _Stat(icon: Icons.task_alt_rounded, label: tr(context, 'pass.completed'), value: '${p['completed_tasks']}')),
                const SizedBox(width: 10),
                Expanded(child: _Stat(icon: Icons.star_rounded, label: tr(context, 'pass.rating'), value: rating['average'] == null ? '—' : '${rating['average']}')),
                const SizedBox(width: 10),
                Expanded(child: _Stat(icon: Icons.shield_rounded, label: tr(context, 'pass.reliability'), value: rel['score'] == null ? '—' : '${rel['score']}')),
              ]),
              if (counted != null) ...[
                const SizedBox(height: 8),
                Card(
                  child: Padding(
                    padding: const EdgeInsets.all(16),
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Text(tr(context, 'pass.reliability_how'), style: theme.textTheme.titleSmall),
                      const SizedBox(height: 6),
                      if (counted.isEmpty) Text(tr(context, 'pass.reliability_none'), style: theme.textTheme.bodySmall),
                      for (final e in counted.entries)
                        Padding(
                          padding: const EdgeInsets.only(top: 4),
                          child: Row(children: [Expanded(child: Text(tr(context, 'rel.${e.key}'))), Text('${e.value}', style: theme.textTheme.titleSmall)]),
                        ),
                      const SizedBox(height: 6),
                      Text(tr(context, 'pass.reliability_note'), style: theme.textTheme.bodySmall),
                    ]),
                  ),
                ),
              ],
              RgSectionHeader(tr(context, 'pass.certificates')),
              if (certs.isEmpty) EmptyNote(tr(context, 'pass.no_certs')),
              for (final c in certs)
                Card(
                  child: ListTile(
                    leading: const RgIconTile(Icons.workspace_premium_rounded),
                    title: Text(pick(context, c['course'])),
                    subtitle: Text('${c['issuer']} · ${c['code']}', textDirection: TextDirection.ltr, textAlign: TextAlign.start),
                    trailing: Text('${c['score']}%', style: theme.textTheme.titleMedium?.copyWith(color: rgAccentText(context))),
                  ),
                ),
              if (skills.isNotEmpty) ...[
                RgSectionHeader(tr(context, 'pass.skills')),
                Wrap(spacing: 8, runSpacing: 8, children: [for (final s in skills) RgMetaPill(s['verified'] == true ? Icons.verified_rounded : Icons.circle_outlined, pick(context, s['name']))]),
              ],
              const SizedBox(height: 16),
              Card(
                child: SwitchListTile(
                  key: const Key('gamification'),
                  value: gamify,
                  title: Text(tr(context, 'pass.gamification')),
                  subtitle: Text(tr(context, 'pass.gamification_hint')),
                  onChanged: (v) async {
                    if (await runAction(context, (api) => api.patch('/me/passport', {'gamification_enabled': v})) != null) reload();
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

class _Stat extends StatelessWidget {
  const _Stat({required this.icon, required this.label, required this.value});
  final IconData icon;
  final String label;
  final String value;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          RgIconTile(icon, size: 36),
          const SizedBox(height: 8),
          Text(value, style: theme.textTheme.titleLarge),
          Text(label, style: theme.textTheme.bodySmall, maxLines: 1, overflow: TextOverflow.ellipsis),
        ]),
      ),
    );
  }
}

class _NeedRow extends StatelessWidget {
  const _NeedRow({required this.k, required this.need, required this.have});
  final String k;
  final Object? need;
  final Object? have;

  @override
  Widget build(BuildContext context) {
    final ok = switch (need) {
      bool b => !b || have == true,
      num n => have is num && (have as num) >= n,
      _ => false,
    };
    final text = need is bool ? tr(context, 'pass.need.$k') : tr(context, 'pass.need.$k', {'have': '${have ?? 0}', 'need': '$need'});
    return Padding(
      padding: const EdgeInsets.only(top: 4),
      child: Row(children: [
        Icon(ok ? Icons.check_circle_rounded : Icons.radio_button_unchecked_rounded, size: 18, color: ok ? rgAccentText(context) : Theme.of(context).colorScheme.onSurfaceVariant),
        const SizedBox(width: 8),
        Expanded(child: Text(text, style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant, fontSize: 13))),
      ]),
    );
  }
}
