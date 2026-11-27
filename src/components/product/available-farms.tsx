"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { BadgeCheck, MapPin, ShoppingBasket, Star, Store, Truck } from "lucide-react";
import type { FarmProductListing, Product, ProductVariant } from "@/types";
import { parseFarmListings, getPublishableListingsForProduct } from "@/lib/marketplace";
import { useCart } from "@/contexts/CartContext";
import { useToast } from "@/contexts/NotificationContext";
import { SmartImage } from "@/components/ui/smart-image";
import { calcDiscountPercent, formatPrice } from "@/utils/format";
import { cn } from "@/lib/utils";

/**
 * Available Farms section on the Product Details page.
 * Fetches approved multi-vendor farm listings for the current product so customers
 * can compare independent farm prices & stock and explicitly select which farm to buy from.
 */
export function AvailableFarms({
  product,
  variant,
  selectedListingId,
  onSelectListing,
}: {
  product: Product;
  variant: ProductVariant;
  selectedListingId?: string;
  onSelectListing?: (listing: FarmProductListing) => void;
}) {
  const cart = useCart();
  const { toast } = useToast();
  const [listings, setListings] = useState<FarmProductListing[]>([]);
  const [loading, setLoading] = useState(true);
  const [internalSelectedId, setInternalSelectedId] = useState<string>("");
  const selectedId = selectedListingId ?? internalSelectedId;

  const productId = product.prestaShop?.productId ?? product.id;

  useEffect(() => {
    let cancelled = false;
    const load = async () => {
      try {
        const res = await fetch(
          `/api/marketplace/listings?productId=${encodeURIComponent(productId)}`,
          { cache: "no-store" },
        );
        const payload: unknown = await res.json();
        if (!cancelled && typeof payload === "object" && payload !== null && "listings" in payload) {
          const parsed = getPublishableListingsForProduct(
            parseFarmListings((payload as { listings: unknown }).listings),
            productId,
          );
          setListings(parsed);
          if (parsed.length > 0) {
            setInternalSelectedId(parsed[0].id);
            onSelectListing?.(parsed[0]);
          }
        }
      } catch {
        if (!cancelled) setListings([]);
      } finally {
        if (!cancelled) setLoading(false);
      }
    };
    void load();
    return () => {
      cancelled = true;
    };
  }, [productId, onSelectListing]);

  if (loading || listings.length === 0) return null;

  const selectListing = (listing: FarmProductListing) => {
    setInternalSelectedId(listing.id);
    onSelectListing?.(listing);
  };

  const handleAddFromFarm = (listing: FarmProductListing) => {
    selectListing(listing);
    const res = cart.addItem(product.id, variant.id, listing.minOrderQuantity, {
      farmListingId: listing.id,
      vendorId: listing.vendorId,
      farmId: listing.farmId,
      farmSlug: listing.farmSlug,
      farmName: listing.farmName,
      listingPrice: listing.sellingPrice,
      listingMrp: listing.mrp,
      stockQuantity: listing.stockQuantity,
    });
    if (res.ok) {
      cart.openDrawer();
      toast({ title: res.message });
    } else {
      toast({ kind: "error", title: res.message });
    }
  };

  return (
    <section
      aria-label="Available farms"
      className="mt-6 rounded-2xl border border-forest-100 bg-white p-5 shadow-soft"
    >
      <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
        <div>
          <h2 className="flex items-center gap-2 text-base font-bold text-charcoal">
            <Store className="size-4 text-forest-700" aria-hidden />
            Available Farms ({listings.length})
          </h2>
          <p className="mt-0.5 text-xs text-graymute">
            Compare independent prices and live stock across approved farms supplying this product.
          </p>
        </div>
      </div>

      <ul className="space-y-3">
        {listings.map((listing) => {
          const isSelected = selectedId === listing.id;
          const disc = calcDiscountPercent(listing.mrp, listing.sellingPrice);
          const inStock = listing.stockQuantity >= listing.minOrderQuantity;
          return (
            <li
              key={listing.id}
              className={cn(
                "flex flex-col gap-3 rounded-2xl border p-4 transition sm:flex-row sm:items-center sm:justify-between",
                isSelected
                  ? "border-forest-500 bg-forest-50/40"
                  : "border-forest-100 bg-white hover:border-forest-200",
              )}
            >
              <div className="flex min-w-0 items-start gap-3">
                {listing.farmImage ? (
                  <SmartImage
                    src={listing.farmImage}
                    alt={listing.farmName}
                    emojiSeed={listing.farmName}
                    rounded="rounded-xl"
                    className="size-12 shrink-0"
                    sizes="48px"
                  />
                ) : (
                  <span className="flex size-12 shrink-0 items-center justify-center rounded-xl bg-forest-50 text-forest-700">
                    <Store className="size-5" aria-hidden />
                  </span>
                )}
                <div className="min-w-0">
                  <div className="flex flex-wrap items-center gap-1.5">
                    <button
                      type="button"
                      onClick={() => selectListing(listing)}
                      className="truncate text-sm font-bold text-charcoal hover:text-forest-800"
                    >
                      {listing.farmName}
                    </button>
                    {listing.isVerifiedFarm && (
                      <span className="inline-flex items-center gap-1 rounded-full bg-lime-soft px-2 py-0.5 text-[10px] font-bold text-lime-deep">
                        <BadgeCheck className="size-3" aria-hidden />
                        Verified Farm
                      </span>
                    )}
                    {listing.sellerRating > 0 && (
                      <span className="inline-flex items-center gap-0.5 text-xs font-semibold text-amber-600">
                        <Star className="size-3 fill-amber-400 text-amber-400" aria-hidden />
                        {listing.sellerRating.toFixed(1)}
                      </span>
                    )}
                  </div>
                  <div className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-graymute">
                    {listing.farmLocation && (
                      <span className="inline-flex items-center gap-1">
                        <MapPin className="size-3" aria-hidden />
                        {listing.farmLocation}
                      </span>
                    )}
                    <span>
                      {inStock
                        ? `${listing.stockQuantity} in stock`
                        : "Out of stock"}
                    </span>
                    {listing.deliveryEstimate && (
                      <span className="inline-flex items-center gap-1 text-forest-700">
                        <Truck className="size-3" aria-hidden />
                        {listing.deliveryEstimate}
                      </span>
                    )}
                  </div>
                </div>
              </div>

              <div className="flex flex-wrap items-center justify-between gap-3 sm:justify-end">
                <div className="text-left sm:text-right">
                  <div className="flex items-baseline gap-1.5 sm:justify-end">
                    <span className="text-base font-extrabold text-charcoal">
                      {formatPrice(listing.sellingPrice)}
                    </span>
                    {listing.mrp > listing.sellingPrice && (
                      <span className="text-xs text-graymute line-through">
                        {formatPrice(listing.mrp)}
                      </span>
                    )}
                  </div>
                  {disc > 0 && (
                    <span className="text-[11px] font-bold text-success">
                      {disc}% off
                    </span>
                  )}
                </div>

                <div className="flex items-center gap-2">
                  <Link
                    href={`/farms/${listing.farmSlug}`}
                    className="inline-flex h-9 items-center rounded-xl border border-forest-200 px-3 text-xs font-bold text-forest-800 transition hover:bg-forest-50"
                  >
                    View Farm
                  </Link>
                  <button
                    type="button"
                    disabled={!inStock || !listing.deliveryAvailable}
                    onClick={() => handleAddFromFarm(listing)}
                    className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-forest-900 px-3.5 text-xs font-bold text-white transition hover:bg-forest-800 disabled:cursor-not-allowed disabled:opacity-50"
                  >
                    <ShoppingBasket className="size-3.5" aria-hidden />
                    Add to Cart
                  </button>
                </div>
              </div>
            </li>
          );
        })}
      </ul>
    </section>
  );
}
