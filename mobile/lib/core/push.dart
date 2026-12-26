import 'dart:async';

import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/foundation.dart';
import 'package:material_ui/material_ui.dart';

import '../features/market/notifications_screen.dart';
import '../l10n/strings.dart';
import 'nav.dart';

import 'session.dart';

/// Phone notifications through Firebase (ADR-067). The project values come from
/// `--dart-define-from-file=firebase.json` (kept out of Git); without them push stays off and the app works as before.
class PushService {
  PushService(this.session);
  final Session session;
  String? _sent;
  String? _sentFor;

  static const _projectId = String.fromEnvironment('FIREBASE_PROJECT_ID');

  static FirebaseOptions? get options {
    if (_projectId.isEmpty) return null;
    final ios = defaultTargetPlatform == TargetPlatform.iOS;
    return FirebaseOptions(
      apiKey: ios ? const String.fromEnvironment('FIREBASE_IOS_API_KEY') : const String.fromEnvironment('FIREBASE_ANDROID_API_KEY'),
      appId: ios ? const String.fromEnvironment('FIREBASE_IOS_APP_ID') : const String.fromEnvironment('FIREBASE_ANDROID_APP_ID'),
      messagingSenderId: const String.fromEnvironment('FIREBASE_SENDER_ID'),
      projectId: _projectId,
      iosBundleId: ios ? const String.fromEnvironment('FIREBASE_IOS_BUNDLE_ID', defaultValue: 'iq.rafgo.rafgoMobile') : null,
    );
  }

  /// Starts push when Firebase is configured. Never throws: a phone without push still runs the app.
  static Future<PushService?> start(Session session) async {
    final o = options;
    if (o == null || kIsWeb) return null;
    try {
      await Firebase.initializeApp(options: o);
      final s = PushService(session);
      await FirebaseMessaging.instance.setForegroundNotificationPresentationOptions(alert: true, badge: true, sound: true);
      session.addListener(s._sync);
      session.beforeSignOut = s._unregister;
      // Registration tokens (not the newer installation ids) are what the server's FCM v1 `token` field takes.
      // ignore: deprecated_member_use
      FirebaseMessaging.instance.onTokenRefresh.listen((_) {
        s._sent = null;
        s._sync();
      });
      s._sync();
      // Tapping a phone notification opens the notification list (app in background or closed).
      FirebaseMessaging.onMessageOpenedApp.listen((_) => openNotifications());
      unawaited(
        FirebaseMessaging.instance.getInitialMessage().then((m) {
          if (m != null) WidgetsBinding.instance.addPostFrameCallback((_) => openNotifications());
        }),
      );
      // While the app is open Android shows no banner, so show the line in the app with a shortcut to the list.
      FirebaseMessaging.onMessage.listen(showInApp);
      return s;
    } catch (e) {
      debugPrint('push off: $e');
      return null;
    }
  }

  /// Opens the notification list on top of whatever screen is showing, once someone is signed in.
  static void openNotifications() {
    final nav = appNavigator.currentState;
    if (nav == null) return;
    nav.push(MaterialPageRoute(builder: (_) => const NotificationsScreen()));
  }

  static void showInApp(RemoteMessage m) {
    final messenger = appMessenger.currentState;
    final ctx = appNavigator.currentContext;
    final body = m.notification?.body;
    if (messenger == null || ctx == null || body == null || body.isEmpty) return;
    messenger.showSnackBar(
      SnackBar(
        content: Text(body),
        action: SnackBarAction(label: tr(ctx, 'notif.open'), onPressed: openNotifications),
      ),
    );
  }

  Future<void> _sync() async {
    final token = session.api.token;
    if (!session.signedIn || token == null) return;
    try {
      final m = FirebaseMessaging.instance;
      final perm = await m.requestPermission(alert: true, badge: true, sound: true);
      if (perm.authorizationStatus == AuthorizationStatus.denied) return;
      if (defaultTargetPlatform == TargetPlatform.iOS && await m.getAPNSToken() == null) {
        // APNs answers a moment after permission; try again shortly.
        Timer(const Duration(seconds: 3), _sync);
        return;
      }
      // ignore: deprecated_member_use
      final fcm = await m.getToken();
      if (fcm == null || (fcm == _sent && _sentFor == token)) return;
      await session.api.put('/me/push-token', {'push_token': fcm});
      _sent = fcm;
      _sentFor = token;
    } catch (e) {
      debugPrint('push token not sent: $e');
    }
  }

  Future<void> _unregister() async {
    if (_sent == null) return;
    await session.api.put('/me/push-token', {'push_token': null});
    _sent = null;
    _sentFor = null;
  }
}
