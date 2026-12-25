import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../core/format.dart';

/// A product as the POS lists it (GET /pos/products).
class PosProduct {
  PosProduct.fromJson(Map<String, dynamic> j)
      : variationId = j['variation_id'] as int,
        productId = j['product_id'] as int,
        name = '${j['name']}',
        sku = j['sku'] as String?,
        imageUrl = j['image_url'] as String?,
        unit = j['unit'] as String?,
        allowDecimal = j['allow_decimal'] == true,
        price = toDouble(j['price_inc_tax']),
        enableStock = j['enable_stock'] == true,
        qtyAvailable = j['qty_available'] == null ? null : toDouble(j['qty_available']);

  final int variationId;
  final int productId;
  final String name;
  final String? sku;
  final String? imageUrl;
  final String? unit;
  final bool allowDecimal;
  final double price;
  final bool enableStock;
  final double? qtyAvailable;
}

class CartLine {
  CartLine({required this.product, this.quantity = 1, double? price, this.discountType = 'fixed', this.discount = 0})
      : price = price ?? product.price;

  final PosProduct product;
  double quantity;
  double price; // incl. tax
  String discountType; // fixed | percentage
  double discount;

  double get unitAfterDiscount => discountType == 'percentage' ? price * (1 - discount / 100) : price - discount;
  double get total => unitAfterDiscount * quantity;

  Map<String, dynamic> toJson() => {
        'variation_id': product.variationId,
        'quantity': quantity,
        'unit_price_inc_tax': price,
        'discount_type': discountType,
        'discount_amount': discount,
      };
}

class Cart {
  const Cart({this.lines = const [], this.contactId, this.contactName, this.discountType = 'fixed', this.discount = 0, this.shipping = 0, this.note = ''});

  final List<CartLine> lines;
  final int? contactId;
  final String? contactName;
  final String discountType;
  final double discount;
  final double shipping;
  final String note;

  double get subtotal => lines.fold(0, (s, l) => s + l.total);
  double get orderDiscount => discountType == 'percentage' ? subtotal * discount / 100 : discount;
  double get total => (subtotal - orderDiscount + shipping).clamp(0, double.infinity).toDouble();
  double get itemCount => lines.fold(0, (s, l) => s + l.quantity);

  Cart copyWith({List<CartLine>? lines, int? contactId, String? contactName, String? discountType, double? discount, double? shipping, String? note}) => Cart(
        lines: lines ?? this.lines,
        contactId: contactId ?? this.contactId,
        contactName: contactName ?? this.contactName,
        discountType: discountType ?? this.discountType,
        discount: discount ?? this.discount,
        shipping: shipping ?? this.shipping,
        note: note ?? this.note,
      );
}

class CartController extends Notifier<Cart> {
  @override
  Cart build() => const Cart();

  void add(PosProduct p, [double qty = 1]) {
    final lines = [...state.lines];
    final i = lines.indexWhere((l) => l.product.variationId == p.variationId);
    if (i >= 0) {
      lines[i].quantity += qty;
    } else {
      lines.add(CartLine(product: p, quantity: qty));
    }
    state = state.copyWith(lines: lines);
  }

  void setQty(CartLine line, double qty) {
    final lines = [...state.lines];
    if (qty <= 0) {
      lines.remove(line);
    } else {
      line.quantity = qty;
    }
    state = state.copyWith(lines: lines);
  }

  void update(CartLine line, {double? price, String? discountType, double? discount}) {
    if (price != null) line.price = price;
    if (discountType != null) line.discountType = discountType;
    if (discount != null) line.discount = discount;
    state = state.copyWith(lines: [...state.lines]);
  }

  void remove(CartLine line) => state = state.copyWith(lines: [...state.lines]..remove(line));

  void setCustomer(int id, String name) => state = state.copyWith(contactId: id, contactName: name);

  void setOrder({String? discountType, double? discount, double? shipping, String? note}) =>
      state = state.copyWith(discountType: discountType, discount: discount, shipping: shipping, note: note);

  /// After a sale: an empty cart, the same customer kept only if it was set.
  void clear() => state = const Cart();
}

final cartProvider = NotifierProvider<CartController, Cart>(CartController.new);
