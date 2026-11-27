import type { AppliedCoupon, CartTotals, Coupon, OrderPriceSnapshot } from "@/types";

const FREE_DELIVERY_THRESHOLD = 499;
const DELIVERY_FEE = 39;
const HANDLING_FEE = 9;
const GREEN_FEE = 5;
const TAX_RATE = 0.05;

/**
 * Centralized pricing & coupon calculation engine shared across:
 * - CartContext (live recalculation on every quantity/item/coupon mutation)
 * - OrderSummary & CheckoutForm
 * - /api/customer/coupons/validate & /api/customer/checkout/quote
 * - Order creation & immutable OrderPriceSnapshot
 *
 * Stacking rule:
 * - Only one coupon can be active per checkout.
 * - Percentage coupons calculate off the eligible product subtotal (never double-stacked).
 * - Farm-level product discounts (MRP -> sellingPrice) are already reflected in `unitPrice`;
 *   coupons with `stackable: false` do not stack on top of already-discounted items when
 *   explicitly configured, while standard marketplace coupons like FRSH20 apply cleanly
 *   to the eligible cart subtotal.
 */

export interface PricableLine {
  productId: string;
  variantId: string;
  quantity: number;
  unitPrice: number;
  mrp: number;
  farmListingId?: string;
  farmId?: string;
  vendorId?: string;
  categorySlugs?: string[];
}

export interface CouponValidationResult {
  ok: boolean;
  message: string;
  coupon?: AppliedCoupon;
  eligibleSubtotal?: number;
}

export const DEFAULT_MARKETPLACE_COUPONS: Coupon[] = [
  {
    code: "FRSH20",
    aliases: ["FRESH20"],
    description: "20% off on orders above ₹399",
    type: "percent",
    value: 20,
    minOrder: 399,
    maxDiscount: 500,
    startsAt: "2025-01-01T00:00:00.000Z",
    expiry: "2028-12-31T23:59:59.000Z",
    stackable: true,
    active: true,
    terms: [
      "20% off on eligible orders above ₹399.",
      "Maximum discount ₹500 per order.",
      "Cannot be combined with other coupon codes.",
    ],
  },
  {
    code: "GREEN50",
    description: "Flat ₹50 off on orders above ₹499",
    type: "flat",
    value: 50,
    minOrder: 499,
    startsAt: "2025-01-01T00:00:00.000Z",
    expiry: "2028-12-31T23:59:59.000Z",
    stackable: true,
    active: true,
    terms: [
      "Flat ₹50 discount on orders above ₹499.",
      "Not applicable with other coupons.",
    ],
  },
  {
    code: "ZEROWASTE",
    description: "Free delivery on any order",
    type: "free-delivery",
    value: 0,
    minOrder: 0,
    startsAt: "2025-01-01T00:00:00.000Z",
    expiry: "2028-12-31T23:59:59.000Z",
    stackable: true,
    active: true,
    terms: ["Removes the standard delivery fee on your order."],
  },
  {
    code: "AGRI15",
    description: "15% off fertilizers & bio inputs above ₹999",
    type: "percent",
    value: 15,
    minOrder: 999,
    maxDiscount: 500,
    startsAt: "2025-01-01T00:00:00.000Z",
    expiry: "2028-12-31T23:59:59.000Z",
    categorySlugs: ["organic-fertilizers"],
    stackable: true,
    active: true,
    terms: [
      "Valid on organic fertilizers and bio inputs above ₹999.",
      "Maximum discount ₹500 per order.",
    ],
  },
  {
    code: "MANGO10",
    description: "10% off fruit boxes above ₹999",
    type: "percent",
    value: 10,
    minOrder: 999,
    maxDiscount: 200,
    startsAt: "2025-01-01T00:00:00.000Z",
    expiry: "2028-12-31T23:59:59.000Z",
    categorySlugs: ["fruits"],
    stackable: true,
    active: true,
    terms: ["Valid on fresh fruits above ₹999.", "Maximum discount ₹200."],
  },
];

export function findCouponRule(
  rawCode: string,
  catalog: Coupon[] = DEFAULT_MARKETPLACE_COUPONS,
): Coupon | null {
  const normalized = rawCode.trim().toUpperCase();
  if (!normalized) return null;
  return (
    catalog.find(
      (c) =>
        c.code.toUpperCase() === normalized ||
        (c.aliases ?? []).some((alias) => alias.toUpperCase() === normalized),
    ) ?? null
  );
}

export function eligibleSubtotalForCoupon(
  lines: PricableLine[],
  rule: Coupon,
): number {
  return lines.reduce((sum, line) => {
    if (line.quantity <= 0 || line.unitPrice < 0) return sum;
    if (rule.farmId && line.farmId !== rule.farmId) return sum;
    if (
      rule.categorySlugs &&
      rule.categorySlugs.length > 0 &&
      line.categorySlugs &&
      line.categorySlugs.length > 0 &&
      !line.categorySlugs.some((slug) => rule.categorySlugs!.includes(slug))
    ) {
      return sum;
    }
    if (rule.stackable === false && line.mrp > line.unitPrice) {
      return sum;
    }
    return sum + line.unitPrice * line.quantity;
  }, 0);
}

