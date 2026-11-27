import type {
  ApprovalStatus,
  FarmProductListing,
  ListingApprovalAudit,
  OrderItem,
  OrderStatus,
  OrderSubOrder,
} from "@/types";

/**
 * Multi-vendor agricultural marketplace domain helpers:
 * - Strict farm-listing parsing & active-price isolation (pending price changes
 *   never affect customer-facing active prices).
 * - Vendor authorization isolation (Vendor A can never access/modify Vendor B).
 * - Super-admin approval state machine with mandatory rejection reasons & audit trail.
 * - Single checkout -> 1 Parent Order + per-farm/per-vendor Sub-Orders splitting.
 * - Combined parent order status derived from independent sub-order statuses.
 */

const VALID_APPROVAL_STATUSES: ApprovalStatus[] = [
  "draft",
  "pending",
  "approved",
  "rejected",
  "suspended",
];

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function text(value: unknown, max = 255): string {
  return typeof value === "string" ? value.trim().slice(0, max) : "";
}

function num(value: unknown, fallback = 0): number {
  const n = typeof value === "number" ? value : Number(value);
  return Number.isFinite(n) ? n : fallback;
}

export function parseFarmListing(value: unknown): FarmProductListing | null {
  if (!isRecord(value)) return null;
  const id = text(value.id, 64);
  const productId = text(value.productId, 64);
  const vendorId = text(value.vendorId, 64);
  const farmId = text(value.farmId, 64);
  const farmName = text(value.farmName, 160);
  if (!id || !productId || !vendorId || !farmId || !farmName) return null;

  const approvalStatus = VALID_APPROVAL_STATUSES.includes(value.approvalStatus as ApprovalStatus)
    ? (value.approvalStatus as ApprovalStatus)
    : "draft";

  const sellingPrice = Math.max(0, num(value.sellingPrice, 0));
  const mrp = Math.max(sellingPrice, num(value.mrp, sellingPrice));
  const stockQuantity = Math.max(0, Math.floor(num(value.stockQuantity, 0)));
  const minOrderQuantity = Math.max(1, Math.floor(num(value.minOrderQuantity, 1)));

  return {
    id,
    productId,
    vendorId,
    farmId,
    farmSlug: text(value.farmSlug, 128) || farmId,
    farmName,
    farmLocation: text(value.farmLocation, 160),
    farmImage: text(value.farmImage, 500) || undefined,
    isVerifiedFarm: value.isVerifiedFarm === true,
    sellerRating: Math.min(5, Math.max(0, num(value.sellerRating, 0))),
    sellingPrice,
    mrp,
    approvedDiscountPercent: Math.min(95, Math.max(0, num(value.approvedDiscountPercent, 0))),
    stockQuantity,
    minOrderQuantity,
    variations: Array.isArray(value.variations)
      ? value.variations.map((v) => text(v, 64)).filter(Boolean)
      : undefined,
    productCondition: text(value.productCondition, 64) || undefined,
    deliveryEstimate: text(value.deliveryEstimate, 120) || undefined,
    deliveryAvailable: value.deliveryAvailable !== false,
    approvalStatus,
    rejectionReason: text(value.rejectionReason, 500) || undefined,
    active: value.active === true,
    pendingPrice: value.pendingPrice !== undefined && value.pendingPrice !== null
      ? Math.max(0, num(value.pendingPrice, 0))
      : undefined,
    pendingDiscountPercent:
      value.pendingDiscountPercent !== undefined && value.pendingDiscountPercent !== null
        ? Math.min(95, Math.max(0, num(value.pendingDiscountPercent, 0)))
        : undefined,
    updatedAt: text(value.updatedAt, 64) || new Date().toISOString(),
  };
}

export function parseFarmListings(value: unknown): FarmProductListing[] {
  if (!Array.isArray(value)) return [];
  return value.map(parseFarmListing).filter((x): x is FarmProductListing => x !== null);
}

/** Customer-visible listings must be approved, active, and belong to a valid farm. */
export function getPublishableListingsForProduct(
  listings: FarmProductListing[],
  productId: string,
): FarmProductListing[] {
  return listings
    .filter(
      (l) =>
        l.productId === productId &&
        l.approvalStatus === "approved" &&
        l.active &&
        Boolean(l.farmId) &&
        Boolean(l.vendorId),
    )
    .sort((a, b) => a.sellingPrice - b.sellingPrice);
}

/**
 * Returns the customer-facing active selling price of a listing.
 * Pending price changes awaiting super-admin approval NEVER affect this value.
 */
export function getActiveListingPrice(listing: FarmProductListing): number {
  return listing.sellingPrice;
}

/** Strict multi-vendor authorization check: Vendor A may never access Vendor B's data. */
export function canVendorAccessEntity(
  actorRole: "vendor" | "super_admin",
  actorVendorId: string | null | undefined,
  entityVendorId: string,
): boolean {
  if (actorRole === "super_admin") return true;
  if (!actorVendorId || !entityVendorId) return false;
  return actorVendorId === entityVendorId;
}

/**
 * Super-admin approval state transition with mandatory rejection reason and audit log.
 * Vendors cannot bypass approval via direct requests.
 */
