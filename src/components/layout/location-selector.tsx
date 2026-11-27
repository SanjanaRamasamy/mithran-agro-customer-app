"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { Check, ChevronDown, MapPin, Plus, Truck } from "lucide-react";
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover";
import { useAuth } from "@/contexts/AuthContext";
import { readStorage, writeStorage } from "@/utils/storage";
import { useHydrated } from "@/hooks/useHydrated";
import { cn } from "@/lib/utils";

const GUEST_LOCATIONS = [
  { id: "chennai", label: "Chennai, Tamil Nadu", pincode: "600001" },
  { id: "bengaluru", label: "Bengaluru, Karnataka", pincode: "560102" },
  { id: "coimbatore", label: "Coimbatore, Tamil Nadu", pincode: "641001" },
  { id: "madurai", label: "Madurai, Tamil Nadu", pincode: "625001" },
  { id: "hyderabad", label: "Hyderabad, Telangana", pincode: "500001" },
  { id: "kochi", label: "Kochi, Kerala", pincode: "682001" },
];

/**
 * Reference-aligned header delivery-location selector:
 * - Signed-in customers see and switch among their saved delivery addresses.
 * - Guests see "Select your location" until they choose or enter a city/locality.
 */
export function LocationSelector({ className }: { className?: string }) {
  const hydrated = useHydrated();
  const { user, isAuthenticated, addresses } = useAuth();
  const [selectedAddressId, setSelectedAddressId] = useState<string>("");
  const [guestLocationLabel, setGuestLocationLabel] = useState<string>("");
  const [customLocation, setCustomLocation] = useState<string>("");
  const [open, setOpen] = useState(false);

  const addressStorageKey = user ? `mithran.selectedAddress.${user.id}` : "";

  useEffect(() => {
    if (!hydrated) return;
    if (isAuthenticated && user) {
      const savedId = readStorage<string>(addressStorageKey, "");
      const match = addresses.find((a) => a.id === savedId);
      if (match) {
        setSelectedAddressId(match.id);
      } else {
        const fallback = addresses.find((a) => a.isDefault) ?? addresses[0];
        setSelectedAddressId(fallback?.id ?? "");
      }
    } else {
      const stored = readStorage<string>("agro.location.label", "");
      if (stored) setGuestLocationLabel(stored);
    }
  }, [hydrated, isAuthenticated, user, addresses, addressStorageKey]);

  const activeAddress =
    isAuthenticated && addresses.length > 0
      ? addresses.find((a) => a.id === selectedAddressId) ??
        addresses.find((a) => a.isDefault) ??
        addresses[0]
      : null;

  const triggerLabel = isAuthenticated
    ? activeAddress
      ? `${activeAddress.city}, ${activeAddress.state}`
      : "Select your location"
    : guestLocationLabel || "Select your location";

  const selectSavedAddress = (addressId: string) => {
    setSelectedAddressId(addressId);
    if (addressStorageKey) writeStorage(addressStorageKey, addressId);
    setOpen(false);
  };

  const selectGuestLocation = (label: string) => {
    const clean = label.trim();
    if (!clean) return;
    setGuestLocationLabel(clean);
    writeStorage("agro.location.label", clean);
    setCustomLocation("");
    setOpen(false);
  };

  return (
    <Popover open={open} onOpenChange={setOpen}>
      <PopoverTrigger
        className={cn(
          "group inline-flex max-w-full items-center gap-1.5 rounded-full border border-forest-100 bg-white/85 px-3 py-1 text-left text-xs shadow-2xs transition hover:border-forest-300 hover:bg-forest-50/70",
          className,
        )}
        aria-label="Choose delivery location"
      >
        <Truck className="size-3.5 shrink-0 text-forest-700" aria-hidden />
        <span className="hidden text-[11px] font-medium text-graymute sm:inline">Delivering to</span>
        <span className="max-w-[130px] truncate font-bold text-forest-950 sm:max-w-[180px]">
          {triggerLabel}
        </span>
        <ChevronDown className="size-3 shrink-0 text-graymute transition group-hover:text-forest-800" aria-hidden />
      </PopoverTrigger>

      <PopoverContent align="start" sideOffset={8} className="glass-strong w-80 rounded-2xl p-2">
        {isAuthenticated ? (
          <div>
            <div className="flex items-center justify-between px-3 pb-2 pt-1.5">
              <p className="text-xs font-bold uppercase tracking-widest text-graymute">
                Saved addresses ({addresses.length})
              </p>
              <Link
                href="/account?tab=addresses"
                onClick={() => setOpen(false)}
                className="text-xs font-semibold text-forest-700 hover:text-forest-900"
              >
                Manage
              </Link>
            </div>

            {addresses.length === 0 ? (
              <div className="px-3 py-4 text-center">
                <p className="text-xs text-graymute">You have no saved delivery addresses yet.</p>
                <Link
                  href="/account?tab=addresses"
                  onClick={() => setOpen(false)}
                  className="mt-3 inline-flex h-9 items-center gap-1.5 rounded-xl bg-forest-900 px-4 text-xs font-bold text-white transition hover:bg-forest-800"
                >
                  <Plus className="size-3.5" aria-hidden />
                  Add delivery address
                </Link>
              </div>
            ) : (
              <>
                <ul className="max-h-64 space-y-1 overflow-y-auto" role="listbox" aria-label="Saved delivery addresses">
                  {addresses.map((addr) => {
                    const isSelected = activeAddress?.id === addr.id;
                    return (
                      <li key={addr.id}>
                        <button
                          type="button"
                          role="option"
                          aria-selected={isSelected}
                          onClick={() => selectSavedAddress(addr.id)}
                          className={cn(
                            "flex w-full items-start justify-between gap-2 rounded-xl px-3 py-2.5 text-left transition",
                            isSelected ? "bg-forest-50 text-forest-900" : "hover:bg-soft",
                          )}
                        >
                          <span className="min-w-0 flex-1">
                            <span className="flex items-center gap-1.5 text-sm font-semibold text-charcoal">
                              {addr.label}
                              {addr.isDefault && (
                                <span className="rounded-full bg-lime-soft px-2 py-0.5 text-[10px] font-bold text-lime-deep">
                                  Default
                                </span>
                              )}
                            </span>
                            <span className="mt-0.5 block truncate text-xs text-graymute">
                              {addr.line1}, {addr.city} — {addr.pincode}
                            </span>
                          </span>
                          {isSelected && <Check className="mt-1 size-4 shrink-0 text-forest-700" aria-hidden />}
                        </button>
                      </li>
                    );
                  })}
                </ul>
                <div className="mt-1.5 border-t border-forest-50 pt-1.5">
                  <Link
                    href="/account?tab=addresses"
                    onClick={() => setOpen(false)}
                    className="flex w-full items-center gap-2 rounded-xl px-3 py-2 text-xs font-bold text-forest-800 transition hover:bg-forest-50"
                  >
                    <Plus className="size-3.5" aria-hidden />
                    Add new address
                  </Link>
                </div>
              </>
            )}
          </div>
        ) : (
          <div>
            <p className="px-3 pb-2 pt-1.5 text-xs font-bold uppercase tracking-widest text-graymute">
              Select delivery location
            </p>
            <form
              onSubmit={(e) => {
                e.preventDefault();
                selectGuestLocation(customLocation);
              }}
              className="mb-2 flex gap-1.5 px-2"
            >
              <input
                type="text"
                value={customLocation}
                onChange={(e) => setCustomLocation(e.target.value)}
                placeholder="Enter city or locality..."
                aria-label="Enter delivery city or locality"
                className="h-9 flex-1 rounded-xl border border-forest-100 bg-white px-3 text-xs text-charcoal outline-none focus:border-forest-400"
              />
              <button
                type="submit"
                className="h-9 rounded-xl bg-forest-900 px-3 text-xs font-bold text-white transition hover:bg-forest-800"
              >
                Save
              </button>
            </form>
            <ul className="max-h-56 space-y-0.5 overflow-y-auto" role="listbox" aria-label="Delivery areas">
              {GUEST_LOCATIONS.map((loc) => (
                <li key={loc.id}>
                  <button
                    type="button"
                    role="option"
                    aria-selected={loc.label === guestLocationLabel}
                    onClick={() => selectGuestLocation(loc.label)}
                    className={cn(
                      "flex w-full items-center justify-between gap-2 rounded-xl px-3 py-2 text-left transition",
                      loc.label === guestLocationLabel ? "bg-forest-50 text-forest-900" : "hover:bg-soft",
                    )}
                  >
                    <span className="flex min-w-0 items-center gap-2">
                      <MapPin className="size-3.5 shrink-0 text-forest-700" aria-hidden />
                      <span className="min-w-0">
                        <span className="block truncate text-sm font-semibold text-charcoal">{loc.label}</span>
                        <span className="block text-[11px] text-graymute">PIN {loc.pincode}</span>
                      </span>
                    </span>
                    {loc.label === guestLocationLabel && (
                      <Check className="size-4 shrink-0 text-forest-700" aria-hidden />
                    )}
                  </button>
                </li>
              ))}
            </ul>
            <p className="mt-1.5 border-t border-forest-50 px-3 pb-1 pt-2 text-[11px] leading-relaxed text-graymute">
              <Link href="/login" onClick={() => setOpen(false)} className="font-bold text-forest-800 hover:underline">
                Sign in
              </Link>{" "}
              to select from your saved delivery addresses.
            </p>
          </div>
        )}
      </PopoverContent>
    </Popover>
  );
}
