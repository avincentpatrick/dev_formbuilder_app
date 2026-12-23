import type { Metadata } from "next";
import Link from "next/link";
import { CardFullMap } from "@/components/cards/card-full-map";
import { cardFullMapHref } from "@/lib/cards/links";
import { releasedCards } from "@/lib/cards/read";
import { getCard } from "@/lib/cards/registry";
import { cardVisualsOn } from "@/lib/cards/visuals";
import { parseCatalogParams } from "@/lib/catalog/navigation";
import { DatasetMapPage } from "@/components/maps/dataset-map-page";
import { parseMapChoice } from "@/lib/maps/prototype";
import { DISTRICT_MAP_SLUG, parseDistrictView } from "@/lib/maps/district-view";
import { MAP_SUBJECTS, subjectMapHref, subjectOfRelease } from "@/lib/maps/subjects";
import type { CatalogId } from "@/lib/catalog/types";
import { DatasetMapBackLink } from "@/components/maps/dataset-map-back-link";
import { withBasePath } from "@/lib/base-path";
export const metadata: Metadata = { title: "Dataset maps" };
export default async function MapPage({
  searchParams,
}: {
  searchParams: Promise<Record<string, string | string[] | undefined>>;
}) {
  const raw = await searchParams;
  const visuals = cardVisualsOn();
  const request =
    visuals && !Array.isArray(raw.dataset) && getCard(raw.dataset) ? parseCatalogParams(raw) : null;
  const card = getCard(request?.card);
  if (request && card) return CardFullMap({ card, selection: request.selection });
  const cardMaps = visuals
    ? (await releasedCards()).map((c) => ({
        title: c.title,
        href: cardFullMapHref({ mode: "all" }, c.id),
      }))
    : [];
  const params = new URLSearchParams();
  for (const [key, value] of Object.entries(raw)) {
    if (typeof value === "string") params.append(key, value);
    else if (Array.isArray(value)) for (const item of value) params.append(key, item);
  }
  const choice = parseMapChoice(params);
  const subject = choice ? subjectOfRelease(choice.dataset) : undefined;
  return (
    <div
      className={`mx-auto w-full ${subject?.id === "bhw" ? "max-w-screen-2xl space-y-2 px-3 py-2" : "max-w-6xl space-y-6 px-4 py-8"}`}
    >
      {/* This page already requests a national map. Fetch its existing boundary asset
          before hydration/data, with the same credentials mode as the canvas fetch. */}
      {subject?.id === "bhw" && choice?.level === "national" && (
        <link
          rel="preload"
          as="fetch"
          href={withBasePath("/geo/regions.json")}
          crossOrigin="anonymous"
        />
      )}
      <div
        className={
          subject?.id === "bhw" ? "flex flex-wrap items-center justify-between gap-2" : "space-y-6"
        }
      >
        <DatasetMapBackLink />
        <h1
          className={
            subject?.id === "bhw"
              ? "order-first text-xl font-semibold lg:text-2xl"
              : "text-3xl font-semibold"
          }
        >
          {subject ? `${subject.title} map` : "Dataset maps"}
        </h1>
      </div>
      <DatasetMapPage
        choice={choice}
        cardMaps={cardMaps}
        districtView={choice?.dataset === DISTRICT_MAP_SLUG ? parseDistrictView(params) : undefined}
      />
      {!choice && (
        <nav aria-label="Maps by dataset" className="flex flex-wrap gap-4 text-sm underline">
          {MAP_SUBJECTS.filter((s) => s.id !== "districts").map((s) => {
            const href = subjectMapHref(s.id as CatalogId, { mode: "all" });
            return href ? (
              <Link key={s.id} href={href}>
                {s.title} map
              </Link>
            ) : null;
          })}
          {cardMaps.map((c) => (
            <Link key={c.href} href={c.href}>
              {c.title} map
            </Link>
          ))}
        </nav>
      )}
    </div>
  );
}