export function validateAndComputeCoupon(
  rawCode: string,
  lines: PricableLine[],
  options?: {
    catalog?: Coupon[];
    now?: Date;
  },
): CouponValidationResult {
  const catalog = options?.catalog ?? DEFAULT_MARKETPLACE_COUPONS;
  const now = options?.now ?? new Date();
  const normalized = rawCode.trim().toUpperCase();
  if (!normalized) {
    return { ok: false, message: "Enter a coupon code." };
  }

  const rule = findCouponRule(normalized, catalog);
  if (!rule || rule.active === false) {
    return { ok: false, message: "Invalid or inactive coupon code. Try FRSH20 or GREEN50." };
  }

  if (rule.startsAt) {
    const startTs = Date.parse(rule.startsAt);
    if (Number.isFinite(startTs) && now.getTime() < startTs) {
      return { ok: false, message: `Coupon ${rule.code} is not active yet.` };
    }
  }

  if (rule.expiry) {
    const expiryTs = Date.parse(rule.expiry);
    if (Number.isFinite(expiryTs) && now.getTime() > expiryTs) {
      return { ok: false, message: `Coupon ${rule.code} has expired.` };
    }
  }

  const eligibleSubtotal = eligibleSubtotalForCoupon(lines, rule);
  if (eligibleSubtotal <= 0) {
    return {
      ok: false,
      message: rule.farmId
        ? `Coupon ${rule.code} applies only to items from the participating farm.`
        : `No eligible items in your basket for ${rule.code}.`,
    };
  }

  if (eligibleSubtotal < rule.minOrder) {
    const remaining = Math.ceil(rule.minOrder - eligibleSubtotal);
    return {
      ok: false,
      message: `Add eligible items worth ₹${remaining} more to use ${rule.code}.`,
    };
  }

  let discount = 0;
  if (rule.type === "percent") {
    const rawDiscount = Math.round((eligibleSubtotal * rule.value) / 100);
    discount = Math.min(rawDiscount, rule.maxDiscount ?? Infinity, eligibleSubtotal);
  } else if (rule.type === "flat") {
    discount = Math.min(rule.value, eligibleSubtotal);
  }

  const applied: AppliedCoupon = {
    code: rule.code,
    description: rule.description,
    discount,
    type: rule.type,
    value: rule.value,
  };

  return {
    ok: true,
    message:
      discount > 0
        ? `${rule.code} applied — you save ₹${discount}`
        : `${rule.code} applied — ${rule.description}`,
    coupon: applied,
    eligibleSubtotal,
  };
}

export function calculateCartPricing(
  lines: PricableLine[],
  appliedCoupon: AppliedCoupon | null,
  options?: {
    includeEstimatedFees?: boolean;
  },
): { totals: CartTotals; priceSnapshot: OrderPriceSnapshot } {
  const includeFees = options?.includeEstimatedFees ?? true;
  const subtotal = lines.reduce((sum, l) => sum + l.unitPrice * l.quantity, 0);
  const mrpTotal = lines.reduce((sum, l) => sum + Math.max(l.mrp, l.unitPrice) * l.quantity, 0);
  const discount = Math.min(Math.max(0, appliedCoupon?.discount ?? 0), subtotal);
  const eligibleAfterDiscount = Math.max(0, subtotal - discount);

  const deliveryFee =
    !includeFees ||
    subtotal === 0 ||
    subtotal >= FREE_DELIVERY_THRESHOLD ||
    appliedCoupon?.type === "free-delivery"
      ? 0
      : DELIVERY_FEE;
  const handlingFee = !includeFees || subtotal === 0 ? 0 : HANDLING_FEE;
  const greenFee = !includeFees || subtotal === 0 ? 0 : GREEN_FEE;
  const tax = !includeFees || subtotal === 0 ? 0 : Math.round(eligibleAfterDiscount * TAX_RATE);
  const total = Math.max(0, eligibleAfterDiscount + deliveryFee + handlingFee + greenFee + tax);

  const totals: CartTotals = {
    subtotal,
    mrpTotal,
    savings: Math.max(0, mrpTotal - subtotal),
    deliveryFee,
    handlingFee,
    greenFee,
    discount,
    tax,
    total,
  };

  const priceSnapshot: OrderPriceSnapshot = {
    capturedAt: new Date().toISOString(),
    currency: "INR",
    couponCode: appliedCoupon?.code,
    items: lines.map((l) => ({
      productId: l.productId,
      variantId: l.variantId,
      farmListingId: l.farmListingId,
      farmId: l.farmId,
      vendorId: l.vendorId,
      unitPrice: l.unitPrice,
      mrp: Math.max(l.mrp, l.unitPrice),
      quantity: l.quantity,
      lineSubtotal: l.unitPrice * l.quantity,
    })),
    subtotal,
    discount,
    deliveryFee,
    handlingFee,
    greenFee,
    tax,
    total,
  };

  return { totals, priceSnapshot };
}
