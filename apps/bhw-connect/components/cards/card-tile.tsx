import Link from "next/link";
import { CardSources } from "./card-sources";
import type { CatalogSelection } from "@/lib/catalog/types";
import { cardHref, cardMapHref } from "@/lib/cards/links";
import type { CardView } from "@/lib/cards/types";

const LINK = "block text-sm font-semibold text-accent underline underline-offset-4";

/** One anatomy for every standard card: what it is, what it says, where to go, where it came from. */
export function CardTile({ view, selection }: { view: CardView; selection: CatalogSelection }) {
  const { card, reading } = view;
  const href = cardHref(selection, card.id);
  return (
    <article className="flex min-w-0 flex-col rounded-xl border border-border bg-background p-5">
      <p className="text-xs font-semibold uppercase tracking-wide text-muted">{card.category}</p>
      <h2 className="mt-1 text-xl font-semibold">
        <Link
          prefetch={false}
          href={href}
          className="underline decoration-transparent underline-offset-4 hover:decoration-current"
        >
          {card.title}
        </Link>
      </h2>
      <p className="mt-2 text-sm text-muted">{card.about}</p>
      {reading.sentence && <p className="mt-4 text-base font-semibold">{reading.sentence}</p>}
      {reading.headlines.length > 0 && (
        <dl className="mt-4 space-y-4">
          {reading.headlines.slice(0, 3).map((headline) => (
            <div key={headline.label}>
              <dt className="text-sm text-muted">{headline.label}</dt>
              <dd className="text-xl font-semibold">{headline.value}</dd>
              {headline.note && <dd className="text-xs text-muted">{headline.note}</dd>}
            </div>
          ))}
        </dl>
      )}
      {reading.reason && <p className="mt-3 text-xs text-muted">{reading.reason}</p>}
      <div className="mt-auto pt-4">
        <Link prefetch={false} href={href} className={LINK}>
          Open {card.title} →
        </Link>
        {reading.hasMap && (
          <Link prefetch={false} href={cardMapHref(selection, card.id)} className={`mt-2 ${LINK}`}>
            Open {card.title} map →
          </Link>
        )}
        {reading.source && <CardSources sources={[reading.source]} />}
      </div>
    </article>
  );
}
