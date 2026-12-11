import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../core/api_client.dart';
import '../../l10n/strings.dart';

/// Picks the current language from a `{ar, en}` map (Arabic fallback).
String pick(BuildContext context, Object? m) {
  if (m is Map) {
    final lang = Localizations.localeOf(context).languageCode;
    return (m[lang] ?? m['ar'] ?? '').toString();
  }
  return m?.toString() ?? '';
}

/// Loads one JSON resource with loading / error / retry states and pull-to-refresh.
class Loader extends StatefulWidget {
  const Loader({super.key, required this.path, required this.builder});
  final String path;
  final Widget Function(BuildContext context, Map<String, dynamic> data, VoidCallback reload) builder;

  @override
  State<Loader> createState() => _LoaderState();
}

class _LoaderState extends State<Loader> {
  Future<Map<String, dynamic>>? data;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    data ??= SessionScope.of(context).api.get(widget.path);
  }

  void _reload() {
    final f = SessionScope.of(context).api.get(widget.path);
    setState(() {
      data = f;
    });
  }

  @override
  Widget build(BuildContext context) {
    return RefreshIndicator(
      onRefresh: () async => _reload(),
      child: FutureBuilder<Map<String, dynamic>>(
        future: data,
        builder: (context, snap) {
          if (snap.connectionState != ConnectionState.done) return Center(child: Text(tr(context, 'common.loading')));
          if (snap.hasError) {
            final e = snap.error;
            return ListView(children: [
              Padding(
                padding: const EdgeInsets.all(32),
                child: Column(children: [
                  Text(e is ApiException ? e.message : '$e', textAlign: TextAlign.center),
                  TextButton(onPressed: _reload, child: Text(tr(context, 'common.retry'))),
                ]),
              ),
            ]);
          }
          return widget.builder(context, snap.data!, _reload);
        },
      ),
    );
  }
}

/// Runs an API call and shows its error (or a success message) in a snack bar. Returns the result or null.
Future<Map<String, dynamic>?> runAction(BuildContext context, Future<Map<String, dynamic>> Function(ApiClient api) call, {String? successKey}) async {
  final api = SessionScope.of(context).api;
  final messenger = ScaffoldMessenger.of(context);
  final ok = successKey == null ? null : tr(context, successKey);
  try {
    final r = await call(api);
    if (ok != null) messenger.showSnackBar(SnackBar(content: Text(ok)));
    return r;
  } on ApiException catch (e) {
    messenger.showSnackBar(SnackBar(content: Text(e.message)));
    return null;
  }
}

class EmptyNote extends StatelessWidget {
  const EmptyNote(this.text, {super.key});
  final String text;

  @override
  Widget build(BuildContext context) => Padding(padding: const EdgeInsets.all(32), child: Text(text, textAlign: TextAlign.center, style: Theme.of(context).textTheme.bodySmall));
}
