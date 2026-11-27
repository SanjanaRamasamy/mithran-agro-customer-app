"use client";

import Link from "next/link";
import { ArrowRight, BadgeCheck, MapPin, Sprout } from "lucide-react";
import { useCatalog } from "@/contexts/CatalogContext";
import { SmartImage } from "@/components/ui/smart-image";

/**
 * Shop by Farm — displays approved farms from the backend directory
 * with image, name, location, verification badge, product count, and View Farm link.
 */
export function ShopByFarm() {
  const { farms, farmsStatus } = useCatalog();

  if (farmsStatus !== "ready" || farms.length === 0) {
    return null;
  }

  return (
    <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
      {farms.slice(0, 6).map((farm) => (
        <article
          key={farm.id}
          className="group flex flex-col overflow-hidden rounded-2xl border border-forest-100 bg-white shadow-soft transition hover:-translate-y-0.5 hover:shadow-lift"
        >
          <div className="relative aspect-[16/9] w-full bg-forest-50">
            {farm.coverUrl || farm.logoUrl ? (
              <SmartImage
                src={farm.coverUrl || farm.logoUrl}
                alt={farm.name}
                emojiSeed={farm.name}
                rounded="rounded-none"
                className="absolute inset-0 h-full w-full"
                sizes="(max-width: 768px) 100vw, 33vw"
              />
            ) : (
              <div className="flex h-full w-full items-center justify-center text-forest-700">
                <Sprout className="size-10 opacity-60" aria-hidden />
              </div>
            )}
            {farm.isVerified && (
              <span className="absolute left-3 top-3 inline-flex items-center gap-1 rounded-full bg-white/95 px-2.5 py-1 text-[11px] font-bold text-forest-800 shadow-xs">
                <BadgeCheck className="size-3.5 text-forest-700" aria-hidden />
                Verified Farm
              </span>
            )}
          </div>

          <div className="flex flex-1 flex-col p-4">
            <h3 className="text-base font-extrabold text-charcoal group-hover:text-forest-800">
              {farm.name}
            </h3>
            {farm.location && (
              <p className="mt-1 flex items-center gap-1 text-xs text-graymute">
                <MapPin className="size-3.5 shrink-0 text-forest-700" aria-hidden />
                <span className="truncate">{farm.location}</span>
              </p>
            )}
            {farm.shortDescription && (
              <p className="mt-2 line-clamp-2 text-xs leading-relaxed text-graymute">
                {farm.shortDescription}
              </p>
            )}
            <div className="mt-auto flex items-center justify-between pt-4">
              <span className="text-xs font-semibold text-forest-800">
                {farm.productIds.length}{" "}
                {farm.productIds.length === 1 ? "product" : "products"}
              </span>
              <Link
                href={`/farms/${farm.slug}`}
                className="inline-flex items-center gap-1 text-xs font-bold text-forest-800 transition hover:text-forest-950"
              >
                View Farm
                <ArrowRight className="size-3.5" aria-hidden />
              </Link>
            </div>
          </div>
        </article>
      ))}
    </div>
  );
}
