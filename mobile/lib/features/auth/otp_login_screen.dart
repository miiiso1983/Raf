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

enum _Mode { login, register, verify, forgot, reset, phone }

class _OtpLoginScreenState extends State<OtpLoginScreen> {
  // Phone-code fallback
  final phone = TextEditingController();
  final code = TextEditingController();
  bool codeStep = false;
  // Username / e-mail + password (ADR-060)
  _Mode mode = _Mode.login;
  final login = TextEditingController();
  final password = TextEditingController();
  final password2 = TextEditingController();
  final fullName = TextEditingController();
  final username = TextEditingController();
  final email = TextEditingController();
  final regPhone = TextEditingController();
  final emailCode = TextEditingController();
  String accountType = 'promoter';
  String? notice;
  bool busy = false;
  String? error;
  // Groups tokens per install on the server; not a secret.
  static final deviceUid = List.generate(16, (_) => Random.secure().nextInt(256).toRadixString(16).padLeft(2, '0')).join();

  Map<String, String> get _device => {'device_uid': deviceUid, 'platform': Theme.of(context).platform == TargetPlatform.iOS ? 'ios' : 'android'};

  void _go(_Mode m, {String? note}) => setState(() {
    mode = m;
    error = null;
    notice = note;
    emailCode.clear();
    codeStep = false;
  });

  Future<void> _run(Future<void> Function() fn) async {
    setState(() {
      busy = true;
      error = null;
    });
    try {
      await fn();
    } on ApiException catch (e) {
      if (e.code == 'auth.email_unverified') {
        email.text = '${e.extra['email'] ?? email.text}';
        if (!mounted) return;
        _go(_Mode.verify, note: tr(context, 'auth.pw_unverified', {'email': email.text}));
        return;
      }
      setState(() => error = e.errors.values.isNotEmpty ? e.errors.values.first.first : e.message);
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
    final res = await session.api.post('/auth/otp/verify', {'phone': phone.text, 'code': code.text, 'device': _device});
    await session.signIn(res['token'] as String);
  });

  Future<void> _login() => _run(() async {
    final session = SessionScope.of(context);
    final res = await session.api.post('/auth/login', {'login': login.text.trim(), 'password': password.text, 'device': _device});
    await session.signIn(res['token'] as String);
  });

  Future<void> _register() => _run(() async {
    final res = await SessionScope.of(context).api.post('/auth/register', {
      'full_name': fullName.text.trim(),
      'username': username.text.trim(),
      'email': email.text.trim(),
      'phone': regPhone.text.trim(),
      'password': password.text,
      'password_confirmation': password2.text,
      'account_type': accountType,
    });
    email.text = '${res['email'] ?? email.text.trim()}';
    if (mounted) _go(_Mode.verify, note: tr(context, 'auth.pw_code_sent', {'email': email.text}));
  });

  Future<void> _confirmEmail() => _run(() async {
    final session = SessionScope.of(context);
    final res = await session.api.post('/auth/register/verify', {'email': email.text.trim(), 'code': emailCode.text.trim(), 'device': _device});
    await session.signIn(res['token'] as String);
  });

  Future<void> _resend() => _run(() async {
    await SessionScope.of(context).api.post('/auth/register/resend', {'email': email.text.trim()});
    if (mounted) setState(() => notice = tr(context, 'auth.pw_code_sent', {'email': email.text}));
  });

  Future<void> _forgot() => _run(() async {
    await SessionScope.of(context).api.post('/auth/password/forgot', {'email': email.text.trim()});
    if (mounted) _go(_Mode.reset, note: tr(context, 'auth.pw_reset_sent', {'email': email.text}));
  });

  Future<void> _reset() => _run(() async {
    await SessionScope.of(context).api.post('/auth/password/reset', {'email': email.text.trim(), 'code': emailCode.text.trim(), 'password': password.text, 'password_confirmation': password2.text});
    login.text = email.text.trim();
    password.clear();
    password2.clear();
    if (mounted) _go(_Mode.login, note: tr(context, 'auth.pw_changed'));
  });

  Widget _field(String key, TextEditingController c, String label, {bool secret = false, TextInputType? type, List<String>? hints, IconData? icon, String? helper, bool ltr = true}) => Padding(
    padding: const EdgeInsets.only(bottom: 12),
    child: TextField(
      key: Key(key),
      controller: c,
      obscureText: secret,
      keyboardType: type,
      autocorrect: false,
      textDirection: ltr ? TextDirection.ltr : null,
      autofillHints: hints,
      decoration: InputDecoration(labelText: label, helperText: helper, prefixIcon: icon == null ? null : Icon(icon)),
    ),
  );

  Widget _link(String key, String label, VoidCallback onTap) => TextButton(key: Key(key), onPressed: busy ? null : onTap, child: Text(label));

