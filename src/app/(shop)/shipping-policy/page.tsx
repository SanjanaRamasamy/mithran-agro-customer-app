import { PolicyPageLayout } from "@/components/layout/policy-page";

export const metadata = {
  title: "Shipping Policy",
};

export default function ShippingPolicyPage() {
  return (
    <PolicyPageLayout
      eyebrow="Policies"
      title="Shipping Policy"
      summary="How farm-direct shipping, delivery fees, and multi-farm shipments work on Agro."
      sections={[
        {
          heading: "Delivery Eligibility & Fees",
          body: "Delivery eligibility and carrier charges are calculated at checkout based on your saved delivery address and current basket subtotal.",
        },
        {
          heading: "Multi-Farm Shipments",
          body: "Items ordered from different farms may be packed and dispatched separately. You can track each farm's fulfilment status inside your Order Details page.",
        },
      ]}
    />
  );
}
