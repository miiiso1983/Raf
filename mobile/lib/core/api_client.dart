import 'dart:convert';
import 'dart:math';
import 'dart:typed_data';

import 'package:http/http.dart' as http;
import 'package:http_parser/http_parser.dart';

/// RFC 9457 problem+json from the RafGo API, surfaced with its stable [code].
class ApiException implements Exception {
  ApiException(this.status, this.code, this.message, {this.errors = const {}, this.extra = const {}});

  factory ApiException.fromResponse(int status, Object? body) {
    final m = body is Map<String, dynamic> ? body : const <String, dynamic>{};
    final errors = <String, List<String>>{};
    final raw = m['errors'];
    if (raw is Map) {
      raw.forEach((k, v) => errors['$k'] = (v as List).map((e) => '$e').toList());
    }
    return ApiException(status, (m['code'] ?? 'http.error') as String, (m['message'] ?? 'HTTP $status') as String, errors: errors, extra: m);
  }

  final int status;
  final String code;
  final String message;
  final Map<String, List<String>> errors;
  final Map<String, dynamic> extra;

  String? field(String name) => errors[name]?.first;

  @override
  String toString() => 'ApiException($status, $code): $message';
}

/// Thin HTTP client: bearer token, active context header, locale, JSON in/out.
/// Random UUID v4 for Idempotency-Key headers.
String newIdempotencyKey() {
  final r = Random.secure();
  final b = List<int>.generate(16, (_) => r.nextInt(256));
  b[6] = (b[6] & 0x0f) | 0x40;
  b[8] = (b[8] & 0x3f) | 0x80;
  final h = b.map((x) => x.toRadixString(16).padLeft(2, '0')).join();
  return '${h.substring(0, 8)}-${h.substring(8, 12)}-${h.substring(12, 16)}-${h.substring(16, 20)}-${h.substring(20)}';
}

class ApiClient {
  ApiClient({required this.baseUrl, http.Client? client}) : _http = client ?? http.Client();

  final String baseUrl;
  final http.Client _http;
  String? token;
  String? context;
  String locale = 'ar';
  void Function()? onUnauthenticated;

  /// The server's bot filter (Imunify360 on Cloudways) refuses the default `Dart/x (dart:io)` agent, so the app names itself.
  static const userAgent = 'Mozilla/5.0 (Mobile; RafGoApp/1.0)';

  Map<String, String> _headers({bool json = false}) => {
    'User-Agent': userAgent,
    'Accept': 'application/json',
    'Accept-Language': locale,
    if (json) 'Content-Type': 'application/json',
    if (token != null) 'Authorization': 'Bearer $token',
    'X-RafGo-Context': ?context,
  };

  Future<Map<String, dynamic>> get(String path) => _send('GET', path);
  Future<Map<String, dynamic>> post(String path, [Object? body]) => _send('POST', path, body ?? const {});

  /// POST with an Idempotency-Key (booking mutations require one, REQ-ASG-013). Pass the same [key] to retry safely.
  Future<Map<String, dynamic>> postIdempotent(String path, [Object? body, String? key]) =>
      _send('POST', path, body ?? const {}, {'Idempotency-Key': key ?? newIdempotencyKey()});
  Future<Map<String, dynamic>> delete(String path) => _send('DELETE', path);
  Future<Map<String, dynamic>> put(String path, Object body) => _send('PUT', path, body);
  Future<Map<String, dynamic>> patch(String path, Object body) => _send('PATCH', path, body);

  Future<Map<String, dynamic>> _send(String method, String path, [Object? body, Map<String, String> extra = const {}]) async {
    final req = http.Request(method, Uri.parse('$baseUrl$path'))
      ..headers.addAll(_headers(json: body != null))
      ..headers.addAll(extra);
    if (body != null) req.body = jsonEncode(body);
    return _decode(await http.Response.fromStream(await _http.send(req)));
  }

  /// A private picture (e.g. a shelf plan) that needs the sign-in token, so it cannot be a plain image link.
  Future<Uint8List> bytes(String path) async {
    final res = await _http.get(Uri.parse('$baseUrl$path'), headers: _headers());
    if (res.statusCode >= 400) _decode(res);
    return res.bodyBytes;
  }

  /// Multipart upload (identity documents). Fields are sent as text parts.
  Future<Map<String, dynamic>> upload(
    String path, {
    required String field,
    required List<int> bytes,
    required String filename,
    required String mime,
    Map<String, String> fields = const {},
  }) async {
    final req = http.MultipartRequest('POST', Uri.parse('$baseUrl$path'))
      ..headers.addAll(_headers())
      ..fields.addAll(fields)
      ..files.add(http.MultipartFile.fromBytes(field, bytes, filename: filename, contentType: MediaType.parse(mime)));
    return _decode(await http.Response.fromStream(await _http.send(req)));
  }

  Map<String, dynamic> _decode(http.Response res) {
    final text = utf8.decode(res.bodyBytes);
    Object? data;
    try {
      data = text.isEmpty ? null : jsonDecode(text);
    } on FormatException {
      // A proxy or firewall answered with HTML/text instead of the API.
      throw ApiException(res.statusCode, 'server.unavailable', res.statusCode >= 400 ? 'HTTP ${res.statusCode}' : 'Unexpected response');
    }
    if (res.statusCode >= 400) {
      if (res.statusCode == 401) onUnauthenticated?.call();
      throw ApiException.fromResponse(res.statusCode, data);
    }
    return data is Map<String, dynamic> ? data : <String, dynamic>{};
  }
}
