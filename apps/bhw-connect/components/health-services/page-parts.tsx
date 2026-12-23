import type { ReactNode } from "react";
import { FHSIS_OVER_100_NOTE } from "@/lib/db/fhsis";
import { FHSIS_CAVEATS, caveatAnchor } from "@/lib/health-services/caveats";
import { AboutLink } from "./about-link";
import { SlideNote } from "./slide-note";

/** The small pieces the Health services page and its sections are built from. */
export const OVER_100 = "over-100";
export const count = (value: number | null) =>
  value === null ? "Not reported" : value.toLocaleString("en-PH");

export const cellOf = "p-3 align-top";
export function Table({
  label,
  caption,
  head,
  children,
}: {
  label: string;
  caption: string;
  head: readonly string[];
  children: ReactNode;
}) {
  return (
    <div className="overflow-x-auto" role="region" aria-label={label} tabIndex={0}>
      <table className="w-full min-w-[640px] text-left text-sm">
        <caption className="sr-only">{caption}</caption>
        <thead>
          <tr className="border-b border-border">
            {head.map((name) => (
              <th key={name} scope="col" className="p-3 align-bottom">
                {name}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>{children}</tbody>
      </table>
    </div>
  );
}
export function Fold({ summary, children }: { summary: string; children: ReactNode }) {
  return (
    <details className="mt-4 text-sm">
      <summary className="cursor-pointer font-medium">{summary}</summary>
      <div className="mt-3">{children}</div>
    </details>
  );
}
export const about = (id: string) => {
  const caveat = FHSIS_CAVEATS.find((c) => c.id === id)!;
  return <AboutLink to={caveatAnchor(id)} about={caveat.title.toLowerCase()} />;
};
/** The note itself stands once, under the headline figures. */
export function Dagger({ slide }: { slide: string }) {
  return (
    <>
      <p className="mt-2 text-sm text-muted">
        † Over 100%:{" "}
        <a href={`#${OVER_100}`} className="underline hover:text-accent">
          see the note
        </a>
        .
      </p>
      <SlideNote slide={slide}>{FHSIS_OVER_100_NOTE}</SlideNote>
    </>
  );
}
