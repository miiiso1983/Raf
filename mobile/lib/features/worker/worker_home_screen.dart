import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../core/api_client.dart';
import '../../l10n/strings.dart';
import '../../theme/rafgo_tokens.dart';
import '../../theme/rg_widgets.dart';
import '../shell/status_chip.dart';
import '../trust/academy_screen.dart';
import '../trust/disputes_screen.dart';
import '../trust/messages_screen.dart';
import '../trust/passport_screen.dart';
import '../trust/referral_screen.dart';
import 'documents_screen.dart';
import '../market/tab_visit.dart';
import 'worker_profile_wizard.dart';

class WorkerHomeScreen extends StatefulWidget {
  const WorkerHomeScreen({super.key});

  @override
  State<WorkerHomeScreen> createState() => _WorkerHomeScreenState();
}

class _WorkerHomeScreenState extends State<WorkerHomeScreen> with RefreshOnVisit<Map<String, dynamic>, WorkerHomeScreen> {
  Future<Map<String, dynamic>>? status;

  @override
  Future<Map<String, dynamic>> fetch() => SessionScope.of(context).api.get('/me/verification');

  @override
  void show(Future<Map<String, dynamic>> loaded) => status = loaded;
  String? notice;
  String? error;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    status ??= fetch();
  }

  void _reload() {
    final f = fetch();
    setState(() {
      status = f;
    });
  }

  Future<void> _submit() async {
    final s = SessionScope.of(context);
    final msg = tr(context, 'worker.submitted');
    try {
      await s.api.post('/me/verification/submit');
      setState(() {
        notice = msg;
        error = null;
      });
      await s.loadMe();
    } on ApiException catch (e) {
      setState(() => error = e.message);
    }
    _reload();
  }

  Future<void> _open(Widget screen) async {
    await Navigator.of(context).push(MaterialPageRoute(builder: (_) => screen));
    _reload();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'worker.home')), actions: commonActions(context)),
      body: RefreshIndicator(
        onRefresh: () async => _reload(),
        child: FutureBuilder<Map<String, dynamic>>(
          future: status,
          builder: (context, snap) {
            if (snap.connectionState != ConnectionState.done) return Center(child: Text(tr(context, 'common.loading')));
            if (snap.hasError) {
              return Center(child: TextButton(onPressed: _reload, child: Text(tr(context, 'common.retry'))));
            }
            final v = snap.data!;
            final st = v['status'] as String;
            final canBook = v['can_book'] == true;
            final editable = !['verification_pending', 'under_review', 'verified', 'suspended'].contains(st);
            final docs = ((v['documents'] as List?) ?? const []);
            final me = SessionScope.of(context).me;
            final name = ((me?['full_name_ar'] ?? me?['full_name_en'] ?? '') as String).trim();
            // A verified profile has passed every step, even after identity images were purged (retention policy).
            final verified = st == 'verified';
            final steps = [
              verified || st != 'registered',
              verified || docs.isNotEmpty,
              ['verification_pending', 'under_review', 'verified'].contains(st),
            ];
            final done = steps.where((x) => x).length;
            final theme = Theme.of(context);
            final accent = rgAccentText(context);
            return ListView(
              padding: const EdgeInsets.fromLTRB(16, 4, 16, 24),
              children: [
                RgHeroCard(
                  child: Row(children: [
                    CircleAvatar(
                      radius: 30,
                      backgroundColor: RafGoColors.brandTurquoise.withValues(alpha: .18),
                      child: Text(name.isEmpty ? 'R' : name.characters.first, style: const TextStyle(fontSize: 24, fontWeight: FontWeight.w800, color: RafGoColors.brandTurquoise)),
                    ),
                    const SizedBox(width: 14),
                    Expanded(
                      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                        Text(name.isEmpty ? tr(context, 'home.hello_anon') : name, style: theme.textTheme.titleLarge?.copyWith(color: Colors.white)),
                        const SizedBox(height: 6),
                        Text(tr(context, canBook ? 'worker.can_book_yes' : 'worker.can_book_no'), style: TextStyle(color: Colors.white.withValues(alpha: .8), fontSize: 13)),
                      ]),
                    ),
                  ]),
                ),
                const SizedBox(height: 10),
                Card(
                  child: Padding(
                    padding: const EdgeInsets.all(16),
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Row(children: [
                        Expanded(child: Text(tr(context, 'worker.status'), style: theme.textTheme.titleMedium)),
                        StatusChip(st),
                      ]),
                      const SizedBox(height: 12),
                      Row(children: [
                        Expanded(child: ClipRRect(borderRadius: BorderRadius.circular(8), child: LinearProgressIndicator(value: done / 3))),
                        const SizedBox(width: 10),
                        Text(tr(context, 'worker.progress', {'n': '$done'}), style: theme.textTheme.labelLarge?.copyWith(color: accent)),
                      ]),
                      const SizedBox(height: 12),
                      for (final (i, k) in const ['worker.step_profile', 'worker.step_docs', 'worker.step_review'].indexed)
                        Padding(
                          padding: const EdgeInsets.symmetric(vertical: 4),
                          child: Row(children: [
                            Icon(steps[i] ? Icons.check_circle_rounded : Icons.radio_button_unchecked_rounded, size: 20, color: steps[i] ? accent : theme.colorScheme.outline),
                            const SizedBox(width: 10),
                            Text(tr(context, k), style: TextStyle(fontWeight: steps[i] ? FontWeight.w700 : FontWeight.w400)),
                          ]),
                        ),
                    ]),
                  ),
                ),
                if (notice != null) Padding(padding: const EdgeInsets.only(top: 12), child: Text(notice!)),
                if (error != null) Padding(padding: const EdgeInsets.only(top: 12), child: Text(error!, style: TextStyle(color: theme.colorScheme.error))),
                if (editable) ...[
                  const SizedBox(height: 10),
                  FilledButton(key: const Key('submit-verification'), onPressed: _submit, child: Text(tr(context, 'worker.submit'))),
                ],
                const SizedBox(height: 8),
                RgSectionHeader(tr(context, 'worker.actions')),
                _ActionCard(icon: Icons.person_outline_rounded, title: tr(context, 'worker.edit_profile'), onTap: () => _open(const WorkerProfileWizard())),
                if (editable) ...[
                  _ActionCard(
                    icon: Icons.badge_outlined,
                    title: tr(context, 'worker.upload_docs'),
                    subtitle: docs.map((d) => tr(context, 'docs.$d')).join('، '),
                    onTap: () => _open(const DocumentsScreen()),
                  ),
                ],
                RgSectionHeader(tr(context, 'worker.trust_section')),
                _ActionCard(key: const Key('open-passport'), icon: Icons.workspace_premium_outlined, title: tr(context, 'worker.passport'), subtitle: tr(context, 'worker.passport_hint'), onTap: () => _open(const PassportScreen())),
                _ActionCard(key: const Key('open-academy'), icon: Icons.school_outlined, title: tr(context, 'worker.academy'), subtitle: tr(context, 'worker.academy_hint'), onTap: () => _open(const AcademyScreen())),
                _ActionCard(key: const Key('open-messages'), icon: Icons.chat_bubble_outline_rounded, title: tr(context, 'worker.messages'), subtitle: tr(context, 'worker.messages_hint'), onTap: () => _open(const ConversationsScreen())),
                _ActionCard(key: const Key('open-disputes'), icon: Icons.gavel_rounded, title: tr(context, 'worker.disputes'), subtitle: tr(context, 'worker.disputes_hint'), onTap: () => _open(const DisputesScreen())),
                _ActionCard(key: const Key('open-referral'), icon: Icons.card_giftcard_rounded, title: tr(context, 'worker.referral'), subtitle: tr(context, 'worker.referral_hint'), onTap: () => _open(const ReferralScreen())),
              ],
            );
          },
        ),
      ),
    );
  }
}

class _ActionCard extends StatelessWidget {
  const _ActionCard({super.key, required this.icon, required this.title, this.subtitle, required this.onTap});
  final IconData icon;
  final String title;
  final String? subtitle;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Card(
      child: InkWell(
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Row(children: [
            RgIconTile(icon),
            const SizedBox(width: 12),
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text(title, style: theme.textTheme.titleSmall),
                if (subtitle != null && subtitle!.isNotEmpty) Text(subtitle!, style: theme.textTheme.bodySmall),
              ]),
            ),
            Icon(Directionality.of(context) == TextDirection.rtl ? Icons.chevron_left_rounded : Icons.chevron_right_rounded, color: theme.textTheme.bodySmall?.color),
          ]),
        ),
      ),
    );
  }
}
