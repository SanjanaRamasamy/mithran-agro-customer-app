import { PolicyPageLayout } from "@/components/layout/policy-page";

export const metadata = {
  title: "Cancellation & Refund Policy",
};

export default function CancellationRefundPolicyPage() {
  return (
    <PolicyPageLayout
      eyebrow="Policies"
      title="Cancellation & Refund Policy"
      summary="Learn how order cancellations and refunds are handled for fresh produce, groceries, farm inputs, and apparel."
      sections={[
        {
          heading: "Order Cancellations",
          body: "You may request cancellation before a farm packs or dispatches your sub-order by contacting Customer Support with your order reference.",
        },
        {
          heading: "Refund Eligibility",
          body: "If any item arrives damaged, spoiled, or incorrect, report it within 24 hours of delivery through Customer Support for verification and resolution.",
        },
      ]}
    />
  );
}
