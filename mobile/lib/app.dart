import 'package:material_ui/material_ui.dart';

import 'core/nav.dart';
import 'core/session.dart';
import 'features/auth/otp_login_screen.dart';
import 'features/business/org_home_screen.dart';
import 'features/shell/context_chooser_screen.dart';
import 'features/market/worker_shell.dart';
import 'l10n/strings.dart';
import 'theme/rafgo_tokens.dart';

/// Holds the app language so any screen can switch it.
class AppLocale extends InheritedNotifier<ValueNotifier<Locale>> {
  const AppLocale({super.key, required ValueNotifier<Locale> super.notifier, required super.child});

  static ValueNotifier<Locale> of(BuildContext context) => context.dependOnInheritedWidgetOfExactType<AppLocale>()!.notifier!;
}

/// Gives screens access to the session without a state-management package.
class SessionScope extends InheritedNotifier<Session> {
  const SessionScope({super.key, required Session session, required super.child}) : super(notifier: session);

  static Session of(BuildContext context) => context.dependOnInheritedWidgetOfExactType<SessionScope>()!.notifier!;
}

class RafGoApp extends StatefulWidget {
  const RafGoApp({super.key, required this.session});
  final Session session;

  @override
  State<RafGoApp> createState() => _RafGoAppState();
}

class _RafGoAppState extends State<RafGoApp> {
  final locale = ValueNotifier(const Locale('ar'));

  @override
  void initState() {
    super.initState();
    locale.addListener(() => widget.session.api.locale = locale.value.languageCode);
  }

  @override
  Widget build(BuildContext context) {
    return SessionScope(
      session: widget.session,
      child: AppLocale(
        notifier: locale,
        child: ValueListenableBuilder<Locale>(
          valueListenable: locale,
          builder: (context, loc, _) => MaterialApp(
            title: 'RafGo',
            navigatorKey: appNavigator,
            scaffoldMessengerKey: appMessenger,
            debugShowCheckedModeBanner: false,
            locale: loc,
            supportedLocales: supportedLanguages.map(Locale.new),
            localizationsDelegates: GlobalMaterialLocalizations.delegates,
            theme: rafGoTheme(brightness: Brightness.light, languageCode: loc.languageCode),
            darkTheme: rafGoTheme(brightness: Brightness.dark, languageCode: loc.languageCode),
            home: const HomeRouter(),
          ),
        ),
      ),
    );
  }
}

/// Picks the first screen from the session state: sign-in, account choice, or the active account's home.
class HomeRouter extends StatelessWidget {
  const HomeRouter({super.key});

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    if (!s.signedIn) return const OtpLoginScreen();
    final active = s.active;
    if (active == null) return const ContextChooserScreen();
    return active.isWorker ? const WorkerShell() : OrgHomeScreen(account: active);
  }
}

/// App bar actions shared by every signed-in screen.
List<Widget> commonActions(BuildContext context) {
  final s = SessionScope.of(context);
  final loc = AppLocale.of(context);
  return [
    TextButton(onPressed: () => loc.value = Locale(loc.value.languageCode == 'ar' ? 'en' : 'ar'), child: Text(tr(context, 'settings.language'))),
    if (s.contexts.length > 1 || s.contexts.every((c) => !c.isWorker))
      IconButton(tooltip: tr(context, 'ctx.switch'), icon: const Icon(Icons.swap_horiz), onPressed: () => s.switchTo(null)),
    IconButton(tooltip: tr(context, 'auth.logout'), icon: const Icon(Icons.logout), onPressed: () => s.signOut()),
    IconButton(tooltip: tr(context, 'account.delete'), icon: const Icon(Icons.person_remove_outlined), onPressed: () => confirmDeleteAccount(context)),
  ];
}

/// In-app account deletion (App Store 5.1.1(v), Google Play account deletion): POST /me/deletion-request, then sign out.
Future<void> confirmDeleteAccount(BuildContext context) async {
  final s = SessionScope.of(context);
  final ok = await showDialog<bool>(
    context: context,
    builder: (c) => AlertDialog(
      title: Text(tr(c, 'account.delete')),
      content: Text(tr(c, 'account.delete_body')),
      actions: [
        TextButton(onPressed: () => Navigator.pop(c, false), child: Text(tr(c, 'account.delete_cancel'))),
        TextButton(onPressed: () => Navigator.pop(c, true), child: Text(tr(c, 'account.delete_confirm'), style: const TextStyle(color: Colors.red))),
      ],
    ),
  );
  if (ok != true) return;
  await s.api.post('/me/deletion-request');
  await s.signOut();
}
