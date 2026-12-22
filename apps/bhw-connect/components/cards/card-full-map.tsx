import Link from "next/link";
import { cardHref } from "@/lib/cards/links";
import { readCard } from "@/lib/cards/read";
import type { CardDescriptor } from "@/lib/cards/types";
import { getCatalogGeography } from "@/lib/catalog/geography";
import type { CatalogSelection } from "@/lib/catalog/types";
import { CardMapView } from "./card-map";

/** A standard card's map on a page of its own, for the place the reader was looking at. */
export async function CardFullMap({
  card,
  selection,
}: {
  card: CardDescriptor;
  selection: CatalogSelection;
}) {
  const [reading, geography] = await Promise.all([
    readCard(card, selection),
    selection.mode === "district" ? null : getCatalogGeography(selection),
  ]);
  const place =
    geography?.state === "available" ? (geography.current?.name ?? "All reporting places") : null;
  return (
    <div className="mx-auto w-full max-w-screen-2xl space-y-4 px-4 py-6">
      <nav aria-label="Back" className="flex flex-wrap gap-4 text-sm underline">
        <Link href={cardHref(selection, card.id)}>← {card.title} dataset</Link>
        <Link href="/map">Other dataset maps</Link>
      </nav>
      <div>
        <h1 className="text-3xl font-semibold">{card.title} map</h1>
        {place && <p className="mt-1 text-muted">{place}</p>}
      </div>
      {reading?.map ? (
        <CardMapView map={reading.map} full />
      ) : (
        <p role="status" className="rounded border border-border bg-surface p-4 text-sm">
          {reading?.reason ?? "This dataset has no map here."}
        </p>
      )}
    </div>
  );
}
