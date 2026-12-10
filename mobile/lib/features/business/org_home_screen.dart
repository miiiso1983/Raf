import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../core/session.dart';
import '../../l10n/strings.dart';
import '../shell/status_chip.dart';

class OrgHomeScreen extends StatelessWidget {
  const OrgHomeScreen({super.key, required this.account});
  final AccountContext account;

  @override
  Widget build(BuildContext context) {
    final lang = Localizations.localeOf(context).languageCode;
    return Scaffold(
      appBar: AppBar(title: Text(account.displayName(lang)), actions: commonActions(context)),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Text(tr(context, 'org.home'), style: Theme.of(context).textTheme.titleLarge),
          const SizedBox(height: 8),
          if (account.verificationStatus != null) Align(alignment: AlignmentDirectional.centerStart, child: StatusChip(account.verificationStatus!)),
          const SizedBox(height: 16),
          Card(child: Padding(padding: const EdgeInsets.all(16), child: Text(tr(context, 'org.web_hint')))),
        ],
      ),
    );
  }
}
