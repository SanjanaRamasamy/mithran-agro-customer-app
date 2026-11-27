import { PolicyPageLayout } from "@/components/layout/policy-page";

export const metadata = {
  title: "About Agro",
};

export default function AboutPage() {
  return (
    <PolicyPageLayout
      eyebrow="About us"
      title="Direct from verified farms to your home"
      summary="Agro connects customers directly with independent farmers, organic growers, and artisan weaver collectives—preserving full farm traceability, transparent pricing, and independent farm fulfilment."
      sections={[
        {
          heading: "Our Marketplace",
          body: "Every product on Agro is listed by an approved farm or verified partner. When multiple farms grow or supply the same item, customers can compare independent prices, live stock, and farm locations before adding to their basket.",
        },
        {
          heading: "Farm Traceability & Quality",
          body: "We work with partner farms across fruits, vegetables, organic fertilizers, organic groceries, and handloom women's apparel. Only administrator-reviewed farms and approved product listings are published to customers.",
        },
        {
          heading: "Grow With Us — Vendors, Agents & Investors",
          body: "Farmers, collectives, regional partners, and agricultural investors interested in collaborating with Agro can reach our onboarding team through the Contact Us page.",
        },
      ]}
    />
  );
}
