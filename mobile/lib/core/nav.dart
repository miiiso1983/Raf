import 'package:material_ui/material_ui.dart';

/// App-wide navigator and snackbar keys, so services outside the widget tree (push) can open a screen or show a line.
final appNavigator = GlobalKey<NavigatorState>();
final appMessenger = GlobalKey<ScaffoldMessengerState>();
