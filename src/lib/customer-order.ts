import type {
  Address,
  CartTotals,
  Order,
  OrderDeliveryAssignment,
  OrderDeliveryBatch,
  OrderItem,
  OrderStatus,
  OrderSubOrder,
  OrderWarehouseDispatch,
  TrackingEvent,
} from "@/types";

type JsonRecord = Record<string, unknown>;

const ORDER_STATUSES: OrderStatus[] = [
  "placed",
  "confirmed",
  "packed",
  "out-for-delivery",
  "delivered",
  "cancelled",
  "return-requested",
  "returned",
];

/**
 * Canonical order-status normalizer shared across order cards, history tabs,
 * detail badges, and tracking timelines. Never infers "delivered" from
 * "Awaiting Cash on Delivery" or payment-pending states.
 */
export function normalizeTrackingStatus(title: string, fallback: OrderStatus): OrderStatus {
  const name = title.trim().toLowerCase();
  if (!name) return fallback;
  if (name.includes("cancel") || name.includes("refund")) {
    return "cancelled";
  }
  if (name.includes("return") && name.includes("request")) {
    return "return-requested";
  }
  if (/\breturned\b/.test(name)) {
    return "returned";
  }
  if (
    (name.includes("await") || name.includes("pending") || name.includes("cash on delivery")) &&
    !/\bdelivered\b/.test(name)
  ) {
    return "placed";
  }
  if (/\bdelivered\b/.test(name)) {
    return "delivered";
  }
  if (
    name.includes("ship") ||
    name.includes("out for delivery") ||
    name.includes("picked up") ||
    name.includes("dispatch")
  ) {
    return "out-for-delivery";
  }
  if (name.includes("pack") || name.includes("prepar") || name.includes("process") || name.includes("ready")) {
    return "packed";
  }
  if (name.includes("confirm") || name.includes("payment accepted")) {
    return "confirmed";
  }
  return fallback;
}

export function normalizeOrderStatus(
  rawStatus: OrderStatus,
  tracking: TrackingEvent[],
  paymentStatus: "paid" | "pending" = "pending",
): OrderStatus {
  if (tracking.length > 0) {
    return tracking[tracking.length - 1].status;
  }
  if (rawStatus === "delivered" && paymentStatus === "pending") {
    return "placed";
  }
  return rawStatus;
}

