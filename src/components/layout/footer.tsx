"use client";

import Link from "next/link";
import { Leaf, Recycle, ShieldCheck, Truck } from "lucide-react";
import { SITE } from "@/config/site";
import { AgroBrandMark } from "@/components/ui/brand-mark";
import { useHydrated } from "@/hooks/useHydrated";

const BADGES = [
  { icon: Leaf, label: "100% Organic" },
  { icon: Truck, label: "Farm-Direct" },
  { icon: Recycle, label: "Zero-Waste Packs" },
  { icon: ShieldCheck, label: "Verified Farms" },
];

const MARKETPLACE_FOOTER_COLUMNS: {
  title: string;
  links: { label: string; href: string }[];
  isPromiseGroup?: boolean;
}[] = [
  {
    title: "Shop",
    links: [
      { label: "All Products", href: "/products" },
      { label: "Fresh Fruits", href: "/category/fruits" },
      { label: "Fresh Vegetables", href: "/category/vegetables" },
      { label: "Organic Fertilizers", href: "/category/organic-fertilizers" },
    ],
  },
  {
    title: "More Categories",
    links: [
      { label: "Organic Groceries", href: "/category/organic-grocery" },
      { label: "Women's Apparels", href: "/category/women" },
      { label: "Combo Offers", href: "/search?onsale=1" },
      { label: "Our Farms", href: "/farms" },
    ],
  },
  {
    title: "Customer Support",
    links: [
      { label: "Contact Us", href: "/contact" },
      { label: "FAQs", href: "/contact#faqs" },
      { label: "Help & Support", href: "/account/support" },
      { label: "My Orders", href: "/orders" },
      { label: "Order Tracking", href: "/orders" },
    ],
  },
  {
    title: "Policies",
    links: [
      { label: "Privacy Policy", href: "/privacy-policy" },
      { label: "Terms & Conditions", href: "/terms-and-conditions" },
      { label: "Cancellation & Refund", href: "/cancellation-refund-policy" },
      { label: "Return Policy", href: "/return-policy" },
      { label: "Shipping Policy", href: "/shipping-policy" },
    ],
  },
  {
    title: "Grow With Us",
    links: [
      { label: "About Agro", href: "/about" },
      { label: "Become a Vendor", href: "/contact?topic=vendor" },
      { label: "Register Your Farm", href: "/farms" },
      { label: "Agent Opportunities", href: "/about#grow" },
      { label: "Investor Opportunities", href: "/about#grow" },
    ],
  },
];

export function Footer() {
  const hydrated = useHydrated();
  const year = hydrated ? new Date().getFullYear() : "";

  return (
    <footer className="mt-auto border-t border-forest-100/70 bg-white/85 backdrop-blur-md">
      <div className="mx-auto max-w-7xl px-4 py-12 lg:px-6">
        <div className="grid grid-cols-2 gap-8 md:grid-cols-3 lg:grid-cols-[1.35fr_repeat(5,minmax(0,1fr))]">
          {/* Brand / About column */}
          <div className="col-span-2 md:col-span-3 lg:col-span-1">
            <Link href="/" className="inline-flex items-center" aria-label={`${SITE.name} home`}>
              <AgroBrandMark />
            </Link>
            <p className="mt-3 max-w-xs text-xs leading-relaxed text-graymute">{SITE.tagline}</p>
            <div className="mt-4 flex flex-wrap gap-1.5">
              {BADGES.map(({ icon: Icon, label }) => (
                <span
                  key={label}
                  className="inline-flex items-center gap-1 rounded-full border border-forest-100 bg-forest-50/60 px-2.5 py-1 text-[11px] font-semibold text-forest-800"
                >
                  <Icon className="size-3" aria-hidden />
                  {label}
                </span>
              ))}
            </div>
            <div className="mt-4">
              <Link
                href="/about"
                className="inline-flex items-center rounded-full border border-forest-200 px-3.5 py-1.5 text-xs font-bold text-forest-800 transition hover:bg-forest-50"
              >
                About us
              </Link>
            </div>
          </div>

          {MARKETPLACE_FOOTER_COLUMNS.map((group) => {
            const isPromiseGroup = Boolean(group.isPromiseGroup);
            return (
              <div key={group.title} aria-label={group.title}>
                <h3 className="text-xs font-extrabold uppercase tracking-wider text-charcoal">
                  {group.title}
                </h3>
                <ul className="mt-3.5 space-y-2">
                  {group.links.map((link) => (
                    <li key={link.label}>
                      {isPromiseGroup ? (
                        <span className="text-xs text-graymute">{link.label}</span>
                      ) : (
                        <Link
                          href={link.href}
                          className="text-xs text-graymute transition hover:text-forest-800"
                        >
                          {link.label}
                        </Link>
                      )}
                    </li>
                  ))}
                </ul>
              </div>
            );
          })}
        </div>
      </div>

      {/* Bottom copyright & attribution bar */}
      <div className="border-t border-forest-100/80 bg-lime-soft/50">
        <div className="mx-auto flex max-w-7xl flex-col items-center justify-between gap-2 px-4 py-4 text-xs text-graymute sm:flex-row lg:px-6">
          <p className="text-center sm:text-left">
            © {year} {SITE.fullName} — live catalog, customer accounts, and Cash on Delivery orders are handled securely by {SITE.name}. Online card payments are not collected.
          </p>
          <p className="flex flex-wrap items-center justify-center gap-x-2 gap-y-1">
            <span>{SITE.city} · {SITE.supportEmail}</span>
            <span aria-hidden>·</span>
            <a
              href="https://shriprocraft.com"
              target="_blank"
              rel="noopener noreferrer"
              className="font-semibold text-forest-800 transition hover:underline"
            >
              Powered by Shri Procraft
            </a>
          </p>
        </div>
      </div>
    </footer>
  );
}
