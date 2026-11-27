import { PolicyPageLayout } from "@/components/layout/policy-page";

export const metadata = {
  title: "Terms & Conditions",
};

export default function TermsPage() {
  return (
    <PolicyPageLayout
      eyebrow="Policies"
      title="Terms and Conditions"
      summary="These terms govern your use of the Agro multi-vendor agricultural marketplace and orders placed with approved partner farms."
      sections={[
        {
          heading: "Marketplace Orders & Multi-Farm Fulfilment",
          body: "When your basket contains items from multiple farms, you place a single customer order that is split into farm-specific sub-orders for independent packing and fulfilment.",
        },
        {
          heading: "Pricing, Stock & Coupons",
          body: "All prices, discounts, coupon codes (including FRSH20), and stock quantities are verified by the store backend before order confirmation. Pending vendor price updates never affect active orders.",
        },
        {
          heading: "Cash on Delivery",
          body: "Orders are currently settled via Cash on Delivery upon receipt of your items. Online card payments are not collected on this storefront.",
        },
      ]}
    />
  );
}
