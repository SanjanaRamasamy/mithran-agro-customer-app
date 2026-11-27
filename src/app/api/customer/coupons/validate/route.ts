import {
  callPrestaShopApp,
  CustomerApiError,
  customerApiErrorResponse,
  hasSameOrigin,
  readJsonBody,
} from "@/lib/prestashop-app-api";
import { validateAndComputeCoupon, type PricableLine } from "@/lib/pricing";

function parseLines(raw: unknown): PricableLine[] {
  if (!Array.isArray(raw)) return [];
  return raw
    .map((entry): PricableLine | null => {
      if (typeof entry !== "object" || entry === null) return null;
      const r = entry as Record<string, unknown>;
      const productId = typeof r.productId === "string" ? r.productId : "";
      const variantId = typeof r.variantId === "string" ? r.variantId : "";
      const quantity = Number(r.quantity);
      const unitPrice = Number(r.unitPrice);
      const mrp = Number(r.mrp ?? unitPrice);
      if (!productId || !Number.isFinite(quantity) || quantity <= 0 || !Number.isFinite(unitPrice) || unitPrice < 0) {
        return null;
      }
      return {
        productId,
        variantId,
        quantity: Math.floor(quantity),
        unitPrice,
        mrp: Number.isFinite(mrp) ? mrp : unitPrice,
        farmListingId: typeof r.farmListingId === "string" ? r.farmListingId : undefined,
        farmId: typeof r.farmId === "string" ? r.farmId : undefined,
        vendorId: typeof r.vendorId === "string" ? r.vendorId : undefined,
        categorySlugs: Array.isArray(r.categorySlugs)
          ? r.categorySlugs.filter((s): s is string => typeof s === "string")
          : undefined,
      };
    })
    .filter((item): item is PricableLine => item !== null);
}

export async function POST(request: Request) {
  if (!hasSameOrigin(request)) {
    return Response.json({ success: false, message: "Request could not be verified." }, { status: 403 });
  }
  try {
    const body = await readJsonBody(request);
    const code = typeof body.code === "string" ? body.code.trim().toUpperCase() : "";
    const lines = parseLines(body.items);
    if (!code) {
      throw new CustomerApiError("invalid_input");
    }

    // Prefer PrestaShop v1.4.0 backend validation when available.
    try {
      const upstream = await callPrestaShopApp<{
        ok: boolean;
        message: string;
        coupon?: unknown;
      }>("coupons:validate", { code, items: lines });
      if (upstream && typeof upstream.ok === "boolean") {
        return Response.json(upstream, {
          status: upstream.ok ? 200 : 400,
          headers: { "Cache-Control": "private, no-store" },
        });
      }
    } catch {
      // Fallback to centralized server-side pricing rules until PrestaShop v1.4.0 is uploaded.
    }

    const result = validateAndComputeCoupon(code, lines);
    return Response.json(result, {
      status: result.ok ? 200 : 400,
      headers: { "Cache-Control": "private, no-store" },
    });
  } catch (error) {
    return customerApiErrorResponse(error);
  }
}
