import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../l10n/strings.dart';

/// Opens the route to a task in the phone's maps app (Google Maps when installed, otherwise the browser).
class Directions {
  /// Replaced in tests.
  static Future<bool> Function(Uri url) open = (url) => launchUrl(url, mode: LaunchMode.externalApplication);

  static Uri? to(Map<String, dynamic> task) {
    final l = task['location'];
    if (l is! Map || l['lat'] is! num || l['lng'] is! num) return null;
    return Uri.https('www.google.com', '/maps/dir/', {'api': '1', 'destination': '${l['lat']},${l['lng']}'});
  }
}

/// "Open directions"; shows nothing when the task has no point on the map.
class DirectionsButton extends StatelessWidget {
  const DirectionsButton({super.key, required this.task});
  final Map<String, dynamic> task;

  @override
  Widget build(BuildContext context) {
    final url = Directions.to(task);
    if (url == null) return const SizedBox.shrink();
    return OutlinedButton.icon(
      key: const Key('directions'),
      icon: const Icon(Icons.directions_outlined),
      label: Text(tr(context, 'field.directions')),
      onPressed: () async {
        final messenger = ScaffoldMessenger.of(context);
        final failed = tr(context, 'field.directions_failed');
        var ok = false;
        try {
          ok = await Directions.open(url);
        } on Exception catch (_) {}
        if (!ok) messenger.showSnackBar(SnackBar(content: Text(failed)));
      },
    );
  }
}
