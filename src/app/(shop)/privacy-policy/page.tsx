import { PolicyPageLayout } from "@/components/layout/policy-page";

export const metadata = {
  title: "Privacy Policy",
};

export default function PrivacyPolicyPage() {
  return (
    <PolicyPageLayout
      eyebrow="Policies"
      title="Privacy Policy"
      summary="This policy explains how Agro collects, uses, and protects your customer account details, delivery addresses, and order history."
      sections={[
        {
          heading: "Information We Collect",
          body: "We collect only the information required to manage your customer account and deliver orders: your name, email address, phone number, delivery addresses, saved basket/wishlist preferences, and order records.",
        },
        {
          heading: "How Your Data Is Used",
          body: "Your delivery details are shared strictly with the partner farm(s) and delivery carrier fulfilling your order. We do not sell customer personal information to third parties.",
        },
        {
          heading: "Account Security",
          body: "Customer sessions use HTTP-only secure cookies and passwords are never stored in browser storage. You can update your profile or request account assistance at any time through Customer Support.",
        },
      ]}
    />
  );
}
