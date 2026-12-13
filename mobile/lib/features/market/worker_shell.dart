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
      bottomNavigationBar: ClipRRect(
        borderRadius: const BorderRadius.vertical(top: Radius.circular(24)),
        child: NavigationBar(
          selectedIndex: index,
          onDestinationSelected: (i) => setState(() => index = i),
          destinations: [
            NavigationDestination(
              icon: const Icon(Icons.travel_explore_outlined),
              selectedIcon: const Icon(Icons.travel_explore),
              label: tr(context, 'market.feed'),
            ),
            NavigationDestination(icon: const Icon(Icons.work_outline), selectedIcon: const Icon(Icons.work), label: tr(context, 'market.my_work')),
            NavigationDestination(icon: const Icon(Icons.payments_outlined), selectedIcon: const Icon(Icons.payments), label: tr(context, 'fin.tab')),
            NavigationDestination(
              icon: const Icon(Icons.notifications_outlined),
              selectedIcon: const Icon(Icons.notifications),
              label: tr(context, 'market.notifications'),
            ),
            NavigationDestination(icon: const Icon(Icons.person_outline), selectedIcon: const Icon(Icons.person), label: tr(context, 'market.account')),
          ],
        ),
      ),
    );
  }
}
