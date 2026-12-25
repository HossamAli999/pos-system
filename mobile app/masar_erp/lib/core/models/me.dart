/// What the app gets at sign-in from GET /api/v1/me.
class Me {
  Me({
    required this.user,
    required this.business,
    required this.permissions,
    required this.locations,
    required this.menu,
  });

  final AppUser user;
  final Business business;
  final Set<String> permissions;
  final List<Location> locations;
  final List<MenuNode> menu;

  bool get isAdmin => user.isAdmin || permissions.contains('*');

  /// Same rule as the portal: an admin has every permission.
  bool can(String permission) => isAdmin || permissions.contains(permission);
  bool canAny(Iterable<String> list) => list.any(can);

  factory Me.fromJson(Map<String, dynamic> j) => Me(
        user: AppUser.fromJson(j['user'] as Map<String, dynamic>),
        business: Business.fromJson(j['business'] as Map<String, dynamic>),
        permissions: ((j['permissions'] as List?) ?? const []).map((e) => '$e').toSet(),
        locations: ((j['locations'] as List?) ?? const [])
            .map((e) => Location.fromJson(e as Map<String, dynamic>))
            .toList(),
        menu: ((j['menu'] as List?) ?? const []).map((e) => MenuNode.fromJson(e as Map<String, dynamic>)).toList(),
      );
}

class AppUser {
  AppUser({required this.id, required this.username, required this.name, this.email, this.language, this.isAdmin = false});
  final int id;
  final String username;
  final String name;
  final String? email;
  final String? language;
  final bool isAdmin;

  factory AppUser.fromJson(Map<String, dynamic> j) => AppUser(
        id: (j['id'] as num).toInt(),
        username: '${j['username'] ?? ''}',
        name: '${j['name'] ?? ''}'.trim().isEmpty ? '${j['username'] ?? ''}' : '${j['name']}',
        email: j['email'] as String?,
        language: j['language'] as String?,
        isAdmin: j['is_admin'] == true,
      );
}

class Currency {
  Currency({
    required this.symbol,
    this.code,
    this.thousandSeparator = ',',
    this.decimalSeparator = '.',
    this.placement = 'before',
    this.precision = 2,
  });
  final String symbol;
  final String? code;
  final String thousandSeparator;
  final String decimalSeparator;
  final String placement;
  final int precision;

  factory Currency.fromJson(Map<String, dynamic> j) => Currency(
        symbol: '${j['symbol'] ?? ''}',
        code: j['code'] as String?,
        thousandSeparator: '${j['thousand_separator'] ?? ','}',
        decimalSeparator: '${j['decimal_separator'] ?? '.'}',
        placement: '${j['placement'] ?? 'before'}',
        precision: _int(j['precision']) ?? 2,
      );
}

class Business {
  Business({
    required this.id,
    required this.name,
    required this.currency,
    this.logoUrl,
    this.dateFormat = 'm/d/Y',
    this.timeFormat = 24,
    this.quantityPrecision = 2,
    this.enabledModules = const [],
  });
  final int id;
  final String name;
  final String? logoUrl;
  final Currency currency;
  final String dateFormat;
  final int timeFormat;
  final int quantityPrecision;
  final List<String> enabledModules;

  factory Business.fromJson(Map<String, dynamic> j) => Business(
        id: _int(j['id'])!,
        name: '${j['name'] ?? ''}',
        logoUrl: j['logo_url'] as String?,
        currency: Currency.fromJson((j['currency'] as Map?)?.cast<String, dynamic>() ?? const {}),
        dateFormat: '${j['date_format'] ?? 'm/d/Y'}',
        timeFormat: _int(j['time_format']) ?? 24,
        quantityPrecision: _int(j['quantity_precision']) ?? 2,
        enabledModules: ((j['enabled_modules'] as List?) ?? const []).map((e) => '$e').toList(),
      );
}

class Location {
  Location({required this.id, required this.name});
  final int id;
  final String name;
  factory Location.fromJson(Map<String, dynamic> j) => Location(id: _int(j['id'])!, name: '${j['name']}');
}

/// One item of the portal's sidebar: a page (path) or a group (children).
class MenuNode {
  MenuNode({required this.title, this.path, this.route, this.icon, this.children = const []});
  final String title;
  final String? path;

  /// The app's own screen for the page, when the server names one.
  final String? route;
  final String? icon;
  final List<MenuNode> children;

  factory MenuNode.fromJson(Map<String, dynamic> j) => MenuNode(
        title: '${j['title'] ?? ''}',
        path: j['path'] as String?,
        route: j['route'] as String?,
        icon: j['icon'] as String?,
        children: ((j['children'] as List?) ?? const []).map((e) => MenuNode.fromJson(e as Map<String, dynamic>)).toList(),
      );
}

/// The API sends some numbers as strings (they come from settings columns).
int? _int(dynamic v) => v is num ? v.toInt() : int.tryParse('${v ?? ''}');
