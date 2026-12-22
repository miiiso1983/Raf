import 'package:flutter_map/flutter_map.dart';
import 'package:intl/intl.dart';
import 'package:latlong2/latlong.dart';
import 'package:material_ui/material_ui.dart';

import '../../l10n/strings.dart';
import '../../theme/rafgo_tokens.dart';
import '../business/map_picker_screen.dart';
import 'feed_screen.dart';

LatLng _point(Map<String, dynamic> task) {
  final l = task['location'] as Map;
  return LatLng((l['lat'] as num).toDouble(), (l['lng'] as num).toDouble());
}

/// The feed's tasks as pins showing their pay (ADR-070). Pins that would overlap merge into one with a count;
/// tapping it zooms in, or lists the tasks when they share the same place.
class FeedMap extends StatefulWidget {
  const FeedMap({super.key, required this.tasks, this.onChanged});

  final List<Map<String, dynamic>> tasks;
  final VoidCallback? onChanged;

  @override
  State<FeedMap> createState() => _FeedMapState();
}

class _FeedMapState extends State<FeedMap> {
  final controller = MapController();
  List<Map<String, dynamic>> selected = const [];

  @override
  void didUpdateWidget(FeedMap old) {
    super.didUpdateWidget(old);
    final ids = selected.map((t) => t['id']).toSet();
    selected = widget.tasks.where((t) => ids.contains(t['id'])).toList();
  }

  @override
  void dispose() {
    controller.dispose();
    super.dispose();
  }

  void _tap(List<Map<String, dynamic>> group) {
    final points = group.map(_point).toList();
    final samePlace = points.every((p) => p == points.first);
    // At the closest zoom, pins that still overlap are listed too.
    if (samePlace || controller.camera.zoom >= 17.5) {
      setState(() => selected = group);
      return;
    }
    controller.fitCamera(CameraFit.coordinates(coordinates: points, padding: const EdgeInsets.all(72), maxZoom: 18));
  }

  @override
  Widget build(BuildContext context) {
    final url = MapPickerScreen.tileUrl;
    final points = widget.tasks.map(_point).toList();
    return Stack(
      children: [
        FlutterMap(
          key: const Key('feed-map'),
          mapController: controller,
          options: MapOptions(
            initialCenter: points.isEmpty ? MapPickerScreen.fallback : points.first,
            initialZoom: 12,
            maxZoom: 18,
            initialCameraFit: points.isEmpty ? null : CameraFit.coordinates(coordinates: points, padding: const EdgeInsets.all(56), maxZoom: 15),
            interactionOptions: const InteractionOptions(flags: InteractiveFlag.all & ~InteractiveFlag.rotate),
            onTap: (_, _) => setState(() => selected = const []),
          ),
          children: [
            if (url != null) TileLayer(urlTemplate: url, userAgentPackageName: 'iq.rafgo.mobile'),
            _Pins(tasks: widget.tasks, selected: selected, onTap: _tap),
            if (url != null)
              const Align(
                alignment: AlignmentDirectional.topEnd,
                child: ColoredBox(color: Color(0xCCFFFFFF), child: Padding(padding: EdgeInsets.all(4), child: Text('© OpenStreetMap', style: TextStyle(fontSize: 11, color: Colors.black87)))),
              ),
          ],
        ),
        if (selected.isNotEmpty)
          PositionedDirectional(
            start: 12,
            end: 12,
            bottom: 12,
            child: ConstrainedBox(
              constraints: BoxConstraints(maxHeight: MediaQuery.sizeOf(context).height * .4),
              child: SingleChildScrollView(
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  children: [for (final t in selected) TaskCardTile(key: Key('map-task-${t['id']}'), task: t, onChanged: widget.onChanged)],
                ),
              ),
            ),
          ),
      ],
    );
  }
}

class _Pins extends StatelessWidget {
  const _Pins({required this.tasks, required this.selected, required this.onTap});

  final List<Map<String, dynamic>> tasks;
  final List<Map<String, dynamic>> selected;
  final void Function(List<Map<String, dynamic>>) onTap;

  static const _width = 76.0;
  static const _height = 34.0;

  @override
  Widget build(BuildContext context) {
    // Depends on the camera, so the grouping follows the zoom.
    final camera = MapCamera.of(context);
    final groups = <(Offset, List<Map<String, dynamic>>)>[];
    for (final t in tasks) {
      final at = camera.projectAtZoom(_point(t));
      final near = groups.where((g) => (g.$1.dx - at.dx).abs() < _width && (g.$1.dy - at.dy).abs() < _height).firstOrNull;
      near == null ? groups.add((at, [t])) : near.$2.add(t);
    }
    return MarkerLayer(
      markers: [
        for (final (_, group) in groups)
          Marker(
            key: Key('pin-${group.first['id']}'),
            point: _point(group.first),
            width: _width,
            height: _height,
            child: _Pin(group: group, selected: selected.isNotEmpty && identical(selected.first, group.first), onTap: () => onTap(group)),
          ),
      ],
    );
  }
}

class _Pin extends StatelessWidget {
  const _Pin({required this.group, required this.selected, required this.onTap});

  final List<Map<String, dynamic>> group;
  final bool selected;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final eligible = group.any((t) => t['eligible'] != false);
    final color = selected ? RafGoColors.brandNavy : (eligible ? RafGoColors.derivedTeal700 : Colors.grey.shade700);
    final label = group.length > 1
        ? tr(context, 'map.count', {'n': '${group.length}'})
        : tr(context, 'map.thousand', {'n': NumberFormat('#,##0.#', 'en').format((group.first['pay_per_worker_iqd'] as num) / 1000)});
    return Semantics(
      button: true,
      child: GestureDetector(
        onTap: onTap,
        child: Container(
          alignment: Alignment.center,
          padding: const EdgeInsets.symmetric(horizontal: 6),
          decoration: BoxDecoration(
            color: color,
            borderRadius: BorderRadius.circular(RafGoRadius.pill),
            border: Border.all(color: Colors.white, width: 2),
            boxShadow: const [BoxShadow(color: Color(0x40000000), blurRadius: 4, offset: Offset(0, 2))],
          ),
          child: FittedBox(child: Text(label, style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w800, fontSize: 13))),
        ),
      ),
    );
  }
}
