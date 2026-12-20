import 'package:flutter/foundation.dart';
import 'package:material_ui/material_ui.dart';

/// How many times a worker tab was opened. The tabs stay alive, so without this a booking made in
/// "Nearby tasks" would not show in "My work" until the worker pulled to refresh.
class TabVisit extends InheritedWidget {
  const TabVisit({super.key, required this.count, required super.child});

  final int count;

  @override
  bool updateShouldNotify(TabVisit oldWidget) => count != oldWidget.count;
}

/// Loads the tab's data again each time the tab is opened. The old data stays on screen meanwhile, and stays
/// if the request fails, so a worker without signal still sees the bookings.
mixin RefreshOnVisit<D, W extends StatefulWidget> on State<W> {
  int? _seen;
  int _request = 0;

  Future<D> fetch();

  void show(Future<D> loaded);

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    final count = context.dependOnInheritedWidgetOfExactType<TabVisit>()?.count;
    if (_seen != null && count != _seen) _refreshQuietly();
    _seen = count;
  }

  Future<void> _refreshQuietly() async {
    final request = ++_request;
    final D fresh;
    try {
      fresh = await fetch();
    } catch (_) {
      return; // Keep what is on screen.
    }
    if (!mounted || request != _request) return;
    setState(() {
      show(SynchronousFuture(fresh));
    });
  }
}