  List<Widget> _form(BuildContext context) {
    String t(String k) => tr(context, k);
    switch (mode) {
      case _Mode.login:
        return [
          _field('login', login, t('auth.pw_login'), hints: const [AutofillHints.username], icon: Icons.person_outline),
          _field('password', password, t('auth.pw_password'), secret: true, hints: const [AutofillHints.password], icon: Icons.lock_outline),
          FilledButton(key: const Key('sign-in'), onPressed: busy ? null : _login, child: Text(t('auth.pw_sign_in'))),
          Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: [_link('to-forgot', t('auth.pw_forgot'), () => _go(_Mode.forgot)), _link('to-register', t('auth.pw_new_account'), () => _go(_Mode.register))],
          ),
          const Divider(height: 24),
          OutlinedButton.icon(key: const Key('to-phone'), onPressed: busy ? null : () => _go(_Mode.phone), icon: const Icon(Icons.phone_iphone), label: Text(t('auth.pw_use_phone'))),
        ];
      case _Mode.register:
        return [
          Text(t('auth.account_type'), style: Theme.of(context).textTheme.titleSmall),
          const SizedBox(height: 6),
          SegmentedButton<String>(
            key: const Key('account-type'),
            segments: [
              ButtonSegment(value: 'promoter', icon: const Icon(Icons.badge_outlined), label: Text(t('auth.type_promoter'))),
              ButtonSegment(value: 'company', icon: const Icon(Icons.storefront_outlined), label: Text(t('auth.type_company'))),
            ],
            selected: {accountType},
            onSelectionChanged: (v) => setState(() => accountType = v.first),
          ),
          Padding(
            padding: const EdgeInsets.only(top: 4, bottom: 12),
            child: Text(t(accountType == 'company' ? 'auth.type_company_hint' : 'auth.type_promoter_hint'), style: Theme.of(context).textTheme.bodySmall),
          ),
          _field('full-name', fullName, t('auth.pw_full_name'), hints: const [AutofillHints.name], ltr: false),
          _field('username', username, t('auth.pw_username'), hints: const [AutofillHints.newUsername], helper: t('auth.pw_username_hint')),
          _field('email', email, t('auth.pw_email'), type: TextInputType.emailAddress, hints: const [AutofillHints.email]),
          _field('reg-phone', regPhone, t('auth.phone'), type: TextInputType.phone, hints: const [AutofillHints.telephoneNumber]),
          _field('new-password', password, t('auth.pw_password'), secret: true, hints: const [AutofillHints.newPassword], helper: t('auth.pw_password_hint')),
          _field('new-password2', password2, t('auth.pw_password_confirm'), secret: true, hints: const [AutofillHints.newPassword]),
          FilledButton(key: const Key('create'), onPressed: busy ? null : _register, child: Text(t('auth.pw_create'))),
          _link('to-login', t('auth.pw_have_account'), () => _go(_Mode.login)),
        ];
      case _Mode.verify:
        return [
          _field('email-code', emailCode, t('auth.pw_email_code'), type: TextInputType.number, hints: const [AutofillHints.oneTimeCode]),
          FilledButton(key: const Key('confirm-email'), onPressed: busy ? null : _confirmEmail, child: Text(t('auth.verify'))),
          Row(mainAxisAlignment: MainAxisAlignment.spaceBetween, children: [_link('resend', t('auth.pw_resend'), _resend), _link('to-login', t('auth.pw_back'), () => _go(_Mode.login))]),
        ];
      case _Mode.forgot:
        return [
          _field('forgot-email', email, t('auth.pw_email'), type: TextInputType.emailAddress, hints: const [AutofillHints.email]),
          FilledButton(key: const Key('send-reset'), onPressed: busy ? null : _forgot, child: Text(t('auth.send_code'))),
          _link('to-login', t('auth.pw_back'), () => _go(_Mode.login)),
        ];
      case _Mode.reset:
        return [
          _field('reset-code', emailCode, t('auth.pw_email_code'), type: TextInputType.number, hints: const [AutofillHints.oneTimeCode]),
          _field('reset-password', password, t('auth.pw_new_password'), secret: true, hints: const [AutofillHints.newPassword], helper: t('auth.pw_password_hint')),
          _field('reset-password2', password2, t('auth.pw_password_confirm'), secret: true, hints: const [AutofillHints.newPassword]),
          FilledButton(key: const Key('save-password'), onPressed: busy ? null : _reset, child: Text(t('auth.pw_save_password'))),
          _link('to-login', t('auth.pw_back'), () => _go(_Mode.login)),
        ];
      case _Mode.phone:
        return _phoneForm(context);
    }
  }

  List<Widget> _phoneForm(BuildContext context) {
    final theme = Theme.of(context);
    return [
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
      _link('to-password', tr(context, 'auth.pw_use_password'), () => _go(_Mode.login)),
    ];
  }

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
                        Row(
                          children: [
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
                          ],
                        ),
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
                Text(tr(context, mode == _Mode.phone ? 'auth.subtitle' : 'auth.pw_${mode.name}_title'), style: theme.textTheme.titleMedium),
                const SizedBox(height: 16),
                if (notice != null)
                  Padding(
                    padding: const EdgeInsets.only(bottom: 12),
                    child: Text(notice!, key: const Key('notice'), style: theme.textTheme.bodyMedium),
                  ),
                ..._form(context),
                if (error != null)
                  Padding(
                    padding: const EdgeInsets.only(top: 12),
                    child: Text(error!, style: TextStyle(color: theme.colorScheme.error)),
                  ),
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
    decoration: BoxDecoration(
      shape: BoxShape.circle,
      border: Border.all(
        color: RafGoColors.brandTurquoise.withValues(alpha: alpha),
        width: width,
      ),
    ),
  );
}
