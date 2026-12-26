import 'dart:async';

import 'package:flutter/foundation.dart' show kReleaseMode;
import 'package:material_ui/material_ui.dart';

import 'app.dart';
import 'core/api_client.dart';
import 'core/field_device_io.dart';
import 'core/push.dart';
import 'core/session.dart';

/// API base URL: `--dart-define=RAFGO_API=https://host/api/v1` wins. Without it, release builds use the RafGo domain
/// and debug builds the Android emulator's host loopback.
const _apiOverride = String.fromEnvironment('RAFGO_API');
const apiBase = _apiOverride != ''
    ? _apiOverride
    : (kReleaseMode ? 'https://rafgoapp.com/api/v1' : 'http://10.0.2.2:8000/api/v1');

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  installDevicePlugins();
  final session = Session(api: ApiClient(baseUrl: apiBase));
  await session.restore();
  unawaited(PushService.start(session));
  runApp(RafGoApp(session: session));
}
