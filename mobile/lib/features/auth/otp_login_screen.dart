import 'dart:math';

import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../core/api_client.dart';
import '../../l10n/strings.dart';

class OtpLoginScreen extends StatefulWidget {
  const OtpLoginScreen({super.key});

  @override
  State<OtpLoginScreen> createState() => _OtpLoginScreenState();
}

class _OtpLoginScreenState extends State<OtpLoginScreen> {
  final phone = TextEditingController();
  final code = TextEditingController();
  bool codeStep = false;
  bool busy = false;
  String? error;
  // Groups tokens per install on the server; not a secret.
  static final deviceUid = List.generate(16, (_) => Random.secure().nextInt(256).toRadixString(16).padLeft(2, '0')).join();

  Future<void> _run(Future<void> Function() fn) async {
    setState(() {
      busy = true;
      error = null;
    });
    try {
      await fn();
    } on ApiException catch (e) {
      setState(() => error = e.field('phone') ?? e.field('code') ?? e.message);
    } on Exception catch (e) {
      setState(() => error = '$e');
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<void> _send() => _run(() async {
        await SessionScope.of(context).api.post('/auth/otp/request', {'phone': phone.text, 'purpose': 'login', 'device_uid': deviceUid});
        setState(() => codeStep = true);
      });

  Future<void> _verify() => _run(() async {
        final session = SessionScope.of(context);
        final platform = Theme.of(context).platform == TargetPlatform.iOS ? 'ios' : 'android';
        final res = await session.api.post('/auth/otp/verify', {
          'phone': phone.text,
          'code': code.text,
          'device': {'device_uid': deviceUid, 'platform': platform},
        });
        await session.signIn(res['token'] as String);
      });

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Scaffold(
      appBar: AppBar(actions: [
        TextButton(
          onPressed: () {
            final loc = AppLocale.of(context);
            loc.value = Locale(loc.value.languageCode == 'ar' ? 'en' : 'ar');
          },
          child: Text(tr(context, 'settings.language')),
        ),
      ]),
      body: SafeArea(
        child: ListView(
          padding: const EdgeInsets.all(24),
          children: [
            Directionality(
              textDirection: TextDirection.ltr,
              child: Text.rich(
                TextSpan(children: [
                  TextSpan(text: 'Raf', style: theme.textTheme.displaySmall?.copyWith(fontWeight: FontWeight.w700)),
                  TextSpan(text: 'Go', style: theme.textTheme.displaySmall?.copyWith(fontWeight: FontWeight.w700, color: theme.colorScheme.secondary)),
                ]),
                textAlign: TextAlign.center,
              ),
            ),
            const SizedBox(height: 24),
            Text(tr(context, 'auth.title'), style: theme.textTheme.headlineSmall),
            Text(tr(context, 'auth.subtitle'), style: theme.textTheme.bodyMedium),
            const SizedBox(height: 24),
            if (!codeStep) ...[
              TextField(
                key: const Key('phone'),
                controller: phone,
                keyboardType: TextInputType.phone,
                textDirection: TextDirection.ltr,
                autofillHints: const [AutofillHints.telephoneNumber],
                decoration: InputDecoration(labelText: tr(context, 'auth.phone'), hintText: tr(context, 'auth.phone_hint'), border: const OutlineInputBorder()),
              ),
              const SizedBox(height: 16),
              FilledButton(key: const Key('send'), onPressed: busy ? null : _send, child: Text(tr(context, 'auth.send_code'))),
            ] else ...[
              Text(tr(context, 'auth.code_sent', {'phone': phone.text})),
              const SizedBox(height: 12),
              TextField(
                key: const Key('code'),
                controller: code,
                keyboardType: TextInputType.number,
                textDirection: TextDirection.ltr,
                maxLength: 6,
                autofillHints: const [AutofillHints.oneTimeCode],
                decoration: InputDecoration(labelText: tr(context, 'auth.code'), border: const OutlineInputBorder()),
              ),
              FilledButton(key: const Key('verify'), onPressed: busy ? null : _verify, child: Text(tr(context, 'auth.verify'))),
              TextButton(onPressed: () => setState(() => codeStep = false), child: Text(tr(context, 'auth.change_phone'))),
            ],
            if (error != null) Padding(padding: const EdgeInsets.only(top: 12), child: Text(error!, style: TextStyle(color: theme.colorScheme.error))),
          ],
        ),
      ),
    );
  }
}
