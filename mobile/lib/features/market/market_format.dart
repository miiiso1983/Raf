import 'package:intl/intl.dart';
import 'package:material_ui/material_ui.dart';

import '../../l10n/strings.dart';

/// IQD amounts with grouping, e.g. "25,000 د.ع".
String iqd(BuildContext context, num amount) {
  final lang = Localizations.localeOf(context).languageCode;
  return '${NumberFormat.decimalPattern('en').format(amount)} ${lang == 'ar' ? 'د.ع' : 'IQD'}';
}

/// Task times are shown in Baghdad time (UTC+3, no DST) whatever the phone's zone is.
DateTime baghdad(String iso) => DateTime.parse(iso).toUtc().add(const Duration(hours: 3));

String when(BuildContext context, String startsAt, String endsAt) {
  final lang = Localizations.localeOf(context).languageCode;
  final s = baghdad(startsAt);
  final e = baghdad(endsAt);
  final day = DateFormat('EEEE d MMMM', lang).format(s);
  final hm = DateFormat('HH:mm');
  return '$day · ${hm.format(s)}–${hm.format(e)}';
}

String distance(BuildContext context, Object? metres) {
  if (metres is! num) return '';
  return metres < 1000 ? '${metres.round()} ${tr(context, 'market.m')}' : '${(metres / 1000).toStringAsFixed(1)} ${tr(context, 'market.km')}';
}

String orgName(BuildContext context, Map<String, dynamic> task) {
  final name = (task['organization'] as Map?)?['name'];
  if (name is Map) {
    final lang = Localizations.localeOf(context).languageCode;
    return (name[lang] ?? name['ar'] ?? '').toString();
  }
  return '';
}
