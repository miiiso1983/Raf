import 'package:material_ui/material_ui.dart';

import '../../l10n/strings.dart';
import '../../theme/rafgo_tokens.dart';

/// Status is never shown by colour alone: icon + label + colour.
class StatusChip extends StatelessWidget {
  const StatusChip(this.status, {super.key});
  final String status;

  @override
  Widget build(BuildContext context) {
    final dark = Theme.of(context).brightness == Brightness.dark;
    final (Color color, IconData icon) = switch (status) {
      'verified' || 'active' || 'completed' || 'selected' => (dark ? RafGoColors.statusSuccessDark : RafGoColors.statusSuccess, Icons.verified),
      'rejected' || 'suspended' || 'cancelled' || 'no_show' => (dark ? RafGoColors.statusDangerDark : RafGoColors.statusDanger, Icons.block),
      _ => (dark ? RafGoColors.statusWarningDark : RafGoColors.statusWarning, Icons.schedule),
    };
    return Chip(
      avatar: Icon(icon, color: color, size: 16),
      label: Text(
        tr(context, 'status.$status'),
        style: TextStyle(color: color, fontWeight: FontWeight.w700),
      ),
      backgroundColor: color.withValues(alpha: .10),
      side: BorderSide.none,
      shape: const StadiumBorder(),
      visualDensity: VisualDensity.compact,
    );
  }
}
