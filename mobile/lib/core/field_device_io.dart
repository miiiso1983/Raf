import 'package:geolocator/geolocator.dart';
import 'package:image_picker/image_picker.dart';

import 'outbox.dart';

/// Wires the real GPS and camera plugins into [FieldDevice]. Called once from main().
void installDevicePlugins() {
  GeolocatorLocation.impl = () async {
    var perm = await Geolocator.checkPermission();
    if (perm == LocationPermission.denied) perm = await Geolocator.requestPermission();
    if (perm == LocationPermission.denied || perm == LocationPermission.deniedForever) throw StateError('location_denied');
    final p = await Geolocator.getCurrentPosition(
      locationSettings: const LocationSettings(accuracy: LocationAccuracy.best, timeLimit: Duration(seconds: 20)),
    );
    return Fix(p.latitude, p.longitude, p.accuracy.round(), mocked: p.isMocked);
  };
  PickerCamera.impl = () async {
    final x = await ImagePicker().pickImage(source: ImageSource.camera, maxWidth: 2048, imageQuality: 85);
    return x == null ? null : await x.readAsBytes();
  };
}
