import 'dart:math';

import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../core/api_client.dart';
import '../../l10n/strings.dart';
import '../../theme/rafgo_tokens.dart';
import '../../theme/rg_widgets.dart';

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
      body: ListView(
        padding: EdgeInsets.zero,
        children: [
          // Brand hero (mobile redesign, ADR-055)
          Container(
            decoration: const BoxDecoration(
              gradient: rgHeroGradient,
              borderRadius: BorderRadiusDirectional.only(bottomStart: Radius.circular(36), bottomEnd: Radius.circular(36)),
            ),
            child: SafeArea(
              bottom: false,
              child: Stack(
                children: [
                  PositionedDirectional(end: -60, top: -30, child: _ring(200, 34, .10)),
                  PositionedDirectional(start: -50, bottom: -60, child: _ring(150, 22, .06)),
                  Padding(
                    padding: const EdgeInsets.fromLTRB(24, 8, 24, 40),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Row(children: [
                          const RgBrandMark(onDark: true, size: 24),
                          const Spacer(),
                          TextButton(
                            style: TextButton.styleFrom(foregroundColor: Colors.white),
                            onPressed: () {
                              final loc = AppLocale.of(context);
                              loc.value = Locale(loc.value.languageCode == 'ar' ? 'en' : 'ar');
                            },
                            child: Text(tr(context, 'settings.language')),
                          ),
                        ]),
                        const SizedBox(height: 36),
                        Text(tr(context, 'auth.title'), style: theme.textTheme.headlineMedium?.copyWith(color: Colors.white)),
                        const SizedBox(height: 8),
                        Text(tr(context, 'auth.tagline'), style: theme.textTheme.bodyLarge?.copyWith(color: Colors.white.withValues(alpha: .8))),
                      ],
                    ),
                  ),
                ],
              ),
            ),
          ),
          Padding(
            padding: const EdgeInsets.fromLTRB(24, 28, 24, 24),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text(tr(context, 'auth.subtitle'), style: theme.textTheme.titleMedium),
                const SizedBox(height: 16),
                if (!codeStep) ...[
                  TextField(
                    key: const Key('phone'),
                    controller: phone,
                    keyboardType: TextInputType.phone,
                    textDirection: TextDirection.ltr,
                    autofillHints: const [AutofillHints.telephoneNumber],
                    decoration: InputDecoration(labelText: tr(context, 'auth.phone'), hintText: tr(context, 'auth.phone_hint'), prefixIcon: const Icon(Icons.phone_iphone)),
                  ),
                  const SizedBox(height: 16),
                  FilledButton(key: const Key('send'), onPressed: busy ? null : _send, child: Text(tr(context, 'auth.send_code'))),
                ] else ...[
                  Text(tr(context, 'auth.code_sent', {'phone': phone.text}), style: theme.textTheme.bodySmall),
                  const SizedBox(height: 12),
                  TextField(
                    key: const Key('code'),
                    controller: code,
                    keyboardType: TextInputType.number,
                    textDirection: TextDirection.ltr,
                    textAlign: TextAlign.center,
                    maxLength: 6,
                    style: theme.textTheme.headlineSmall?.copyWith(letterSpacing: 8),
                    autofillHints: const [AutofillHints.oneTimeCode],
                    decoration: InputDecoration(labelText: tr(context, 'auth.code')),
                  ),
                  FilledButton(key: const Key('verify'), onPressed: busy ? null : _verify, child: Text(tr(context, 'auth.verify'))),
                  TextButton(onPressed: () => setState(() => codeStep = false), child: Text(tr(context, 'auth.change_phone'))),
                ],
                if (error != null) Padding(padding: const EdgeInsets.only(top: 12), child: Text(error!, style: TextStyle(color: theme.colorScheme.error))),
              ],
            ),
          ),
        ],
      ),
    );
  }

  Widget _ring(double size, double width, double alpha) => Container(
        width: size,
        height: size,
        decoration: BoxDecoration(shape: BoxShape.circle, border: Border.all(color: RafGoColors.brandTurquoise.withValues(alpha: alpha), width: width)),
      );
}
