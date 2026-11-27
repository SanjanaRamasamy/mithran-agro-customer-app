import { callPrestaShopApp } from "@/lib/prestashop-app-api";
import { parseFarmListings } from "@/lib/marketplace";

export async function GET(request: Request) {
  const { searchParams } = new URL(request.url);
  const productId = searchParams.get("productId")?.trim() || undefined;
  const farmId = searchParams.get("farmId")?.trim() || undefined;

  try {
    const payload = await callPrestaShopApp<{ listings?: unknown }>("marketplace:listings", {
      ...(productId ? { productId } : {}),
      ...(farmId ? { farmId } : {}),
    });
    const listings = parseFarmListings(payload?.listings);
    return Response.json(
      { success: true, listings },
      { headers: { "Cache-Control": "public, max-age=30, stale-while-revalidate=60" } },
    );
  } catch {
    // Never fabricate farm listings when the v1.4.0 backend endpoint is unavailable.
    return Response.json(
      { success: true, listings: [] },
      { headers: { "Cache-Control": "no-store" } },
    );
  }
}
