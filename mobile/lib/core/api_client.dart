import 'dart:convert';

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
class ApiClient {
  ApiClient({required this.baseUrl, http.Client? client}) : _http = client ?? http.Client();

  final String baseUrl;
  final http.Client _http;
  String? token;
  String? context;
  String locale = 'ar';
  void Function()? onUnauthenticated;

  Map<String, String> _headers({bool json = false}) => {
        'Accept': 'application/json',
        'Accept-Language': locale,
        if (json) 'Content-Type': 'application/json',
        if (token != null) 'Authorization': 'Bearer $token',
        'X-RafGo-Context': ?context,
      };

  Future<Map<String, dynamic>> get(String path) => _send('GET', path);
  Future<Map<String, dynamic>> post(String path, [Object? body]) => _send('POST', path, body ?? const {});
  Future<Map<String, dynamic>> put(String path, Object body) => _send('PUT', path, body);
  Future<Map<String, dynamic>> patch(String path, Object body) => _send('PATCH', path, body);

  Future<Map<String, dynamic>> _send(String method, String path, [Object? body]) async {
    final req = http.Request(method, Uri.parse('$baseUrl$path'))..headers.addAll(_headers(json: body != null));
    if (body != null) req.body = jsonEncode(body);
    return _decode(await http.Response.fromStream(await _http.send(req)));
  }

  /// Multipart upload (identity documents). Fields are sent as text parts.
  Future<Map<String, dynamic>> upload(String path, {required String field, required List<int> bytes, required String filename, required String mime, Map<String, String> fields = const {}}) async {
    final req = http.MultipartRequest('POST', Uri.parse('$baseUrl$path'))
      ..headers.addAll(_headers())
      ..fields.addAll(fields)
      ..files.add(http.MultipartFile.fromBytes(field, bytes, filename: filename, contentType: MediaType.parse(mime)));
    return _decode(await http.Response.fromStream(await _http.send(req)));
  }

  Map<String, dynamic> _decode(http.Response res) {
    final text = utf8.decode(res.bodyBytes);
    final Object? data = text.isEmpty ? null : jsonDecode(text);
    if (res.statusCode >= 400) {
      if (res.statusCode == 401) onUnauthenticated?.call();
      throw ApiException.fromResponse(res.statusCode, data);
    }
    return data is Map<String, dynamic> ? data : <String, dynamic>{};
  }
}
