import 'dart:async';

import 'package:material_ui/material_ui.dart';

import 'app.dart';
import 'core/api_client.dart';
import 'core/field_device_io.dart';
import 'core/push.dart';
import 'core/session.dart';

/// API base URL: `--dart-define=RAFGO_API=https://api.example/api/v1`. The default targets the Android emulator's host loopback.
const apiBase = String.fromEnvironment('RAFGO_API', defaultValue: 'http://10.0.2.2:8000/api/v1');

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  installDevicePlugins();
  final session = Session(api: ApiClient(baseUrl: apiBase));
  await session.restore();
  unawaited(PushService.start(session));
  runApp(RafGoApp(session: session));
}
