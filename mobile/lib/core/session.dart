import 'package:flutter/foundation.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import 'api_client.dart';

/// Where the bearer token lives. Production uses the platform keystore/keychain (SECURITY_POLICY §4).
abstract class TokenStore {
  Future<String?> read(String key);
  Future<void> write(String key, String? value);
}

class SecureTokenStore implements TokenStore {
  const SecureTokenStore();
  static const _s = FlutterSecureStorage();
  @override
  Future<String?> read(String key) => _s.read(key: key);
  @override
  Future<void> write(String key, String? value) => value == null ? _s.delete(key: key) : _s.write(key: key, value: value);
}

class MemoryTokenStore implements TokenStore {
  final _m = <String, String>{};
  @override
  Future<String?> read(String key) async => _m[key];
  @override
  Future<void> write(String key, String? value) async => value == null ? _m.remove(key) : _m[key] = value;
}

class AccountContext {
  AccountContext.fromJson(Map<String, dynamic> j)
    : key = j['key'] as String,
      type = j['type'] as String,
      organizationId = j['organization_id'] as String?,
      name = j['name'],
      verificationStatus = j['verification_status'] as String?,
      permissions = ((j['permissions'] as List?) ?? const []).cast<String>();

  final String key;
  final String type; // worker | organization
  final String? organizationId;
  final Object? name; // {ar,en} map or string
  final String? verificationStatus;
  final List<String> permissions;

  bool get isWorker => type == 'worker';

  String displayName(String locale) {
    final n = name;
    if (n is Map) return (n[locale] ?? n['ar'] ?? '').toString();
    return n?.toString() ?? '';
  }
}

/// Signed-in user, their accounts (worker profile and/or organizations), and the active one.
class Session extends ChangeNotifier {
  Session({required this.api, TokenStore? store}) : _store = store ?? const SecureTokenStore() {
    api.onUnauthenticated = () => signOut(remote: false);
  }

  final ApiClient api;
  final TokenStore _store;
  Map<String, dynamic>? me;
  List<AccountContext> contexts = const [];
  AccountContext? active;

  /// Runs before a deliberate sign-out while the token still works (push: stop sending to this phone).
  Future<void> Function()? beforeSignOut;

  bool get signedIn => api.token != null && me != null;

  /// What the person chose at sign-up: `company` or `promoter` (null for older accounts).
  String? get accountType => me?['account_type'] as String?;

  Future<void> restore() async {
    api.token = await _store.read('token');
    if (api.token == null) return;
    try {
      await loadMe(preferred: await _store.read('context'));
    } on ApiException {
      await signOut(remote: false);
    }
  }

  Future<void> signIn(String token) async {
    api.token = token;
    await _store.write('token', token);
    await loadMe();
  }

  Future<void> loadMe({String? preferred}) async {
    me = await api.get('/me');
    contexts = ((me!['contexts'] as List?) ?? const []).map((c) => AccountContext.fromJson(c as Map<String, dynamic>)).toList();
    final keep = preferred ?? active?.key;
    final match = contexts.where((c) => c.key == keep);
    await switchTo(match.isNotEmpty ? match.first : (contexts.length == 1 ? contexts.first : null));
  }

  Future<void> switchTo(AccountContext? ctx) async {
    active = ctx;
    api.context = ctx?.key;
    await _store.write('context', ctx?.key);
    notifyListeners();
  }

  Future<void> signOut({bool remote = true}) async {
    if (remote && api.token != null) {
      try {
        await beforeSignOut?.call();
      } on Exception {
        // Best effort.
      }
      try {
        await api.post('/auth/logout');
      } on Exception {
        // Token is dropped locally either way.
      }
    }
    api.token = null;
    api.context = null;
    me = null;
    contexts = const [];
    active = null;
    await _store.write('token', null);
    await _store.write('context', null);
    notifyListeners();
  }
}
