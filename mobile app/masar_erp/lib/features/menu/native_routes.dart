import '../../core/models/me.dart';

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
    case '/products/create':
      return '/products?add';
    case '/cash-register':
      return '/register';
    case '/purchases':
      return '/purchases';
    case '/purchases/create':
      return '/purchases?add';
    case '/stock-transfers':
      return '/records/stock-transfers';
    case '/stock-adjustments':
      return '/records/stock-adjustments';
    case '/expenses':
      return '/records/expenses';
    case '/reports/profit-loss':
    case '/reports/trending-products':
    case '/reports/expense-report':
      return '/reports';
    case '/reports/stock-report':
      return '/reports/stock';
    case '/account/account':
      return '/accounts';
    case '/my-approvals':
      return '/approvals';
    case '/hr/attendance':
      return '/attendance';
    case '/hr/leave-requests':
      return '/leave';
    case '/crm/leads':
    case '/crm/leads/board':
      return '/leads';
    case '/crm/leads/create':
      return '/leads?add';
    case '/crm/my-tasks':
      return '/follow-ups';
    case '/projects':
      return '/projects';
    case '/projects/create':
      return '/projects?add';
  }
  return null;
}

/// Where a menu item goes in the app.
String routeForMenu(MenuNode n) => n.route ?? routeForMenuPath(n.path!);

String routeForMenuPath(String path) => nativeRouteFor(path) ?? '/portal?path=${Uri.encodeQueryComponent(path)}';
