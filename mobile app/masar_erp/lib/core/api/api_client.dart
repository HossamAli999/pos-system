import 'package:dio/dio.dart';

/// An API error as the portal words it (already in the user's language).
class ApiException implements Exception {
  ApiException(this.message, {this.status, this.errors = const {}});
  final String message;
  final int? status;
  final Map<String, List<String>> errors;

  bool get isUnauthorized => status == 401;

  /// The first field error, or the message.
  String get display => errors.values.expand((e) => e).firstOrNull ?? message;

  @override
  String toString() => display;
}

/// Talks to /api/v1 with the user's token and language.
class ApiClient {
  ApiClient({required String baseUrl, String? token, String language = 'ar', void Function()? onUnauthorized})
      : _dio = Dio(BaseOptions(
          baseUrl: '$baseUrl/api/v1',
          connectTimeout: const Duration(seconds: 20),
          receiveTimeout: const Duration(seconds: 40),
          headers: {
            'Accept': 'application/json',
            'Accept-Language': language,
            if (token != null && token.isNotEmpty) 'Authorization': 'Bearer $token',
          },
        )) {
    _dio.interceptors.add(InterceptorsWrapper(onError: (e, handler) {
      if (e.response?.statusCode == 401 && token != null) onUnauthorized?.call();
      handler.next(e);
    }));
  }

  final Dio _dio;

  Future<Map<String, dynamic>> get(String path, {Map<String, dynamic>? query}) =>
      _send(() => _dio.get(path, queryParameters: _clean(query)));

  Future<Map<String, dynamic>> post(String path, [Object? data]) => _send(() => _dio.post(path, data: data));

  Future<Map<String, dynamic>> put(String path, [Object? data]) => _send(() => _dio.put(path, data: data));

  Future<Map<String, dynamic>> delete(String path) => _send(() => _dio.delete(path));

  Map<String, dynamic>? _clean(Map<String, dynamic>? q) =>
      q == null ? null : (Map.of(q)..removeWhere((k, v) => v == null || v == ''));

  Future<Map<String, dynamic>> _send(Future<Response<dynamic>> Function() call) async {
    try {
      final res = await call();
      final data = res.data;
      if (data is Map<String, dynamic>) return data;
      return {'data': data};
    } on DioException catch (e) {
      throw _toApiException(e);
    }
  }

  ApiException _toApiException(DioException e) {
    final res = e.response;
    if (res == null) {
      return ApiException(e.type == DioExceptionType.connectionTimeout || e.type == DioExceptionType.receiveTimeout
          ? 'timeout'
          : 'network');
    }
    final body = res.data;
    var message = 'HTTP ${res.statusCode}';
    final errors = <String, List<String>>{};
    if (body is Map) {
      message = '${body['message'] ?? body['msg'] ?? message}';
      final errs = body['errors'];
      if (errs is Map) {
        errs.forEach((k, v) => errors['$k'] = v is List ? v.map((x) => '$x').toList() : ['$v']);
      }
    }
    return ApiException(message, status: res.statusCode, errors: errors);
  }
}
