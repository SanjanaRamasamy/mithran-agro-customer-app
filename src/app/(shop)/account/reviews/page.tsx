import { ProtectedRoute } from "@/components/auth/protected-route";
import { EmptyAccountSection } from "@/components/account/empty-account-section";

export default function AccountReviewsPage() {
  return (
    <ProtectedRoute>
      <EmptyAccountSection
        title="My reviews"
        description="You have not submitted any product reviews yet. Verified customer review submission will be enabled in an upcoming release."
        actionLabel="Browse products"
        actionHref="/search"
      />
    </ProtectedRoute>
  );
}
