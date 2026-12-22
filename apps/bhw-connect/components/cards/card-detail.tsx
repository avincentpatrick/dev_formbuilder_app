import Link from "next/link";
import { catalogHref } from "@/lib/catalog/navigation";
import type { CatalogSelection } from "@/lib/catalog/types";
import { cardFullMapHref, cardHref } from "@/lib/cards/links";
import type { CardView } from "@/lib/cards/types";
import { drawCard } from "@/lib/cards/draw";
import { CardFigureView } from "./card-figure";
import { CardMapView } from "./card-map";
import { CardSources } from "./card-sources";
import { CardVisuals } from "./card-visuals";

export function CardDetail({
  view,
  others,
  selection,
  locationName,
  visuals = false,
}: {
  view: CardView;
  /** The other released cards, so a link is offered only to one that exists. */
  others: readonly CardView[];
  selection: CatalogSelection;
  locationName: string;
  /** Charts, the deck and the full map (docs/CARD_VISUALS.md). Off draws the page as before. */
  visuals?: boolean;
}) {
  const { card, reading } = view;
  const related = card.related.flatMap((link) => {
    const other = others.find((o) => o.card.id === link.id);
    return other ? [{ ...link, title: other.card.title }] : [];
  });
  return (
    <section aria-label={`${card.title} results`} className="space-y-5" data-testid="card-detail">
      <Link
        prefetch={false}
        href={catalogHref(selection, null)}
        className="text-sm underline underline-offset-4"
      >
        ← All datasets for this selection
      </Link>
      <div>
        <p className="text-xs font-semibold uppercase tracking-wide text-muted">{card.title}</p>
        <h2 className="text-2xl font-semibold">{card.question}</h2>
        <p className="mt-2 text-sm text-muted">{card.about}</p>
        {reading.sentence && <p className="mt-4 text-lg font-semibold">{reading.sentence}</p>}
      </div>
      {reading.reason && (
        <p
          role={reading.state === "failed" ? "alert" : "status"}
          className="rounded border border-border bg-surface p-4 text-sm"
        >
          {reading.reason}
        </p>
      )}
      {reading.headlines.length > 0 && (
        <dl className="grid gap-3 sm:grid-cols-3">
          {reading.headlines.map((headline) => (
            <div
              key={headline.label}
              className="min-w-0 rounded-xl border border-border bg-surface p-4"
            >
              <dt className="text-xs font-medium text-muted">{headline.label}</dt>
              <dd className="mt-2 text-2xl font-semibold break-words">{headline.value}</dd>
              {headline.note && <dd className="mt-1 text-xs text-muted">{headline.note}</dd>}
            </div>
          ))}
        </dl>
      )}
      {visuals ? (
        <CardVisuals
          key={cardHref(selection, card.id)}
          title={card.title}
          place={locationName}
          sentence={reading.sentence}
          headlines={reading.headlines}
          figures={reading.figures}
          charts={drawCard(card.id, reading.figures)}
          card={card.id}
          selection={selection}
        />
      ) : (
        reading.figures.map((figure) => (
          <CardFigureView key={figure.id} figure={figure} card={card.id} selection={selection} />
        ))
      )}
      {reading.map && (
        <CardMapView
          map={reading.map}
          fullMapHref={visuals ? cardFullMapHref(selection, card.id) : undefined}
        />
      )}
      {related.length > 0 && (
        <nav aria-label={`Other datasets for ${locationName}`} className="space-y-2 text-sm">
          {related.map((link) => (
            <Link
              key={link.id}
              prefetch={false}
              href={cardHref(selection, link.id)}
              className="block font-semibold text-accent underline underline-offset-4"
            >
              {link.prompt} Open {link.title} →
            </Link>
          ))}
        </nav>
      )}
      <details className="rounded-lg border border-border p-4 text-sm">
        <summary className="cursor-pointer font-medium">Method, limits and source</summary>
        <div className="mt-3 space-y-4">
          {card.methodology.map((section) => (
            <section key={section.heading}>
              <h3 className="font-semibold">{section.heading}</h3>
              {section.body.map((paragraph) => (
                <p key={paragraph} className="mt-1 text-muted">
                  {paragraph}
                </p>
              ))}
            </section>
          ))}
          {reading.measures.total > 0 && (
            <p className="text-muted">
              {reading.measures.available} of {reading.measures.total} measures have a figure here.
            </p>
          )}
          {reading.source && <CardSources sources={[reading.source]} />}
        </div>
      </details>
    </section>
  );
}
