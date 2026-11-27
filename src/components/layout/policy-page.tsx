import Link from "next/link";
import { ArrowLeft } from "lucide-react";

export function PolicyPageLayout({
  eyebrow,
  title,
  summary,
  sections,
}: {
  eyebrow: string;
  title: string;
  summary: string;
  sections: Array<{ heading: string; body: string }>;
}) {
  return (
    <div className="mx-auto max-w-4xl px-4 py-10 sm:px-6">
      <Link
        href="/"
        className="inline-flex items-center gap-1.5 text-xs font-semibold text-graymute transition hover:text-forest-800"
      >
        <ArrowLeft className="size-3.5" aria-hidden />
        Back to marketplace
      </Link>

      <div className="mt-4 rounded-3xl border border-forest-100 bg-white p-6 shadow-soft sm:p-10">
        <p className="text-xs font-bold uppercase tracking-widest text-forest-700">{eyebrow}</p>
        <h1 className="mt-2 text-2xl font-extrabold tracking-tight text-forest-950 sm:text-3xl">
          {title}
        </h1>
        <p className="mt-3 text-sm leading-relaxed text-graymute">{summary}</p>

        <div className="mt-8 space-y-6 border-t border-forest-50 pt-6">
          {sections.map((section) => (
            <section key={section.heading}>
              <h2 className="text-base font-bold text-charcoal">{section.heading}</h2>
              <p className="mt-1.5 text-sm leading-relaxed text-graymute">{section.body}</p>
            </section>
          ))}
        </div>
      </div>
    </div>
  );
}
