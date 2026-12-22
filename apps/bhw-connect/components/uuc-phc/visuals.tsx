import Link from "next/link";
import { FigureView } from "@/components/charts/figure-view";
import { FigureFiles } from "@/components/dashboards/figure-files";
import { DatasetMapCard } from "@/components/maps/dataset-map-card";
import { PresentationSlide } from "@/components/present/presentation-slide";
import type { UucPhcChild } from "@/lib/db/uuc-phc";
import { uucRegionsFigure } from "@/lib/exports/dashboard-figures";
import { initialMapChoice, mapHref } from "@/lib/maps/prototype";
import type { UucEdition } from "@/lib/uuc-phc/editions";

/** The regions of the table above as a chart, and the list on the map (docs/DASHBOARD_VISUALS.md). */
export function UucVisuals({ regions, edition }: { regions: UucPhcChild[]; edition: UucEdition }) {
  const figure = uucRegionsFigure(regions, edition);
  return (
    <>
      {figure.data.length >= 2 && (
        <PresentationSlide id="regions-chart" title={figure.title}>
          <section
            aria-labelledby="regions-chart-heading"
            className="rounded-lg border border-border bg-background p-5 sm:p-6"
          >
            <h2 id="regions-chart-heading" className="mb-3 text-lg font-semibold tracking-tight">
              {figure.title}
            </h2>
            <FigureView
              data={figure.data}
              preserveOrder
              title={figure.title}
              caption={figure.caption}
              xLabel={figure.xLabel}
              yLabel={figure.yLabel}
              valueFormat="percent"
              valueSuffix="%"
            />
            <FigureFiles
              figure={{ figure: "uuc-regions", edition: edition.year }}
              name={figure.title}
              caption={figure.caption}
              note={figure.notes[0]}
            />
          </section>
        </PresentationSlide>
      )}
      <section aria-labelledby="list-map-heading" className="space-y-3">
        <h2 id="list-map-heading" className="text-lg font-semibold tracking-tight">
          The {edition.year} list on the map
        </h2>
        <p className="max-w-2xl text-sm text-muted">
          Choose a region on the map to see its provinces, then its cities and municipalities.
        </p>
        <DatasetMapCard key={edition.slug} dataset={edition.slug} />
        <Link
          href={mapHref(initialMapChoice(edition.slug))}
          className="inline-block py-1 text-sm font-semibold text-accent underline"
        >
          Open the full map →
        </Link>
      </section>
    </>
  );
}
