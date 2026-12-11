import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../l10n/strings.dart';
import '../../theme/rg_widgets.dart';
import '../worker/worker_profile_wizard.dart';
import 'status_chip.dart';

class ContextChooserScreen extends StatelessWidget {
  const ContextChooserScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    final lang = Localizations.localeOf(context).languageCode;
    final hasWorker = s.contexts.any((c) => c.isWorker);
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'ctx.choose')), actions: commonActions(context)),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          const Padding(padding: EdgeInsets.only(bottom: 16), child: Align(alignment: AlignmentDirectional.centerStart, child: RgBrandMark(size: 22))),
          for (final c in s.contexts)
            Card(
              child: ListTile(
                contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 6),
                leading: RgIconTile(c.isWorker ? Icons.badge_outlined : Icons.storefront_outlined),
                title: Text(c.isWorker ? tr(context, 'ctx.worker') : c.displayName(lang)),
                subtitle: c.verificationStatus == null ? null : Align(alignment: AlignmentDirectional.centerStart, child: StatusChip(c.verificationStatus!)),
                onTap: () => s.switchTo(c),
              ),
            ),
          if (!hasWorker)
            Card(
              child: ListTile(
                key: const Key('become-worker'),
                contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 6),
                leading: const RgIconTile(Icons.work_outline),
                title: Text(tr(context, 'ctx.become_worker')),
                subtitle: Text(tr(context, 'ctx.become_worker_hint')),
                onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const WorkerProfileWizard())),
              ),
            ),
        ],
      ),
    );
  }
}