export function applyListingApprovalDecision(
  listing: FarmProductListing,
  decision: {
    actorId: string;
    actorRole: "super_admin" | "vendor";
    action: "approve" | "reject" | "suspend";
    reason?: string;
    now?: string;
  },
): { ok: true; listing: FarmProductListing; audit: ListingApprovalAudit } | { ok: false; error: string } {
  if (decision.actorRole !== "super_admin") {
    return { ok: false, error: "Only a super admin can approve, reject, or suspend listings." };
  }
  const timestamp = decision.now ?? new Date().toISOString();
  if (decision.action === "reject" && (!decision.reason || decision.reason.trim().length < 3)) {
    return { ok: false, error: "A rejection reason is required." };
  }

  let nextListing: FarmProductListing;
  let nextStatus: ApprovalStatus;

  if (decision.action === "approve") {
    nextStatus = "approved";
    nextListing = {
      ...listing,
      approvalStatus: "approved",
      active: true,
      rejectionReason: undefined,
      sellingPrice: listing.pendingPrice !== undefined ? listing.pendingPrice : listing.sellingPrice,
      approvedDiscountPercent:
        listing.pendingDiscountPercent !== undefined
          ? listing.pendingDiscountPercent
          : listing.approvedDiscountPercent,
      pendingPrice: undefined,
      pendingDiscountPercent: undefined,
      updatedAt: timestamp,
    };
  } else if (decision.action === "reject") {
    nextStatus = "rejected";
    nextListing = {
      ...listing,
      approvalStatus: listing.active ? listing.approvalStatus : "rejected",
      rejectionReason: decision.reason!.trim(),
      pendingPrice: undefined,
      pendingDiscountPercent: undefined,
      updatedAt: timestamp,
    };
  } else {
    nextStatus = "suspended";
    nextListing = {
      ...listing,
      approvalStatus: "suspended",
      active: false,
      rejectionReason: decision.reason?.trim() || "Suspended by marketplace administrator.",
      updatedAt: timestamp,
    };
  }

  const audit: ListingApprovalAudit = {
    id: `aud-${listing.id}-${Date.now()}`,
    entityType: listing.pendingPrice !== undefined ? "price_change" : "listing",
    entityId: listing.id,
    actorId: decision.actorId,
    actorRole: "super_admin",
    action: decision.action,
    previousStatus: listing.approvalStatus,
    nextStatus,
    reason: decision.reason?.trim(),
    timestamp,
  };

  return { ok: true, listing: nextListing, audit };
}

/**
 * Splits a single customer checkout into 1 Parent Order + independent Vendor/Farm Sub-Orders.
 * Proportionally allocates coupon discount across sub-orders without rounding drift.
 */
export function splitOrderIntoSubOrders(
  parentOrderId: string,
  items: OrderItem[],
  totalDiscount: number,
  placedAt: string,
): OrderSubOrder[] {
  const groups = new Map<string, OrderItem[]>();
  for (const item of items) {
    const key = `${item.vendorId ?? "store"}::${item.farmId ?? "store"}`;
    const list = groups.get(key) ?? [];
    list.push(item);
    groups.set(key, list);
  }

  const orderSubtotal = items.reduce((sum, i) => sum + i.lineTotal, 0);
  const groupEntries = [...groups.entries()];
  let remainingDiscount = Math.min(Math.max(0, totalDiscount), orderSubtotal);

  return groupEntries.map(([, groupItems], idx) => {
    const first = groupItems[0];
    const subtotal = groupItems.reduce((sum, i) => sum + i.lineTotal, 0);
    const isLast = idx === groupEntries.length - 1;
    const share =
      orderSubtotal > 0
        ? isLast
          ? remainingDiscount
          : Math.min(remainingDiscount, Math.round((subtotal / orderSubtotal) * totalDiscount))
        : 0;
    remainingDiscount = Math.max(0, remainingDiscount - share);

    const farmId = first.farmId ?? "store";
    const vendorId = first.vendorId ?? "store";
    const farmName = first.farmName ?? (first.sellerName || "Agro");

    return {
      id: `${parentOrderId}-SUB-${idx + 1}`,
      parentOrderId,
      vendorId,
      farmId,
      farmSlug: first.farmSlug,
      farmName,
      status: "placed",
      items: groupItems,
      subtotal,
      discount: share,
      total: Math.max(0, subtotal - share),
      tracking: [
        {
          id: `${parentOrderId}-SUB-${idx + 1}-placed`,
          status: "placed",
          title: "Order Placed",
          description: `Assigned to ${farmName} for fulfilment.`,
          timestamp: placedAt,
          completed: true,
        },
      ],
    };
  });
}

/**
 * Derives the parent order's combined fulfilment status from its vendor sub-orders.
 * Only returns "delivered" when EVERY non-cancelled sub-order is delivered.
 */
export function deriveParentOrderStatus(subOrders: OrderSubOrder[]): OrderStatus {
  if (subOrders.length === 0) return "placed";
  const statuses = subOrders.map((s) => s.status);
  if (statuses.every((s) => s === "cancelled")) return "cancelled";
  if (statuses.every((s) => s === "returned")) return "returned";
  const active = statuses.filter((s) => s !== "cancelled" && s !== "returned");
  if (active.length === 0) return "cancelled";
  if (active.every((s) => s === "delivered")) return "delivered";
  if (active.some((s) => s === "out-for-delivery" || s === "delivered")) return "out-for-delivery";
  if (active.some((s) => s === "packed")) return "packed";
  if (active.some((s) => s === "confirmed")) return "confirmed";
  return "placed";
}

/** Filter sub-orders so Vendor A only ever sees Vendor A's sub-orders. */
export function filterSubOrdersForVendor(
  subOrders: OrderSubOrder[],
  vendorId: string,
): OrderSubOrder[] {
  return subOrders.filter((s) => s.vendorId === vendorId);
}
