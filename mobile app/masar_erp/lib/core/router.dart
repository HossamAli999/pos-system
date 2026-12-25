import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../features/auth/splash_screen.dart';
import '../features/approvals/approvals_screen.dart';
import '../features/crm/follow_ups_screen.dart';
import '../features/crm/lead_screen.dart';
import '../features/crm/leads_screen.dart';
import '../features/hr/attendance_screen.dart';
import '../features/hr/leave_screen.dart';
import '../features/projects/project_screen.dart';
import '../features/projects/projects_screen.dart';
import '../features/accounts/accounts_screen.dart';
import '../features/reports/report_screen.dart';
import '../features/reports/reports_screen.dart';
import '../features/reports/stock_report_screen.dart';
import '../features/inventory/purchases_screen.dart';
import '../features/records/record_screen.dart';
import '../features/records/records_screen.dart';
import '../features/auth/login_screen.dart';
import '../features/contacts/contact_screen.dart';
import '../features/contacts/contacts_screen.dart';
import '../features/contacts/ledger_screen.dart';
import '../features/home/home_screen.dart';
import '../features/menu/menu_screen.dart';
import '../features/portal/portal_screen.dart';
import '../features/pos/pos_screen.dart';
import '../features/products/products_screen.dart';
import '../features/register/register_screen.dart';
import '../features/sales/sale_screen.dart';
import '../features/sales/sales_screen.dart';
import '../features/settings/settings_screen.dart';
import '../features/shell/app_shell.dart';
import 'auth/session.dart';

/// Rebuilds the router's redirect when the session changes.
class _SessionListenable extends ChangeNotifier {
  _SessionListenable(Ref ref) {
    ref.listen(sessionProvider, (_, _) => notifyListeners());
    ref.listen(splashDoneProvider, (_, _) => notifyListeners());
  }
}

final routerProvider = Provider<GoRouter>((ref) {
  final refresh = _SessionListenable(ref);
  return GoRouter(
    initialLocation: '/home',
    refreshListenable: refresh,
    redirect: (context, state) {
      final session = ref.read(sessionProvider);
      if (session.isLoading && !session.hasValue || !ref.read(splashDoneProvider)) return '/splash';
      final signedIn = session.value?.signedIn ?? false;
      final loc = state.matchedLocation;
      if (!signedIn) return loc == '/login' ? null : '/login';
      if (loc == '/login' || loc == '/splash') return '/home';
      return null;
    },
    routes: [
      GoRoute(path: '/splash', builder: (_, _) => const SplashScreen()),
      GoRoute(path: '/login', builder: (_, _) => const LoginScreen()),
      StatefulShellRoute.indexedStack(
        builder: (context, state, shell) => AppShell(shell: shell),
        branches: [
          StatefulShellBranch(routes: [GoRoute(path: '/home', builder: (_, _) => const HomeScreen())]),
          StatefulShellBranch(routes: [GoRoute(path: '/pos', builder: (_, _) => const PosScreen())]),
          StatefulShellBranch(routes: [
            GoRoute(path: '/sales', builder: (_, s) => SalesScreen(status: s.uri.queryParameters['status'])),
          ]),
          StatefulShellBranch(routes: [GoRoute(path: '/menu', builder: (_, _) => const MenuScreen())]),
        ],
      ),
      GoRoute(path: '/sales/:id', builder: (_, s) => SaleScreen(id: int.parse(s.pathParameters['id']!))),
      GoRoute(path: '/register', builder: (_, _) => const RegisterScreen()),
      GoRoute(path: '/contacts/:type', builder: (_, s) => ContactsScreen(type: s.pathParameters['type']!)),
      GoRoute(path: '/contact/:id', builder: (_, s) => ContactScreen(id: int.parse(s.pathParameters['id']!))),
      GoRoute(path: '/contact/:id/ledger', builder: (_, s) => LedgerScreen(id: int.parse(s.pathParameters['id']!))),
      GoRoute(path: '/products', builder: (_, s) => ProductsScreen(key: ValueKey(s.uri), addNow: _add(s))),
      GoRoute(path: '/purchases', builder: (_, s) => PurchasesScreen(key: ValueKey(s.uri), addNow: _add(s))),
      GoRoute(path: '/purchases/:id', builder: (_, s) => PurchaseScreen(id: int.parse(s.pathParameters['id']!))),
      GoRoute(path: '/records/:module', builder: (_, s) => RecordsScreen(key: ValueKey(s.uri), module: s.pathParameters['module']!, filters: s.uri.queryParameters)),
      GoRoute(path: '/records/:module/new', builder: (_, s) => RecordsScreen(key: ValueKey(s.uri), module: s.pathParameters['module']!, addNow: true, formQuery: s.uri.queryParameters)),
      GoRoute(
        path: '/records/:module/:id',
        builder: (_, s) => RecordScreen(key: ValueKey(s.uri), module: s.pathParameters['module']!, id: int.parse(s.pathParameters['id']!)),
      ),
      GoRoute(path: '/reports', builder: (_, _) => const ReportsScreen()),
      GoRoute(path: '/report/:key', builder: (_, s) => ReportScreen(key: ValueKey(s.uri.path), report: s.pathParameters['key']!)),
      GoRoute(path: '/reports/stock', builder: (_, _) => const StockReportScreen()),
      GoRoute(path: '/accounts', builder: (_, _) => const AccountsScreen()),
      GoRoute(path: '/attendance', builder: (_, _) => const AttendanceScreen()),
      GoRoute(path: '/leave', builder: (_, _) => const LeaveScreen()),
      GoRoute(path: '/approvals', builder: (_, _) => const ApprovalsScreen()),
      GoRoute(path: '/leads', builder: (_, s) => LeadsScreen(key: ValueKey(s.uri), addNow: _add(s))),
      GoRoute(path: '/lead/:id', builder: (_, s) => LeadScreen(id: int.parse(s.pathParameters['id']!))),
      GoRoute(path: '/follow-ups', builder: (_, _) => const FollowUpsScreen()),
      GoRoute(path: '/projects', builder: (_, s) => ProjectsScreen(key: ValueKey(s.uri), addNow: _add(s))),
      GoRoute(path: '/projects/:id', builder: (_, s) => ProjectScreen(id: int.parse(s.pathParameters['id']!))),
      GoRoute(path: '/settings', builder: (_, _) => const SettingsScreen()),
      GoRoute(
        path: '/portal',
        builder: (_, s) => PortalScreen(path: s.uri.queryParameters['path'] ?? '/home', title: s.uri.queryParameters['title']),
      ),
    ],
  );
});

/// A menu item that adds a record opens the list with its form on top.
bool _add(GoRouterState s) => s.uri.queryParameters.containsKey('add');
