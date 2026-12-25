import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../api/api_client.dart';
import '../config.dart';
import '../models/me.dart';
import '../../features/prayer/adhan_alerts.dart';

/// App-wide preferences: language and light/dark.
class AppSettings {
  const AppSettings({this.locale = const Locale('ar'), this.themeMode = ThemeMode.system});
  final Locale locale;
  final ThemeMode themeMode;
  AppSettings copyWith({Locale? locale, ThemeMode? themeMode}) =>
      AppSettings(locale: locale ?? this.locale, themeMode: themeMode ?? this.themeMode);
}

final sharedPrefsProvider = Provider<SharedPreferences>((ref) => throw UnimplementedError('set in main()'));

class SettingsController extends Notifier<AppSettings> {
  @override
  AppSettings build() {
    final p = ref.watch(sharedPrefsProvider);
    return AppSettings(
      locale: Locale(p.getString('locale') ?? 'ar'),
      themeMode: ThemeMode.values.firstWhere((m) => m.name == p.getString('theme'), orElse: () => ThemeMode.system),
    );
  }

  void setLocale(Locale l) {
    ref.read(sharedPrefsProvider).setString('locale', l.languageCode);
    state = state.copyWith(locale: l);
  }

  void setThemeMode(ThemeMode m) {
    ref.read(sharedPrefsProvider).setString('theme', m.name);
    state = state.copyWith(themeMode: m);
  }
}

final settingsProvider = NotifierProvider<SettingsController, AppSettings>(SettingsController.new);

/// Who is signed in, to which server, and what /me said.
class Session {
  const Session({required this.baseUrl, this.token, this.me});
  final String baseUrl;
  final String? token;
  final Me? me;
  bool get signedIn => token != null && me != null;
}

const _storage = FlutterSecureStorage();

class SessionController extends AsyncNotifier<Session> {
  @override
  Future<Session> build() async {
    final prefs = ref.read(sharedPrefsProvider);
    final baseUrl = kDefaultBaseUrl.isNotEmpty ? normalizeBaseUrl(kDefaultBaseUrl) : (prefs.getString('base_url') ?? '');
    if (baseUrl.isEmpty) return Session(baseUrl: baseUrl);
    final token = await _storage.read(key: 'token');
    if (token == null) return Session(baseUrl: baseUrl);
    try {
      final me = await _fetchMe(baseUrl, token);
      return Session(baseUrl: baseUrl, token: token, me: me);
    } on ApiException catch (e) {
      if (e.isUnauthorized || e.status == 403) {
        await _storage.delete(key: 'token');
        return Session(baseUrl: baseUrl);
      }
      rethrow;
    }
  }

  Future<Me> _fetchMe(String baseUrl, String token) async {
    final lang = ref.read(settingsProvider).locale.languageCode;
    final data = await ApiClient(baseUrl: baseUrl, token: token, language: lang).get('/me');
    return Me.fromJson(data);
  }

  Future<void> signIn({required String baseUrl, required String username, required String password}) async {
    final url = normalizeBaseUrl(baseUrl);
    final lang = ref.read(settingsProvider).locale.languageCode;
    final res = await ApiClient(baseUrl: url, language: lang)
        .post('/auth/login', {'username': username, 'password': password, 'device_name': 'Masar mobile'});
    final token = '${res['token']}';
    final me = await _fetchMe(url, token);
    await _storage.write(key: 'token', value: token);
    await ref.read(sharedPrefsProvider).setString('base_url', url);
    state = AsyncData(Session(baseUrl: url, token: token, me: me));
  }

  Future<void> refreshMe() async {
    final s = state.value;
    if (s?.token == null) return;
    final me = await _fetchMe(s!.baseUrl, s.token!);
    state = AsyncData(Session(baseUrl: s.baseUrl, token: s.token, me: me));
  }

  Future<void> signOut({bool callServer = true}) async {
    final s = state.value;
    if (callServer && s?.token != null) {
      try {
        await ApiClient(baseUrl: s!.baseUrl, token: s.token).post('/auth/logout');
      } catch (_) {}
    }
    await _storage.delete(key: 'token');
    await cancelAdhanAlerts();
    state = AsyncData(Session(baseUrl: s?.baseUrl ?? ''));
  }
}

final sessionProvider = AsyncNotifierProvider<SessionController, Session>(SessionController.new);

/// The signed-in user's API client; a 401 signs the app out.
final apiProvider = Provider<ApiClient>((ref) {
  final s = ref.watch(sessionProvider).value;
  final lang = ref.watch(settingsProvider).locale.languageCode;
  return ApiClient(
    baseUrl: s?.baseUrl ?? '',
    token: s?.token,
    language: lang,
    onUnauthorized: () => ref.read(sessionProvider.notifier).signOut(callServer: false),
  );
});

/// What /me said (only read under the signed-in part of the app).
final meProvider = Provider<Me>((ref) => ref.watch(sessionProvider).value!.me!);