function isRecord(value: unknown): value is JsonRecord {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function string(value: unknown): string | null {
  return typeof value === "string" ? value : null;
}

function finiteNumber(value: unknown): number | null {
  return typeof value === "number" && Number.isFinite(value) ? value : null;
}

function parseAddress(value: unknown): Address | null {
  if (!isRecord(value)) return null;
  const id = string(value.id);
  const name = string(value.name);
  const line1 = string(value.line1);
  const city = string(value.city);
  const state = string(value.state);
  const pincode = string(value.pincode);
  if (!id || !name || !line1 || !city || !state || !pincode) return null;
  const type = value.type === "work" || value.type === "other" ? value.type : "home";
  return {
    id,
    label: string(value.label) ?? "Address",
    name,
    phone: string(value.phone) ?? "",
    line1,
    line2: string(value.line2) ?? undefined,
    city,
    state,
    pincode,
    type,
    isDefault: value.isDefault === true,
    deliveryInstructions: string(value.deliveryInstructions) ?? undefined,
  };
}

function parseItem(value: unknown): OrderItem | null {
  if (!isRecord(value)) return null;
  const id = string(value.id);
  const productId = string(value.productId);
  const variantId = string(value.variantId);
  const name = string(value.name);
  const quantity = finiteNumber(value.quantity);
  const price = finiteNumber(value.price);
  const mrp = finiteNumber(value.mrp);
  const lineTotal = finiteNumber(value.lineTotal);
  if (!id || !productId || !variantId || !name || quantity === null || price === null || mrp === null || lineTotal === null) {
    return null;
  }
  const rawSellerName = string(value.sellerName) ?? "";
  const sellerName = /^(mithran\s*agro|mithren\s*agro)$/i.test(rawSellerName.trim())
    ? "Agro"
    : rawSellerName;
  return {
    id,
    productId,
    variantId,
    name,
    image: string(value.image) ?? "",
    sellerName,
    packLabel: string(value.packLabel) ?? "Unit",
    quantity,
    price,
    mrp,
    lineTotal,
    farmListingId: string(value.farmListingId) ?? undefined,
    vendorId: string(value.vendorId) ?? undefined,
    farmId: string(value.farmId) ?? undefined,
    farmSlug: string(value.farmSlug) ?? undefined,
    farmName: string(value.farmName) ?? undefined,
  };
}

function parseSubOrder(value: unknown, parentOrderId: string): OrderSubOrder | null {
  if (!isRecord(value)) return null;
  const id = string(value.id);
  const vendorId = string(value.vendorId) ?? "store";
  const farmId = string(value.farmId) ?? "store";
  const farmName = string(value.farmName) ?? "Agro";
  const rawStatus = ORDER_STATUSES.includes(value.status as OrderStatus)
    ? (value.status as OrderStatus)
    : "placed";
  if (!id || !Array.isArray(value.items)) return null;
  const items = value.items.map(parseItem).filter((i): i is OrderItem => i !== null);
  const tracking = Array.isArray(value.tracking)
    ? value.tracking.map(parseTrackingEvent).filter((e): e is TrackingEvent => e !== null)
    : [];
  const status = normalizeOrderStatus(rawStatus, tracking);
  const subtotal = finiteNumber(value.subtotal) ?? items.reduce((s, i) => s + i.lineTotal, 0);
  const discount = finiteNumber(value.discount) ?? 0;
  const total = finiteNumber(value.total) ?? Math.max(0, subtotal - discount);
  return {
    id,
    parentOrderId: string(value.parentOrderId) ?? parentOrderId,
    vendorId,
    farmId,
    farmSlug: string(value.farmSlug) ?? undefined,
    farmName,
    status,
    items,
    subtotal,
    discount,
    total,
    tracking,
    deliveryEstimate: string(value.deliveryEstimate) ?? undefined,
  };
}

function parseTrackingEvent(value: unknown): TrackingEvent | null {
  if (!isRecord(value) || !ORDER_STATUSES.includes(value.status as OrderStatus)) return null;
  const id = string(value.id);
  const title = string(value.title);
  const rawDescription = string(value.description);
  const timestamp = string(value.timestamp);
  if (!id || !title || rawDescription === null || timestamp === null || typeof value.completed !== "boolean") return null;
  const description = /prestashop/i.test(rawDescription)
    ? "Order status updated."
    : rawDescription;
  return {
    id,
    status: normalizeTrackingStatus(title, value.status as OrderStatus),
    title,
    description,
    timestamp,
    completed: value.completed,
  };
}

function parseTotals(value: unknown): CartTotals | null {
  if (!isRecord(value)) return null;
  const keys: (keyof CartTotals)[] = [
    "subtotal",
    "mrpTotal",
    "savings",
    "deliveryFee",
    "handlingFee",
    "greenFee",
    "discount",
    "tax",
    "total",
  ];
  const totals = {} as CartTotals;
  for (const key of keys) {
    const amount = finiteNumber(value[key]);
    if (amount === null) return null;
    totals[key] = amount;
  }
  return totals;
}

export function parseCustomerOrder(value: unknown): Order | null {
  if (!isRecord(value)) return null;
  const id = string(value.id);
  const userId = string(value.userId);
  const status = value.status;
  const placedAt = string(value.placedAt);
  const scheduledSlot = string(value.scheduledSlot);
  const paymentMethod = string(value.paymentMethod);
  const paymentId = string(value.paymentId);
  const address = parseAddress(value.address);
  const totals = parseTotals(value.totals);
  if (
    !id ||
    !userId ||
    !ORDER_STATUSES.includes(status as OrderStatus) ||
    !placedAt ||
    !scheduledSlot ||
    !paymentMethod ||
    !paymentId ||
    !address ||
    !totals ||
    !Array.isArray(value.items) ||
    !Array.isArray(value.tracking) ||
    typeof value.canCancel !== "boolean" ||
    typeof value.canReturn !== "boolean"
  ) return null;

  const items = value.items.map(parseItem);
  const tracking = value.tracking.map(parseTrackingEvent);
  if (items.some((item) => item === null) || tracking.some((event) => event === null)) return null;

  const normalizedTracking = tracking as TrackingEvent[];
  const paymentStatus: "paid" | "pending" = value.paymentStatus === "paid" ? "paid" : "pending";
  const canonicalStatus = normalizeOrderStatus(status as OrderStatus, normalizedTracking, paymentStatus);

  const subOrders = Array.isArray(value.subOrders)
    ? value.subOrders
        .map((sub) => parseSubOrder(sub, id))
        .filter((sub): sub is OrderSubOrder => sub !== null)
    : undefined;

  const deliveryAssignment = parseDeliveryAssignment(value.deliveryAssignment);
  const deliveryBatches = Array.isArray(value.deliveryBatches)
    ? value.deliveryBatches
        .map(parseDeliveryBatch)
        .filter((batch): batch is OrderDeliveryBatch => batch !== null)
    : undefined;

  return {
    id,
    reference: string(value.reference) ?? undefined,
    userId,
    items: items as OrderItem[],
    status: canonicalStatus,
    placedAt,
    deliveredAt: canonicalStatus === "delivered" ? (string(value.deliveredAt) ?? undefined) : undefined,
    scheduledSlot,
    address,
    paymentMethod,
    paymentId,
    paymentStatus,
    totals,
    couponCode: string(value.couponCode) ?? undefined,
    invoiceNo: string(value.invoiceNo) ?? "Not issued",
    tracking: normalizedTracking,
    canCancel: value.canCancel,
    canReturn: value.canReturn,
    deliveryPartner: string(value.deliveryPartner) ?? undefined,
    ...(deliveryAssignment ? { deliveryAssignment } : {}),
    ...(deliveryBatches && deliveryBatches.length > 0 ? { deliveryBatches } : {}),
    ...(subOrders && subOrders.length > 0 ? { subOrders } : {}),
  };
}

function parseDeliveryAssignment(value: unknown): OrderDeliveryAssignment | null {
  if (!isRecord(value)) return null;
  const id = string(value.id);
  const orderId = string(value.orderId);
  const status = string(value.status);
  if (!id || !orderId || !status) return null;
  return {
    id,
    orderId,
    deliveryPartnerId: string(value.deliveryPartnerId),
    deliveryPartnerName: string(value.deliveryPartnerName) ?? "",
    deliveryPartnerPhone: string(value.deliveryPartnerPhone) ?? "",
    deliveryPartnerVehicle: string(value.deliveryPartnerVehicle) ?? "",
    deliveryPincode: string(value.deliveryPincode) ?? "",
    assignmentMode: string(value.assignmentMode) ?? "manual",
    status,
    assignedAt: string(value.assignedAt),
    updatedAt: string(value.updatedAt) ?? "",
  };
}

function parseWarehouseDispatch(value: unknown): OrderWarehouseDispatch | null {
  if (!isRecord(value)) return null;
  const id = string(value.id);
  const status = string(value.status);
  if (!id || !status) return null;
  return {
    id,
    originHub: string(value.originHub) ?? "Coimbatore Central Warehouse",
    isLocalCoimbatore: value.isLocalCoimbatore === true,
    destinationPincode: string(value.destinationPincode) ?? "",
    destinationArea: string(value.destinationArea) ?? "",
    status,
    transportCarrier: string(value.transportCarrier) ?? "",
    transportReference: string(value.transportReference) ?? "",
    dispatchedAt: string(value.dispatchedAt),
    arrivedAt: string(value.arrivedAt),
    handedOverAt: string(value.handedOverAt),
    notes: string(value.notes) ?? "",
  };
}

function parseDeliveryBatch(value: unknown): OrderDeliveryBatch | null {
  if (!isRecord(value)) return null;
  const id = string(value.id);
  const batchCode = string(value.batchCode);
  const category = string(value.category);
  const status = string(value.status);
  if (!id || !batchCode || !category || !status) return null;
  return {
    id,
    batchCode,
    category,
    originType: string(value.originType) ?? "",
    status,
    slaDeadlineAt: string(value.slaDeadlineAt),
    deliveredAt: string(value.deliveredAt),
    proofNote: string(value.proofNote) ?? "",
    itemCount: typeof value.itemCount === "number" && Number.isFinite(value.itemCount) ? value.itemCount : 0,
    warehouseDispatch: parseWarehouseDispatch(value.warehouseDispatch),
    updatedAt: string(value.updatedAt) ?? "",
  };
}

export function parseCustomerOrders(value: unknown): Order[] | null {
  if (!Array.isArray(value)) return null;
  const orders = value.map(parseCustomerOrder);
  return orders.some((order) => order === null) ? null : orders as Order[];
}
