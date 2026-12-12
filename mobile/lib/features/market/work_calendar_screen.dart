import 'package:intl/intl.dart';
import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../l10n/strings.dart';
import '../../theme/rafgo_tokens.dart';
import '../../theme/rg_widgets.dart';
import '../field/work_screen.dart';
import '../shell/status_chip.dart';
import 'market_format.dart';

/// The worker's bookings by month (REQ-ASG-012). Days are Baghdad days, kept as UTC dates so the phone's own zone never shifts them.
class WorkCalendarScreen extends StatefulWidget {
  const WorkCalendarScreen({super.key, this.today});

  /// Baghdad day to open on; replaced in tests.
  final DateTime? today;

  /// Every Baghdad day a booking touches: a night shift is on both, one that ends exactly at midnight is not on the next.
  static List<DateTime> daysOf(String startsAt, String endsAt) {
    final s = baghdad(startsAt);
    final e = baghdad(endsAt).subtract(const Duration(milliseconds: 1));
    final days = [DateTime.utc(s.year, s.month, s.day)];
    while (days.last.add(const Duration(days: 1)).isBefore(e)) {
      days.add(days.last.add(const Duration(days: 1)));
    }
    return days;
  }

  /// Whole weeks covering the month, Saturday first as in Iraq.
  static List<DateTime> gridOf(DateTime month) {
    final first = DateTime.utc(month.year, month.month);
    final next = DateTime.utc(month.year, month.month + 1);
    var d = first.subtract(Duration(days: (first.weekday + 1) % 7));
    final days = <DateTime>[];
    while (d.isBefore(next) || days.length % 7 != 0) {
      days.add(d);
      d = d.add(const Duration(days: 1));
    }
    return days;
  }

  @override
  State<WorkCalendarScreen> createState() => _WorkCalendarScreenState();
}

class _WorkCalendarScreenState extends State<WorkCalendarScreen> {
  late final DateTime today;
  late DateTime month;
  late DateTime selected;
  Map<DateTime, List<Map<String, dynamic>>>? byDay;
  bool failed = false;
  int _request = 0;

