import type { PublicSource } from "@/lib/catalog/types";
import { sourceDate } from "@/components/catalog/presentation";

/** Publisher, accepted release, dates and terms. A source without recorded terms says what is known. */
export function CardSources({ sources }: { sources: readonly PublicSource[] }) {
  return (
    <ul className="mt-4 space-y-2 text-xs text-muted">
      {sources.map((source) => (
        <li key={source.slug}>
          <span className="block font-medium">{source.sourceName ?? source.name}</span>
          <span className="block">Accepted release: {source.name}</span>
          Source date: {sourceDate(source.asOfDate)} · Updated: {sourceDate(source.lastUpdatedAt)}
          {source.license?.trim() && <span className="block">Terms: {source.license.trim()}</span>}
        </li>
      ))}
    </ul>
  );
}
