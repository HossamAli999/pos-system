import 'package:flutter_test/flutter_test.dart';
import 'package:masar_erp/core/format.dart';
import 'package:masar_erp/core/models/me.dart';
import 'package:masar_erp/features/menu/menu_icons.dart';
import 'package:masar_erp/features/menu/native_routes.dart';
import 'package:masar_erp/features/pos/cart.dart';
import 'package:masar_erp/features/pos/pos_screen.dart';
import 'package:material_ui/material_ui.dart';

Business _business({String placement = 'after', String th = ',', String dec = '.', String date = 'd-m-Y', Object time = '12'}) =>
    Business.fromJson({
      'id': 1,
      'name': 'Shop',
      'date_format': date,
      'time_format': time,
      'quantity_precision': '2',
      'currency': {'symbol': 'ج.م', 'thousand_separator': th, 'decimal_separator': dec, 'placement': placement, 'precision': 2},
    });

PosProduct _product(double price) => PosProduct.fromJson({
      'variation_id': 7,
      'product_id': 3,
      'name': 'Tea',
      'price_inc_tax': price,
      'enable_stock': true,
      'qty_available': 10,
    });

void main() {
  group('Fmt follows the business settings', () {
    test('money with separators and symbol placement', () {
      expect(Fmt(_business()).money(1234567.5), '1,234,567.50 ج.م');
      expect(Fmt(_business(placement: 'before', th: '.', dec: ',')).money(-1234.5), 'ج.م ${ltr('-1.234,50')}');
    });

    test('quantities drop decimals only when whole', () {
      final f = Fmt(_business());
      expect(f.qty(3), '3');
      expect(f.qty(2.5), '2.50');
    });

    test('dates in the PHP date format and the 12 hour clock', () {
      final f = Fmt(_business());
      final d = DateTime(2026, 12, 5, 14, 7);
      expect(f.date(d), '05-12-2026');
      expect(f.dateTime(d), ltr('05-12-2026 02:07 PM'));
      expect(Fmt.parse('2026-12-05 14:07:00'), d);
      expect(Fmt.apiDate(d), '2026-12-05');
    });
  });

  group('cart math', () {
    test('line and order discounts, shipping, never below zero', () {
      final line = CartLine(product: _product(100), quantity: 2);
      expect(line.total, 200);
      line
        ..discountType = 'percentage'
        ..discount = 10;
      expect(line.total, 180);
      final cart = Cart(lines: [line], discountType: 'fixed', discount: 30, shipping: 5);
      expect(cart.subtotal, 180);
      expect(cart.total, 155);
      expect(Cart(lines: [line], discount: 500).total, 0);
      expect(Cart(lines: [line], discountType: 'percentage', discount: 50).orderDiscount, 90);
    });

    test('the API payload carries what the POS form needs', () {
      final json = CartLine(product: _product(12.5), quantity: 3).toJson();
      expect(json, {'variation_id': 7, 'quantity': 3.0, 'unit_price_inc_tax': 12.5, 'discount_type': 'fixed', 'discount_amount': 0.0});
    });
  });

  test('lines without Arabic read left to right, the rest as they are', () {
    expect(bidi('(378) 400-1234'), ltr('(378) 400-1234'));
    expect(bidi('64 GB, 128 GB\nفرع 2'), '${ltr('64 GB, 128 GB')}\nفرع 2');
    expect(bidi(''), '');
  });

  test('numbers typed with Arabic digits or a comma', () {
    expect(parseNumber('١٢٫٥'), 12.5);
    expect(parseNumber('7,25'), 7.25);
    expect(parseNumber(' '), null);
    expect(plain(3), '3');
    expect(plain(2.5), '2.5');
  });

  group('menu', () {
    test('portal pages with a screen of their own open natively', () {
      expect(routeForMenuPath('/home'), '/home');
      expect(routeForMenuPath('/pos/create'), '/pos');
      expect(routeForMenuPath('/sells'), '/sales');
      expect(routeForMenuPath('/sells/quotations'), '/sales?status=quotation');
      expect(routeForMenuPath('/contacts?type=supplier'), '/contacts/supplier');
      expect(routeForMenuPath('/cash-register'), '/register');
    });

    test('everything else opens the portal page', () {
      expect(routeForMenuPath('/reports/profit-loss'), '/reports');
      expect(routeForMenuPath('/reports/stock-report'), '/reports/stock');
      expect(routeForMenuPath('/account/account'), '/accounts');
      expect(routeForMenuPath('/reports/tax-report'), '/portal?path=%2Freports%2Ftax-report');
      expect(nativeRouteFor('/contacts?type=customer&foo=1'), '/contacts/customer');
      expect(nativeRouteFor('/purchases'), '/purchases');
      expect(nativeRouteFor('/stock-adjustments'), '/records/stock-adjustments');
      expect(nativeRouteFor('/expenses'), '/records/expenses');
      expect(nativeRouteFor('/purchases/create'), '/purchases?add');
      expect(nativeRouteFor('/crm/leads/create'), '/leads?add');
      expect(nativeRouteFor('/purchases/import'), isNull);
      expect(nativeRouteFor('/hr/attendance'), '/attendance');
      expect(nativeRouteFor('/hr/leave-requests'), '/leave');
      expect(nativeRouteFor('/my-approvals'), '/approvals');
      expect(nativeRouteFor('/crm/leads/board'), '/leads');
      expect(nativeRouteFor('/crm/my-tasks'), '/follow-ups');
      expect(nativeRouteFor('/projects'), '/projects');
    });

    test('Font Awesome icons map to Material icons', () {
      expect(menuIcon('fas fa-tachometer-alt'), Icons.dashboard_outlined);
      expect(menuIcon('fa fas fa-users'), Icons.group_outlined);
      expect(menuIcon('fa fa-unknown-thing'), Icons.circle_outlined);
      expect(menuIcon(null), Icons.circle_outlined);
    });
  });
}