  @override
  void initState() {
    super.initState();
    final now = widget.today ?? baghdad(DateTime.now().toUtc().toIso8601String());
    today = DateTime.utc(now.year, now.month, now.day);
    month = DateTime.utc(today.year, today.month);
    selected = today;
  }

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (byDay == null && !failed) _load();
  }

  Future<void> _load() async {
    final request = ++_request;
    final grid = WorkCalendarScreen.gridOf(month);
    // One day earlier, so a shift that began the night before the grid is not missed. Baghdad midnight is 21:00 UTC.
    String at(DateTime day) => day.subtract(const Duration(hours: 3)).toIso8601String();
    final from = at(grid.first.subtract(const Duration(days: 1)));
    final to = at(grid.last.add(const Duration(days: 1)));
    try {
      final r = await SessionScope.of(context).api.get('/me/assignments?from=$from&to=$to');
      if (!mounted || request != _request) return;
      final map = <DateTime, List<Map<String, dynamic>>>{};
      for (final a in (r['data'] as List).cast<Map<String, dynamic>>()) {
        for (final d in WorkCalendarScreen.daysOf(a['starts_at'] as String, a['ends_at'] as String)) {
          (map[d] ??= []).add(a);
        }
      }
      setState(() {
        byDay = map;
        failed = false;
      });
    } on Exception {
      if (mounted && request == _request) setState(() => failed = true);
    }
  }

  void _show(int step) {
    setState(() {
      month = DateTime.utc(month.year, month.month + step);
      selected = month.year == today.year && month.month == today.month ? today : month;
      byDay = null;
      failed = false;
    });
    _load();
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final lang = Localizations.localeOf(context).languageCode;
    final grid = WorkCalendarScreen.gridOf(month);
    final chosen = byDay?[selected] ?? const [];
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'cal.title'))),
      body: RefreshIndicator(
        onRefresh: _load,
        child: ListView(
          padding: const EdgeInsets.all(12),
          children: [
            Row(children: [
              IconButton(key: const Key('cal-prev'), tooltip: tr(context, 'cal.prev'), icon: const Icon(Icons.chevron_left), onPressed: () => _show(-1)),
              Expanded(child: Text('${DateFormat('MMMM', lang).format(month)} ${month.year}', textAlign: TextAlign.center, style: theme.textTheme.titleMedium)),
              IconButton(key: const Key('cal-next'), tooltip: tr(context, 'cal.next'), icon: const Icon(Icons.chevron_right), onPressed: () => _show(1)),
            ]),
            Row(children: [
              for (final d in grid.take(7))
                Expanded(child: Text(DateFormat(lang == 'ar' ? 'EEEE' : 'E', lang).format(d), textAlign: TextAlign.center, maxLines: 1, overflow: TextOverflow.fade, softWrap: false, style: theme.textTheme.labelSmall)),
            ]),
            const SizedBox(height: 4),
            for (var i = 0; i < grid.length; i += 7) Row(children: [for (final d in grid.sublist(i, i + 7)) Expanded(child: _day(context, d, lang))]),
            const Divider(height: 24),
            Text('${DateFormat('EEEE', lang).format(selected)} ${selected.day} ${DateFormat('MMMM', lang).format(selected)}', style: theme.textTheme.titleMedium),
            const SizedBox(height: 8),
            if (failed)
              Center(child: TextButton(onPressed: _load, child: Text(tr(context, 'common.retry'))))
            else if (byDay == null)
              Center(child: Text(tr(context, 'common.loading')))
            else if (chosen.isEmpty)
              Padding(padding: const EdgeInsets.all(8), child: Text(tr(context, 'cal.none'))),
            for (final a in chosen)
              Card(
                child: ListTile(
                  key: Key('cal-booking-${a['id']}'),
                  title: Text('${(a['task'] as Map)['title']}'),
                  subtitle: Text(when(context, a['starts_at'] as String, a['ends_at'] as String)),
                  trailing: StatusChip(a['status'] as String),
                  onTap: () async {
                    await Navigator.of(context).push(MaterialPageRoute(builder: (_) => WorkScreen(assignmentId: a['id'] as String)));
                    if (mounted) await _load();
                  },
                ),
              ),
          ],
        ),
      ),
    );
  }

  Widget _day(BuildContext context, DateTime d, String lang) {
    final theme = Theme.of(context);
    final n = byDay?[d]?.length ?? 0;
    final accent = rgAccentText(context);
    final isSelected = d == selected;
    final faded = d.month != month.month;
    return Semantics(
      button: true,
      selected: isSelected,
      label: '${DateFormat('EEEE d MMMM', lang).format(d)}، ${tr(context, 'cal.count', {'n': '$n'})}',
      excludeSemantics: true,
      child: InkWell(
        key: Key('cal-${DateFormat('yyyy-MM-dd', 'en').format(d)}'),
        borderRadius: BorderRadius.circular(RafGoRadius.lg),
        onTap: () => setState(() => selected = d),
        child: Container(
          height: 52,
          margin: const EdgeInsets.all(2),
          decoration: BoxDecoration(
            color: isSelected ? accent.withValues(alpha: .14) : null,
            borderRadius: BorderRadius.circular(RafGoRadius.lg),
            border: d == today ? Border.all(color: accent, width: 1.5) : null,
          ),
          child: Column(mainAxisAlignment: MainAxisAlignment.center, children: [
            Text('${d.day}', style: TextStyle(fontWeight: n > 0 ? FontWeight.w800 : FontWeight.w400, color: theme.colorScheme.onSurface.withValues(alpha: faded ? .45 : 1))),
            SizedBox(
              height: 14,
              child: n == 0
                  ? null
                  : Container(
                      padding: const EdgeInsets.symmetric(horizontal: 6),
                      decoration: BoxDecoration(color: accent, borderRadius: BorderRadius.circular(RafGoRadius.pill)),
                      child: Text('$n', style: TextStyle(fontSize: 10, height: 1.4, fontWeight: FontWeight.w800, color: theme.colorScheme.surface)),
                    ),
            ),
          ]),
        ),
      ),
    );
  }
}
