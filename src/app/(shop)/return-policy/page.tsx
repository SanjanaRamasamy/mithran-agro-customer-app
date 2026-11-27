import { PolicyPageLayout } from "@/components/layout/policy-page";

export const metadata = {
  title: "Return Policy",
};

export default function ReturnPolicyPage() {
  return (
    <PolicyPageLayout
      eyebrow="Policies"
      title="Return Policy"
      summary="Clear, fair return guidelines tailored to perishable fresh produce and non-perishable marketplace goods."
      sections={[
        {
          heading: "Fresh Fruits & Vegetables",
          body: "Due to the perishable nature of farm-fresh produce, please inspect your delivery on arrival and raise any quality concern within 24 hours via Customer Support.",
        },
        {
          heading: "Groceries, Organic Fertilizers & Women's Apparels",
          body: "Unopened, unused non-perishable items and unworn apparel with original tags may be reported for return within 7 days of delivery.",
        },
      ]}
    />
  );
}
