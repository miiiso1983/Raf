import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../l10n/strings.dart';
import 'market_format.dart';

class NotificationsScreen extends StatefulWidget {
  const NotificationsScreen({super.key});

  @override
  State<NotificationsScreen> createState() => _NotificationsScreenState();
}

class _NotificationsScreenState extends State<NotificationsScreen> {
  Future<Map<String, dynamic>>? data;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    data ??= SessionScope.of(context).api.get('/me/notifications');
  }

  Future<void> _reload() async {
    final f = SessionScope.of(context).api.get('/me/notifications');
    setState(() {
      data = f;
    });
    await f.catchError((_) => <String, dynamic>{});
  }

  Future<void> _readAll() async {
    await SessionScope.of(context).api.post('/me/notifications/read-all');
    await _reload();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: Text(tr(context, 'market.notifications')),
        actions: [IconButton(tooltip: tr(context, 'market.read_all'), icon: const Icon(Icons.done_all), onPressed: _readAll)],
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
                    title: Text(tr(context, 'notification.${n['type']}')),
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
