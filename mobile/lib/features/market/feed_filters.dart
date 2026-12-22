import 'package:intl/intl.dart';
import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../l10n/strings.dart';
import 'market_format.dart';

enum FeedDay { any, today, tomorrow, week, date }

/// What the worker asked the feed for (ADR-070). The server applies it, so nothing is hidden by the feed's page size.
class FeedFilters {
  const FeedFilters({this.radiusM, this.minPay, this.day = FeedDay.any, this.date, this.services = const {}});

  /// The distances offered; the server suggests from the same list. Null means the server's default distance.
  static const distancesM = [5000, 15000, 30000, 50000, 100000];
  static const pays = [10000, 25000, 50000, 75000, 100000];

  final int? radiusM;
  final int? minPay;
  final FeedDay day;

  /// Only used with [FeedDay.date].
  final DateTime? date;
  final Set<String> services;

  int get count => [radiusM != null, minPay != null, day != FeedDay.any, services.isNotEmpty].where((on) => on).length;

  FeedFilters withRadius(int metres) => FeedFilters(radiusM: metres, minPay: minPay, day: day, date: date, services: services);

  /// Feed path with these filters. Days are Baghdad calendar days, like the times shown in the app.
  String path({DateTime? now}) {
    final today = baghdadDay(now ?? DateTime.now());
    final (DateTime?, DateTime?) days = switch (day) {
      FeedDay.any => (null, null),
      FeedDay.today => (today, today),
      FeedDay.tomorrow => (_plus(today, 1), _plus(today, 1)),
      FeedDay.week => (today, _plus(today, 6)),
      FeedDay.date => (date, date),
    };
    final query = <String, dynamic>{
      if (radiusM != null) 'radius_m': '$radiusM',
      if (minPay != null) 'min_pay_iqd': '$minPay',
      if (days.$1 != null) 'day_from': _iso(days.$1!),
      if (days.$2 != null) 'day_to': _iso(days.$2!),
      if (services.isNotEmpty) 'service_types[]': services.toList()..sort(),
    };
    return query.isEmpty ? '/tasks/feed' : '/tasks/feed?${Uri(queryParameters: query).query}';
  }

  static DateTime baghdadDay(DateTime t) {
    final b = t.toUtc().add(const Duration(hours: 3));
    return DateTime.utc(b.year, b.month, b.day);
  }

  static DateTime _plus(DateTime day, int days) => DateTime.utc(day.year, day.month, day.day + days);
  static String _iso(DateTime d) => d.toIso8601String().substring(0, 10);
}

/// Bottom sheet with every filter. Returns the chosen filters, or null when dismissed.
Future<FeedFilters?> showFeedFilters(BuildContext context, FeedFilters current, {int? defaultRadiusM}) => showModalBottomSheet<FeedFilters>(
  context: context,
  isScrollControlled: true,
  useSafeArea: true,
  showDragHandle: true,
  builder: (_) => _FilterSheet(initial: current, defaultRadiusM: defaultRadiusM),
);

class _FilterSheet extends StatefulWidget {
  const _FilterSheet({required this.initial, this.defaultRadiusM});
  final FeedFilters initial;
  final int? defaultRadiusM;

  @override
  State<_FilterSheet> createState() => _FilterSheetState();
}

