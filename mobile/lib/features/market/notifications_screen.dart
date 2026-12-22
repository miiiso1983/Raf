import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../l10n/strings.dart';
import '../field/work_screen.dart';
import 'market_format.dart';
import 'tab_visit.dart';

class NotificationsScreen extends StatefulWidget {
  const NotificationsScreen({super.key});

  @override
  State<NotificationsScreen> createState() => _NotificationsScreenState();
}

class _NotificationsScreenState extends State<NotificationsScreen> with RefreshOnVisit<Map<String, dynamic>, NotificationsScreen> {
  Future<Map<String, dynamic>>? data;

  @override
  Future<Map<String, dynamic>> fetch() => SessionScope.of(context).api.get('/me/notifications');

  @override
  void show(Future<Map<String, dynamic>> loaded) => data = loaded;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    data ??= fetch();
  }

  Future<void> _reload() async {
    final f = fetch();
    setState(() {
      data = f;
    });
    await f.catchError((_) => <String, dynamic>{});
  }

  Future<void> _readAll() async {
    await SessionScope.of(context).api.post('/me/notifications/read-all');
    await _reload();
  }

  Future<void> _read(Map<String, dynamic> n) async {
    if (n['read_at'] != null) return;
    try {
      await SessionScope.of(context).api.post('/me/notifications/${n['id']}/read');
    } on Exception catch (_) {
      return;
    }
    await _reload();
  }

  /// A reminder opens the booking it is about, where directions and "on my way" are.
  Future<void> _open(Map<String, dynamic> n) async {
    final id = (n['data'] as Map?)?['assignment_id'];
    if ('${n['type']}'.startsWith('work.reminder') && id is String) {
      await Navigator.of(context).push(MaterialPageRoute(builder: (_) => WorkScreen(assignmentId: id)));
      if (!mounted) return;
    }
    await _read(n);
  }

  /// Known types have their own text; anything newer than this app version still shows a readable line.
  String _title(BuildContext context, Map<String, dynamic> n) {
    final key = 'notification.${n['type']}';
    final text = tr(context, key);
    final base = text == key ? tr(context, 'notification.generic') : text;
    final name = (n['data'] as Map?)?['name'];
    return name is String && name.isNotEmpty ? '$base — $name' : base;
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: Text(tr(context, 'market.notifications')),
        actions: [
          IconButton(tooltip: tr(context, 'market.read_all'), icon: const Icon(Icons.done_all), onPressed: _readAll),
          IconButton(
            key: const Key('notification-settings'),
            tooltip: tr(context, 'notif.settings'),
            icon: const Icon(Icons.tune),
            onPressed: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const NotificationSettingsScreen())),
          ),
        ],
      ),
      body: RefreshIndicator(
        onRefresh: _reload,
        child: FutureBuilder<Map<String, dynamic>>(
          future: data,
          builder: (context, snap) {
            if (snap.connectionState != ConnectionState.done) return Center(child: Text(tr(context, 'common.loading')));
            if (snap.hasError) {
              return Center(
                child: TextButton(onPressed: _reload, child: Text(tr(context, 'common.retry'))),
              );
            }
            final items = ((snap.data!['data'] as List?) ?? const []).cast<Map<String, dynamic>>();
            if (items.isEmpty) {
              return ListView(
                children: [
                  Padding(
                    padding: const EdgeInsets.all(32),
                    child: Text(tr(context, 'market.no_notifications'), textAlign: TextAlign.center),
                  ),
                ],
              );
            }
            return ListView(
              children: [
                for (final n in items)
                  ListTile(
                    leading: Icon(n['read_at'] == null ? Icons.circle : Icons.circle_outlined, size: 12),
                    title: Text(_title(context, n)),
                    onTap: () => _open(n),
                    subtitle: Text(baghdad('${n['created_at']}'.replaceFirst(' ', 'T')).toIso8601String().substring(0, 16).replaceFirst('T', ' ')),
                  ),
              ],
            );
          },
        ),
      ),
    );
  }
}

/// Which kinds of notification reach the phone (REQ-NTF-002). Required kinds (bookings, account, payments) stay on.
class NotificationSettingsScreen extends StatefulWidget {
  const NotificationSettingsScreen({super.key});

  @override
  State<NotificationSettingsScreen> createState() => _NotificationSettingsScreenState();
}

class _NotificationSettingsScreenState extends State<NotificationSettingsScreen> {
  List<Map<String, dynamic>>? prefs;
  bool failed = false;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (prefs == null && !failed) _load();
  }

  Future<void> _load() async {
    try {
      final r = await SessionScope.of(context).api.get('/me/notification-preferences');
      if (mounted) setState(() => prefs = ((r['data'] as List?) ?? const []).cast<Map<String, dynamic>>());
    } on Exception catch (_) {
      if (mounted) setState(() => failed = true);
    }
  }

  Future<void> _set(String category, bool push) async {
    try {
      final r = await SessionScope.of(context).api.put('/me/notification-preferences', {
        'preferences': [
          {'category': category, 'push': push},
        ],
      });
      if (mounted) setState(() => prefs = ((r['data'] as List?) ?? const []).cast<Map<String, dynamic>>());
    } on Exception catch (_) {}
  }

  @override
  Widget build(BuildContext context) {
    final list = prefs;
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'notif.settings'))),
      body: failed
          ? Center(
              child: TextButton(
                onPressed: () {
                  setState(() => failed = false);
                  _load();
                },
                child: Text(tr(context, 'common.retry')),
              ),
            )
          : list == null
          ? Center(child: Text(tr(context, 'common.loading')))
          : ListView(
              children: [
                Padding(padding: const EdgeInsetsDirectional.all(16), child: Text(tr(context, 'notif.settings_hint'))),
                for (final p in list)
                  SwitchListTile(
                    title: Text(tr(context, 'notif.category.${p['category']}')),
                    subtitle: p['mandatory'] == true ? Text(tr(context, 'notif.mandatory')) : null,
                    value: p['push'] == true,
                    onChanged: p['mandatory'] == true ? null : (v) => _set('${p['category']}', v),
                  ),
              ],
            ),
    );
  }
}
