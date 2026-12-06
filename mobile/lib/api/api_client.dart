import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:http/http.dart' as http;

import '../config.dart';

/// Error in the API's documented envelope: {error:{code,message,details}}.
class ApiException implements Exception {
  ApiException(this.code, this.message, {this.status = 0, this.details = const {}});
  final String code;
  final String message;
  final int status;
  final Map<String, dynamic> details;

  /// First message per field, from validation errors.
  Map<String, String> get fields {
    final f = details['fields'];
    if (f is! Map) return {};
    return f.map((k, v) => MapEntry(k.toString(), v is List && v.isNotEmpty ? v.first.toString() : v.toString()));
  }

  bool get isUnauthenticated => status == 401;
  @override
  String toString() => message;
}

class ApiClient {
  ApiClient({http.Client? client, FlutterSecureStorage? storage})
      : _http = client ?? http.Client(),
        _storage = storage ?? const FlutterSecureStorage();

  final http.Client _http;
  final FlutterSecureStorage _storage;
  static const _tokenKey = 'eagleeye_token';
  String? _token;

  /// Called when the server rejects the token (expired, revoked from another device).
  void Function()? onUnauthenticated;

  Future<void> loadToken() async => _token = await _storage.read(key: _tokenKey);
  bool get hasToken => _token != null && _token!.isNotEmpty;

  Future<void> setToken(String? token) async {
    _token = token;
    token == null ? await _storage.delete(key: _tokenKey) : await _storage.write(key: _tokenKey, value: token);
  }

  Uri _uri(String path, [Map<String, String?>? query]) {
    final q = query == null ? null : (Map.of(query)..removeWhere((_, v) => v == null || v.isEmpty));
    return Uri.parse('${AppConfig.apiBaseUrl}$path').replace(queryParameters: q?.isEmpty == true ? null : q?.cast<String, String>());
  }

  Map<String, String> _headers([Map<String, String>? extra]) => {
        'Accept': 'application/json',
        'Content-Type': 'application/json',
        'X-Client': 'app',
        if (hasToken) 'Authorization': 'Bearer $_token',
        ...?extra,
      };

  Future<Map<String, dynamic>> get(String path, {Map<String, String?>? query}) => _send(() => _http.get(_uri(path, query), headers: _headers()));
  Future<Map<String, dynamic>> post(String path, [Map<String, dynamic>? body, Map<String, String>? headers]) =>
      _send(() => _http.post(_uri(path), headers: _headers(headers), body: jsonEncode(body ?? {})));
  Future<Map<String, dynamic>> patch(String path, Map<String, dynamic> body) => _send(() => _http.patch(_uri(path), headers: _headers(), body: jsonEncode(body)));
  Future<Map<String, dynamic>> delete(String path) => _send(() => _http.delete(_uri(path), headers: _headers()));

  Future<Map<String, dynamic>> upload(String path, File file, {Map<String, String> fields = const {}}) => _send(() async {
        final req = http.MultipartRequest('POST', _uri(path))
          ..headers.addAll(_headers()..remove('Content-Type'))
          ..fields.addAll(fields)
          ..files.add(await http.MultipartFile.fromPath('document', file.path));
        return http.Response.fromStream(await _http.send(req));
      });

  Future<Map<String, dynamic>> _send(Future<http.Response> Function() call) async {
    http.Response res;
    try {
      res = await call().timeout(const Duration(seconds: 45));
    } on TimeoutException {
      throw ApiException('network_timeout', 'EagleEye is taking too long to respond. Check your connection and try again.');
    } on SocketException {
      throw ApiException('network_error', 'Could not reach EagleEye. Check your connection and try again.');
    } on http.ClientException {
      throw ApiException('network_error', 'Could not reach EagleEye. Check your connection and try again.');
    }
    if (res.statusCode == 204 || res.body.isEmpty) return {};
    dynamic body;
    try {
      body = jsonDecode(utf8.decode(res.bodyBytes));
    } catch (_) {
      throw ApiException('bad_response', 'Something went wrong on our side. Please try again in a moment.', status: res.statusCode);
    }
    if (res.statusCode >= 200 && res.statusCode < 300) return body is Map<String, dynamic> ? body : {'data': body};
    final err = body is Map && body['error'] is Map ? body['error'] as Map : const {};
    final ex = ApiException(
      (err['code'] ?? 'http_${res.statusCode}').toString(),
      (err['message'] ?? 'Something went wrong. Please try again.').toString(),
      status: res.statusCode,
      details: err['details'] is Map ? Map<String, dynamic>.from(err['details'] as Map) : const {},
    );
    if (ex.isUnauthenticated && hasToken) onUnauthenticated?.call();
    throw ex;
  }
}
