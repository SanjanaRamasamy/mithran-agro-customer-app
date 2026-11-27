"use client";

import React, { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from "react";
import type { AppliedCoupon, CartItem, CartLine, CartTotals, Product } from "@/types";
import { useCatalog } from "@/contexts/CatalogContext";
import { useAuth } from "@/contexts/AuthContext";
import { useToast } from "@/contexts/NotificationContext";
import { makeCartItemId } from "@/utils/product";
import { readStorage, removeStorage, writeStorage } from "@/utils/storage";
import { mergeCustomerCart, parseCustomerCart } from "@/utils/customer-sync";
import {
  calculateCartPricing,
  validateAndComputeCoupon,
  type PricableLine,
} from "@/lib/pricing";

const CART_KEY = "verdant.cart.v1";
const SAVED_KEY = "verdant.saved.v1";
const COUPON_KEY = "verdant.coupon.v1";

interface AddResult {
  ok: boolean;
  message: string;
}

export interface CartFarmSelection {
  farmListingId: string;
  vendorId: string;
  farmId: string;
  farmSlug?: string;
  farmName: string;
  listingPrice: number;
  listingMrp: number;
  stockQuantity?: number;
}

interface CartContextValue {
  items: CartItem[];
  savedForLater: CartItem[];
  lines: CartLine[];
  savedLines: CartLine[];
  totals: CartTotals;
  coupon: AppliedCoupon | null;
  itemCount: number;
  isDrawerOpen: boolean;
  setDrawerOpen: (open: boolean) => void;
  openDrawer: () => void;
  closeDrawer: () => void;
  addItem: (
    productId: string,
    variantId: string,
    quantity?: number,
    farmSelection?: CartFarmSelection,
  ) => AddResult;
  updateQuantity: (id: string, quantity: number) => void;
  removeItem: (id: string) => void;
  clearCart: () => void;
  saveForLater: (id: string) => void;
  moveToCart: (id: string) => void;
  removeSaved: (id: string) => void;
  applyCoupon: (code: string) => AddResult;
  removeCoupon: () => void;
}

const CartContext = createContext<CartContextValue | null>(null);

function resolveLines(
  items: CartItem[],
  productsById: Record<string, Product>
): CartLine[] {
  return items.flatMap((item) => {
    const product = productsById[item.productId];
    if (!product) return [];
    const variant = product.variants.find((v) => v.id === item.variantId) ??
      (item.variantId === `prestashop-${item.productId}` && product.variants.length === 1
        ? product.variants[0]
        : undefined);
    if (!variant) return [];
    const effectivePrice = item.listingPrice ?? variant.price;
    const effectiveMrp = Math.max(effectivePrice, item.listingMrp ?? variant.mrp);
    const effectiveVariant =
      effectivePrice !== variant.price || effectiveMrp !== variant.mrp
        ? { ...variant, price: effectivePrice, mrp: effectiveMrp }
        : variant;
    return [{ ...item, product, variant: effectiveVariant, lineTotal: effectivePrice * item.quantity }];
  });
}

function toPricableLines(lines: CartLine[]): PricableLine[] {
  return lines.map((l) => ({
    productId: l.productId,
    variantId: l.variantId,
    quantity: l.quantity,
    unitPrice: l.variant.price,
    mrp: l.variant.mrp,
    farmListingId: l.farmListingId,
    farmId: l.farmId,
    vendorId: l.vendorId,
    categorySlugs: l.product.prestaShop?.categorySlugs ?? (l.product.categoryId ? [l.product.categoryId] : undefined),
  }));
}

export function CartProvider({ children }: { children: React.ReactNode }) {
  const { products } = useCatalog();
  const { user, isLoading: authLoading } = useAuth();
  const { toast } = useToast();
  const productsById = useMemo(
    () => Object.fromEntries(products.map((product) => [product.id, product])),
    [products]
  );
  const [items, setItems] = useState<CartItem[]>([]);
  const [savedForLater, setSavedForLater] = useState<CartItem[]>([]);
  const [couponCode, setCouponCode] = useState<string | null>(null);
  const [isDrawerOpen, setDrawerOpen] = useState(false);
  const [storageOwner, setStorageOwner] = useState<string | null | undefined>(undefined);
  const persistenceQueue = useRef<Promise<void>>(Promise.resolve());
  const currentUserId = useRef<string | null>(user?.id ?? null);
  const hasCurrentStorage = storageOwner === (user?.id ?? null);
  const visibleItems = hasCurrentStorage ? items : [];
  const visibleSavedForLater = hasCurrentStorage ? savedForLater : [];

  useEffect(() => {
    currentUserId.current = user?.id ?? null;
  }, [user?.id]);

  useEffect(() => {
    if (authLoading) return;
    let cancelled = false;
    const customerId = user?.id ?? null;
    setStorageOwner(undefined);

    if (!customerId) {
      setItems(readStorage<CartItem[]>(CART_KEY, []));
      setSavedForLater(readStorage<CartItem[]>(SAVED_KEY, []));
      setCouponCode(readStorage<string | null>(COUPON_KEY, null));
      setStorageOwner(null);
      return () => {
        cancelled = true;
      };
    }

    setCouponCode(readStorage<string | null>(COUPON_KEY, null));
    const loadCustomerCart = async () => {
      try {
        const response = await fetch("/api/customer/cart", { cache: "no-store" });
        const payload: unknown = await response.json();
        if (
          !response.ok ||
          typeof payload !== "object" ||
          payload === null ||
          !("items" in payload)
        ) {
          throw new Error("Unable to load your saved basket.");
        }
        const remoteItems = parseCustomerCart(payload.items);
        if (!remoteItems) throw new Error("Your saved basket could not be read.");

        const guestRaw: unknown = readStorage<unknown>(CART_KEY, []);
        const guestItems = parseCustomerCart(guestRaw);
        let nextItems = remoteItems;
        if (guestItems && guestItems.length > 0) {
          const merged = mergeCustomerCart(remoteItems, guestItems);
          const saveResponse = await fetch("/api/customer/cart", {
            method: "PUT",
            headers: { "Content-Type": "application/json" },
            cache: "no-store",
            body: JSON.stringify({ items: merged }),
          });
          const savePayload: unknown = await saveResponse.json();
          const savedItems =
            typeof savePayload === "object" &&
            savePayload !== null &&
            "items" in savePayload
              ? parseCustomerCart(savePayload.items)
              : null;
          if (!saveResponse.ok || !savedItems) {
            toast({
              kind: "error",
              title: "Your guest basket could not be merged. It remains saved in this browser.",
            });
          } else {
            nextItems = savedItems;
            removeStorage(CART_KEY);
          }
        } else if (guestRaw !== null && guestItems === null) {
          toast({
            kind: "error",
            title: "Some guest basket items could not be synced. They remain saved in this browser.",
          });
        }

        if (!cancelled) {
          setItems(nextItems);
          setSavedForLater(readStorage<CartItem[]>(SAVED_KEY, []));
          setStorageOwner(customerId);
        }
      } catch {
        if (!cancelled) {
          toast({
            kind: "error",
            title: "Your saved basket could not be loaded from your account.",
          });
        }
      }
    };
    void loadCustomerCart();
    return () => {
      cancelled = true;
    };
  }, [authLoading, user?.id, toast]);

  useEffect(() => {
    if (storageOwner === null && !user) writeStorage(CART_KEY, items);
    if (storageOwner && storageOwner === user?.id) {
      const ownerId = storageOwner;
      const snapshot = JSON.stringify({ items });
      persistenceQueue.current = persistenceQueue.current
        .catch(() => undefined)
        .then(async () => {
          if (currentUserId.current !== ownerId) return;
          const response = await fetch("/api/customer/cart", {
            method: "PUT",
            headers: { "Content-Type": "application/json" },
            cache: "no-store",
            body: snapshot,
          });
          if (!response.ok) throw new Error("Basket synchronization failed.");
        })
        .catch(() => {
          if (currentUserId.current === ownerId) {
            toast({
              kind: "error",
              title: "Your basket changes could not be synced to your account.",
            });
          }
        });
    }
  }, [items, storageOwner, user?.id, toast]);
  useEffect(() => {
    if (storageOwner === null && !user) writeStorage(SAVED_KEY, savedForLater);
  }, [savedForLater, storageOwner, user]);
  useEffect(() => {
    if (storageOwner !== undefined) writeStorage(COUPON_KEY, couponCode);
  }, [couponCode, storageOwner]);

  const lines = useMemo(() => resolveLines(visibleItems, productsById), [visibleItems, productsById]);
  const savedLines = useMemo(() => resolveLines(visibleSavedForLater, productsById), [visibleSavedForLater, productsById]);
  const pricableLines = useMemo(() => toPricableLines(lines), [lines]);

  const coupon = useMemo<AppliedCoupon | null>(() => {
    if (!couponCode || pricableLines.length === 0) return null;
    const result = validateAndComputeCoupon(couponCode, pricableLines);
    return result.ok && result.coupon ? result.coupon : null;
  }, [couponCode, pricableLines]);

  const totals = useMemo(
    () => calculateCartPricing(pricableLines, coupon).totals,
    [pricableLines, coupon],
  );

  const openDrawer = useCallback(() => setDrawerOpen(true), []);
  const closeDrawer = useCallback(() => setDrawerOpen(false), []);

  const addItem = useCallback(
    (
      productId: string,
      variantId: string,
      quantity = 1,
      farmSelection?: CartFarmSelection,
    ): AddResult => {
      if (!hasCurrentStorage) {
        return { ok: false, message: "Your saved basket is still loading." };
      }
      const product = productsById[productId];
      const variant = product?.variants.find((v) => v.id === variantId);
      if (!product || !variant) return { ok: false, message: "Product unavailable" };
      if (!product.prestaShop?.active || !product.prestaShop.availableForOrder) {
        return { ok: false, message: `${product.name} is unavailable for order` };
      }
      if (!variant.inStock) return { ok: false, message: `${product.name} is out of stock` };

      const baseId = makeCartItemId(productId, variantId);
      const id = farmSelection ? `${baseId}:${farmSelection.farmListingId}` : baseId;
      const existing = visibleItems.find((item) =>
        farmSelection
          ? item.id === id
          : item.productId === productId &&
            !item.farmListingId &&
            (item.variantId === variantId || item.variantId === `prestashop-${productId}`)
      );
      const requestedQuantity = Math.max(product.prestaShop.minimumQuantity, quantity);
      const nextQuantity = requestedQuantity + (existing?.quantity ?? 0);
      const maxAvailable = farmSelection?.stockQuantity ?? product.prestaShop.quantity;
      if (nextQuantity > maxAvailable) {
        return { ok: false, message: `Only ${maxAvailable} ${product.prestaShop.unit || "units"} available` };
      }

      setItems((prev) => {
        if (existing) {
          return prev.map((i) =>
            i.id === existing.id
              ? { ...i, id, variantId, quantity: nextQuantity }
              : i
          );
        }
        return [
          ...prev,
          {
            id,
            productId,
            variantId,
            quantity: requestedQuantity,
            addedAt: new Date().toISOString(),
            ...(farmSelection
              ? {
                  farmListingId: farmSelection.farmListingId,
                  vendorId: farmSelection.vendorId,
                  farmId: farmSelection.farmId,
                  farmSlug: farmSelection.farmSlug,
                  farmName: farmSelection.farmName,
                  listingPrice: farmSelection.listingPrice,
                  listingMrp: farmSelection.listingMrp,
                }
              : {}),
          },
        ];
      });
      return {
        ok: true,
        message: farmSelection
          ? `${product.name} from ${farmSelection.farmName} added to basket`
          : `${product.name} added to basket`,
      };
    },
    [hasCurrentStorage, visibleItems, productsById]
  );

  const updateQuantity = useCallback((id: string, quantity: number) => {
    if (!hasCurrentStorage) return;
    if (quantity <= 0) {
      setItems((prev) => prev.filter((i) => i.id !== id));
      return;
    }
    const item = visibleItems.find((candidate) => candidate.id === id);
    const product = item ? productsById[item.productId] : undefined;
    const variant = product?.variants.find((candidate) => candidate.id === item?.variantId) ??
      (item?.variantId === `prestashop-${item?.productId}` && product?.variants.length === 1
        ? product.variants[0]
        : undefined);
    if (!item || !product || !variant) return;
    const minimum = product.prestaShop?.minimumQuantity ?? 1;
    const maximum = variant.stockCount ?? 10;
    if (maximum < minimum) return;
    setItems((prev) => prev.map((candidate) =>
      candidate.id === id ? { ...candidate, quantity: Math.max(minimum, Math.min(maximum, quantity)) } : candidate
    ));
  }, [hasCurrentStorage, visibleItems, productsById]);

  const removeItem = useCallback((id: string) => {
    if (!hasCurrentStorage) return;
    setItems((prev) => prev.filter((i) => i.id !== id));
  }, [hasCurrentStorage]);

  const clearCart = useCallback(() => {
    if (!hasCurrentStorage) return;
    setItems([]);
    setCouponCode(null);
  }, [hasCurrentStorage]);

  const saveForLater = useCallback((id: string) => {
    if (!hasCurrentStorage) return;
    setItems((prev) => {
      const item = prev.find((i) => i.id === id);
      if (item) setSavedForLater((s) => (s.some((x) => x.id === id) ? s : [...s, item]));
      return prev.filter((i) => i.id !== id);
    });
  }, [hasCurrentStorage]);

  const moveToCart = useCallback((id: string) => {
    if (!hasCurrentStorage) return;
    const item = visibleSavedForLater.find((candidate) => candidate.id === id);
    const product = item ? productsById[item.productId] : undefined;
    const variant = item && (
      product?.variants.find((candidate) => candidate.id === item.variantId) ??
      (item.variantId === `prestashop-${item.productId}` && product?.variants.length === 1
        ? product.variants[0]
        : undefined)
    );
    if (!item || !product || !variant?.inStock || !product.prestaShop?.availableForOrder) return;

    const minimum = product.prestaShop.minimumQuantity;
    const quantity = Math.max(minimum, item.quantity);
    const existing = visibleItems.find((candidate) => candidate.id === id);
    const nextQuantity = quantity + (existing?.quantity ?? 0);
    if (nextQuantity > product.prestaShop.quantity) return;

    setItems((current) => existing
      ? current.map((candidate) => candidate.id === id ? { ...candidate, quantity: nextQuantity } : candidate)
      : [...current, { ...item, quantity }]
    );
    setSavedForLater((current) => current.filter((candidate) => candidate.id !== id));
  }, [hasCurrentStorage, visibleItems, productsById, visibleSavedForLater]);

  const removeSaved = useCallback((id: string) => {
    if (!hasCurrentStorage) return;
    setSavedForLater((prev) => prev.filter((i) => i.id !== id));
  }, [hasCurrentStorage]);

  const applyCoupon = useCallback(
    (code: string): AddResult => {
      const result = validateAndComputeCoupon(code, pricableLines);
      if (!result.ok || !result.coupon) {
        return { ok: false, message: result.message };
      }
      setCouponCode(result.coupon.code);
      return { ok: true, message: result.message };
    },
    [pricableLines]
  );

  const removeCoupon = useCallback(() => setCouponCode(null), []);

  const itemCount = useMemo(() => lines.reduce((sum, line) => sum + line.quantity, 0), [lines]);

  const value = useMemo<CartContextValue>(
    () => ({
      items: visibleItems,
      savedForLater: visibleSavedForLater,
      lines,
      savedLines,
      totals,
      coupon,
      itemCount,
      isDrawerOpen,
      setDrawerOpen,
      openDrawer,
      closeDrawer,
      addItem,
      updateQuantity,
      removeItem,
      clearCart,
      saveForLater,
      moveToCart,
      removeSaved,
      applyCoupon,
      removeCoupon,
    }),
    [
      visibleItems,
      visibleSavedForLater,
      lines,
      savedLines,
      totals,
      coupon,
      itemCount,
      isDrawerOpen,
      openDrawer,
      closeDrawer,
      addItem,
      updateQuantity,
      removeItem,
      clearCart,
      saveForLater,
      moveToCart,
      removeSaved,
      applyCoupon,
      removeCoupon,
    ]
  );

  return <CartContext.Provider value={value}>{children}</CartContext.Provider>;
}

export function useCart(): CartContextValue {
  const ctx = useContext(CartContext);
  if (!ctx) throw new Error("useCart must be used inside <CartProvider>");
  return ctx;
}
