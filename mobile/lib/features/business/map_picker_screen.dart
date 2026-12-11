import 'package:flutter_map/flutter_map.dart';
import 'package:latlong2/latlong.dart';
import 'package:material_ui/material_ui.dart';

import '../../l10n/strings.dart';

/// Full-screen map where the company drops a pin on the task's place (owner request, ADR-064).
/// Tap anywhere to move the pin, then confirm. Returns the picked point, or null when closed.
class MapPickerScreen extends StatefulWidget {
  const MapPickerScreen({super.key, this.initial});
  final ({double lat, double lng})? initial;

  /// OpenStreetMap tiles. Tests set this to null so no network is used.
  static String? tileUrl = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';

  /// Baghdad, used when nothing was picked yet.
  static const fallback = LatLng(33.3152, 44.3661);

  @override
  State<MapPickerScreen> createState() => _MapPickerScreenState();
}

class _MapPickerScreenState extends State<MapPickerScreen> {
  LatLng? pin;

  @override
  void initState() {
    super.initState();
    final i = widget.initial;
    if (i != null) pin = LatLng(i.lat, i.lng);
  }

  @override
  Widget build(BuildContext context) {
    final url = MapPickerScreen.tileUrl;
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'ct.map_title'))),
      body: Stack(
        children: [
          FlutterMap(
            key: const Key('ct-map'),
            options: MapOptions(
              initialCenter: pin ?? MapPickerScreen.fallback,
              initialZoom: pin == null ? 11 : 16,
              onTap: (_, p) => setState(() => pin = p),
            ),
            children: [
              if (url != null) TileLayer(urlTemplate: url, userAgentPackageName: 'iq.rafgo.mobile'),
              if (pin != null)
                MarkerLayer(markers: [
                  Marker(point: pin!, width: 44, height: 44, alignment: Alignment.topCenter, child: const Icon(Icons.location_on, size: 44, color: Colors.red)),
                ]),
              if (url != null)
                const Align(
                  alignment: AlignmentDirectional.bottomEnd,
                  child: ColoredBox(color: Color(0xCCFFFFFF), child: Padding(padding: EdgeInsets.all(4), child: Text('© OpenStreetMap', style: TextStyle(fontSize: 11)))),
                ),
            ],
          ),
          PositionedDirectional(
            top: 12,
            start: 12,
            end: 12,
            child: Card(
              child: Padding(
                padding: const EdgeInsets.all(10),
                child: Text(tr(context, 'ct.map_hint'), textAlign: TextAlign.center),
              ),
            ),
          ),
        ],
      ),
      bottomNavigationBar: SafeArea(
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: FilledButton.icon(
            key: const Key('ct-map-confirm'),
            icon: const Icon(Icons.check),
            label: Text(tr(context, 'ct.map_confirm')),
            onPressed: pin == null ? null : () => Navigator.of(context).pop((lat: pin!.latitude, lng: pin!.longitude)),
          ),
        ),
      ),
    );
  }
}
