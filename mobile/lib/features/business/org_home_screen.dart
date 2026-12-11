import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../core/session.dart';
import '../../l10n/strings.dart';
import '../../theme/rg_widgets.dart';
import '../shell/status_chip.dart';
import 'approvals_screen.dart';

class OrgHomeScreen extends StatelessWidget {
  const OrgHomeScreen({super.key, required this.account});
  final AccountContext account;

  @override
  Widget build(BuildContext context) {
    final lang = Localizations.localeOf(context).languageCode;
    return Scaffold(
      appBar: AppBar(
        title: Text(account.displayName(lang)),
        actions: commonActions(context),
      ),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          RgHeroCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(tr(context, 'org.home'), style: Theme.of(context).textTheme.titleLarge?.copyWith(color: Colors.white)),
                const SizedBox(height: 8),
                Text(tr(context, 'org.web_hint'), style: TextStyle(color: Colors.white.withValues(alpha: .8))),
              ],
            ),
          ),
          const SizedBox(height: 12),
          if (account.verificationStatus != null)
            Align(
              alignment: AlignmentDirectional.centerStart,
              child: StatusChip(account.verificationStatus!),
            ),
          const SizedBox(height: 8),
          if (account.organizationId != null)
            Card(
              child: ListTile(
                key: const Key('open-approvals'),
                leading: const RgIconTile(Icons.fact_check_outlined),
                title: Text(tr(context, 'apr.open')),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) =>
                        ApprovalsScreen(orgId: account.organizationId!),
                  ),
                ),
              ),
            ),
        ],
      ),
    );
  }
}
