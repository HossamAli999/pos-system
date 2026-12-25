/// The portal's address. Set it at build time with
/// `--dart-define=API_BASE_URL=https://erp.example.com`, or type it on the
/// sign-in screen (it is remembered).
const String kDefaultBaseUrl = String.fromEnvironment('API_BASE_URL');

String normalizeBaseUrl(String url) {
  var u = url.trim();
  if (u.isEmpty) return u;
  if (!u.startsWith('http://') && !u.startsWith('https://')) u = 'https://$u';
  while (u.endsWith('/')) {
    u = u.substring(0, u.length - 1);
  }
  return u;
}