class _FilterSheetState extends State<_FilterSheet> {
  late int? radiusM = widget.initial.radiusM;
  late int? minPay = widget.initial.minPay;
  late FeedDay day = widget.initial.day;
  late DateTime? date = widget.initial.date;
  late Set<String> services = {...widget.initial.services};
  Future<Map<String, dynamic>>? types;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    types ??= SessionScope.of(context).api.get('/meta/service-types');
  }

  void _clear() => setState(() {
    radiusM = null;
    minPay = null;
    day = FeedDay.any;
    date = null;
    services = {};
  });

  Future<void> _pickDate() async {
    final today = FeedFilters.baghdadDay(DateTime.now());
    final first = DateTime(today.year, today.month, today.day);
    final picked = await showDatePicker(
      context: context,
      firstDate: first,
      lastDate: DateTime(first.year, first.month + 6, first.day),
      initialDate: date == null || date!.isBefore(today) ? first : DateTime(date!.year, date!.month, date!.day),
    );
    if (picked == null || !mounted) return;
    setState(() {
      day = FeedDay.date;
      date = DateTime.utc(picked.year, picked.month, picked.day);
    });
  }

  @override
  Widget build(BuildContext context) {
    final lang = Localizations.localeOf(context).languageCode;
    final radius = radiusM ?? widget.defaultRadiusM;
    Widget section(String title, List<Widget> chips) => Padding(
      padding: const EdgeInsets.only(bottom: 16),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(title, style: Theme.of(context).textTheme.titleSmall),
          const SizedBox(height: 8),
          Wrap(spacing: 8, runSpacing: 4, children: chips),
        ],
      ),
    );
    ChoiceChip choice(String key, String label, bool selected, VoidCallback onTap) =>
        ChoiceChip(key: Key(key), label: Text(label), selected: selected, onSelected: (_) => onTap());

    return Column(
      mainAxisSize: MainAxisSize.min,
      children: [
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 16),
          child: Row(
            children: [
              Expanded(child: Text(tr(context, 'filter.title'), style: Theme.of(context).textTheme.titleLarge)),
              TextButton(key: const Key('filter-clear'), onPressed: _clear, child: Text(tr(context, 'filter.clear'))),
            ],
          ),
        ),
        Flexible(
          child: SingleChildScrollView(
            padding: const EdgeInsets.fromLTRB(16, 8, 16, 0),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                section(tr(context, 'filter.pay'), [
                  choice('pay-any', tr(context, 'filter.any'), minPay == null, () => setState(() => minPay = null)),
                  for (final p in FeedFilters.pays)
                    choice('pay-$p', tr(context, 'filter.pay_from', {'n': iqd(context, p)}), minPay == p, () => setState(() => minPay = p)),
                ]),
                section(tr(context, 'filter.day'), [
                  for (final d in [FeedDay.any, FeedDay.today, FeedDay.tomorrow, FeedDay.week])
                    choice('day-${d.name}', tr(context, d == FeedDay.any ? 'filter.any' : 'filter.${d.name}'), day == d, () => setState(() => day = d)),
                  choice(
                    'day-date',
                    day == FeedDay.date && date != null ? DateFormat('EEEE d MMMM', lang).format(date!) : tr(context, 'filter.pick_date'),
                    day == FeedDay.date,
                    _pickDate,
                  ),
                ]),
                section(tr(context, 'filter.distance'), [
                  for (final m in FeedFilters.distancesM)
                    choice('distance-$m', '${m ~/ 1000} ${tr(context, 'market.km')}', radius == m, () => setState(() => radiusM = m == widget.defaultRadiusM ? null : m)),
                ]),
                FutureBuilder<Map<String, dynamic>>(
                  future: types,
                  builder: (context, snap) {
                    if (snap.hasError) {
                      return Align(
                        alignment: AlignmentDirectional.centerStart,
                        child: TextButton.icon(
                          onPressed: () => setState(() {
                            types = SessionScope.of(context).api.get('/meta/service-types');
                          }),
                          icon: const Icon(Icons.refresh),
                          label: Text(tr(context, 'filter.types_failed')),
                        ),
                      );
                    }
                    final list = ((snap.data?['data'] as List?) ?? const []).cast<Map<String, dynamic>>();
                    if (list.isEmpty) return const SizedBox.shrink();
                    return section(tr(context, 'filter.service'), [
                      for (final t in list)
                        FilterChip(
                          key: Key('service-${t['key']}'),
                          label: Text('${(t['name'] as Map)[lang] ?? (t['name'] as Map)['ar'] ?? t['key']}'),
                          selected: services.contains(t['key']),
                          onSelected: (on) => setState(() => on ? services.add(t['key'] as String) : services.remove(t['key'])),
                        ),
                    ]);
                  },
                ),
              ],
            ),
          ),
        ),
        Padding(
          padding: const EdgeInsets.all(16),
          child: SizedBox(
            width: double.infinity,
            child: FilledButton(
              key: const Key('filter-apply'),
              onPressed: () => Navigator.of(context).pop(FeedFilters(radiusM: radiusM, minPay: minPay, day: day, date: date, services: services)),
              child: Text(tr(context, 'filter.apply')),
            ),
          ),
        ),
      ],
    );
  }
}
