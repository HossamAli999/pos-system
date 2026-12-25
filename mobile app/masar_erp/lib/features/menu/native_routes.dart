/// Which portal pages have a screen of their own in the app. Anything else
/// opens as the portal page itself, signed in, inside the app.
String? nativeRouteFor(String path) {
  final uri = Uri.parse(path);
  final type = uri.queryParameters['type'];
  switch (uri.path) {
    case '/home':
      return '/home';
    case '/pos/create':
      return '/pos';
    case '/pos':
    case '/sells':
      return '/sales';
    case '/sells/drafts':
      return '/sales?status=draft';
    case '/sells/quotations':
      return '/sales?status=quotation';
    case '/contacts':
      if (type == 'customer' || type == 'supplier') return '/contacts/$type';
      return null;
    case '/products':
      return '/products';
    case '/cash-register':
      return '/register';
    case '/purchases':
      return '/purchases';
    case '/stock-transfers':
      return '/stock-transfers';
    case '/stock-adjustments':
      return '/stock-adjustments';
    case '/expenses':
      return '/expenses';
    case '/reports/profit-loss':
    case '/reports/trending-products':
    case '/reports/expense-report':
      return '/reports';
    case '/reports/stock-report':
      return '/reports/stock';
    case '/account/account':
      return '/accounts';
  }
  return null;
}

/// Where a menu item goes in the app.
String routeForMenuPath(String path) => nativeRouteFor(path) ?? '/portal?path=${Uri.encodeQueryComponent(path)}';
