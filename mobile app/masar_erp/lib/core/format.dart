import 'package:intl/intl.dart';

import 'models/me.dart';

/// Keeps '3 Pc(s) × $ 350.00' reading left to right inside an Arabic line.
String ltr(String text) => '\u2066$text\u2069';

final _arabic = RegExp(r'[\u0620-\u064A]');

/// Lines with no Arabic in them (a phone number, "64 GB, 128 GB") read left to
/// right even inside an Arabic screen.
String bidi(String text) => text.split('\n').map((l) => l.isEmpty || _arabic.hasMatch(l) ? l : ltr(l)).join('\n');

/// Numbers, money and dates in the business's own format (as the portal
/// shows them): its thousand and decimal separators, currency symbol and
/// where it goes, decimal places and date format.
class Fmt {
  Fmt(this.business);
  final Business business;

  Currency get _c => business.currency;

  String number(num? value, {int? decimals}) {
    final v = (value ?? 0).toDouble();
    final places = decimals ?? _c.precision;
    final fixed = v.abs().toStringAsFixed(places);
    final parts = fixed.split('.');
    final intPart = parts[0].replaceAllMapped(RegExp(r'\B(?=(\d{3})+(?!\d))'), (_) => _c.thousandSeparator);
    final out = parts.length > 1 ? '$intPart${_c.decimalSeparator}${parts[1]}' : intPart;
    // isolated, or an Arabic line moves the minus sign to the other end
    return v < 0 ? ltr('-$out') : out;
  }

  String money(num? value) {
    final n = number(value);
    return _c.placement == 'after' ? '$n ${_c.symbol}' : '${_c.symbol} $n';
  }

  String qty(num? value) {
    final v = (value ?? 0).toDouble();
    // whole quantities without decimals, the rest with the business's places
    return v == v.roundToDouble() ? number(v, decimals: 0) : number(v, decimals: business.quantityPrecision);
  }

  /// The portal's PHP date format (m/d/Y, d-m-Y, …) as an intl pattern.
  String get _datePattern {
    const map = {'d': 'dd', 'j': 'd', 'm': 'MM', 'n': 'M', 'Y': 'yyyy', 'y': 'yy', 'M': 'MMM', 'F': 'MMMM'};
    final out = StringBuffer();
    for (final ch in business.dateFormat.split('')) {
      // letters with no meaning in PHP are quoted so intl keeps them as they are
      out.write(map[ch] ?? (RegExp(r'[A-Za-z]').hasMatch(ch) ? "'$ch'" : ch));
    }
    return out.toString();
  }

  String date(DateTime? d) => d == null ? '' : DateFormat(_datePattern).format(d);

  String time(DateTime? d) => d == null ? '' : (business.timeFormat == 12 ? DateFormat('hh:mm a') : DateFormat('HH:mm')).format(d);

  String dateTime(DateTime? d) => d == null ? '' : ltr('${date(d)} ${time(d)}');

  /// API dates (Y-m-d or Y-m-d H:i:s) to DateTime.
  static DateTime? parse(dynamic s) => s == null ? null : DateTime.tryParse('$s'.replaceFirst(' ', 'T'));

  /// What the API takes for a date filter.
  static String apiDate(DateTime d) => DateFormat('yyyy-MM-dd').format(d);
}

double toDouble(dynamic v) => v is num ? v.toDouble() : double.tryParse('${v ?? ''}') ?? 0;
