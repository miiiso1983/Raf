import 'package:material_ui/material_ui.dart';

import '../../l10n/strings.dart';
import '../finance/earnings_screen.dart';
import '../worker/worker_home_screen.dart';
import 'feed_screen.dart';
import 'my_work_screen.dart';
import 'notifications_screen.dart';

/// Worker app tabs: nearby tasks, my work (offers + bookings), earnings, notifications, account/verification.
class WorkerShell extends StatefulWidget {
  const WorkerShell({super.key});

  @override
  State<WorkerShell> createState() => _WorkerShellState();
}

class _WorkerShellState extends State<WorkerShell> {
  int index = 0;

  @override
  Widget build(BuildContext context) {
    const pages = [FeedScreen(), MyWorkScreen(), EarningsScreen(), NotificationsScreen(), WorkerHomeScreen()];
    return Scaffold(
      body: IndexedStack(index: index, children: pages),
      bottomNavigationBar: NavigationBar(
        selectedIndex: index,
        onDestinationSelected: (i) => setState(() => index = i),
        destinations: [
          NavigationDestination(icon: const Icon(Icons.search), label: tr(context, 'market.feed')),
          NavigationDestination(icon: const Icon(Icons.work_outline), label: tr(context, 'market.my_work')),
          NavigationDestination(icon: const Icon(Icons.payments_outlined), label: tr(context, 'fin.tab')),
          NavigationDestination(icon: const Icon(Icons.notifications_outlined), label: tr(context, 'market.notifications')),
          NavigationDestination(icon: const Icon(Icons.person_outline), label: tr(context, 'market.account')),
        ],
      ),
    );
  }
}
