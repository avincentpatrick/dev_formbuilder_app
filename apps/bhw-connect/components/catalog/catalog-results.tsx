import { FacilityContext } from "@/components/facilities/facility-context";
import type { ReactNode } from "react";
import { NhfrOverview } from "./nhfr-overview";
import { PopulationOverview } from "./population-overview";
import Link from "next/link";
import { CardTile } from "@/components/cards/card-tile";
import { datasetCount } from "@/lib/cards/registry";
import type { CardView } from "@/lib/cards/types";
import { PovertyOverview } from "./poverty-overview";
import { measureDefinition, derivationNote } from "@/lib/catalog/measure-notes";
import type { CatalogDataset, PublicCatalog } from "@/lib/catalog/types";
import { catalogJourneyHref } from "@/lib/catalog/journey";
import { bhwOverviewHref, bhwLocalityHref } from "@/lib/maps/catalog-return";
import { subjectMapHref } from "@/lib/maps/subjects";
import type { CatalogSelection } from "@/lib/catalog/types";
import { hasAvailableValue } from "@/lib/catalog/summary";
import {
  formatValue,
  isPartialTotal,
  HEADLINES,
  omissionReason,
  previewIndicators,
  sourceDate,
} from "./presentation";

export function SourceDates({ dataset }: { dataset: CatalogDataset }) {
  return (
    <ul className="mt-4 space-y-2 text-xs text-muted">
      {dataset.sources.map((source) => (
        <li key={source.slug}>
          <span className="block font-medium">{source.sourceName ?? source.name}</span>
          <span className="block">
            Accepted release: {source.name} ({source.slug})
          </span>
          Source date: {sourceDate(source.asOfDate)} · Updated: {sourceDate(source.lastUpdatedAt)}
          <span className="block">
            License: {source.license?.trim() || "Not supplied by source metadata"}
          </span>
        </li>
      ))}
    </ul>
  );
}

export function CatalogResults({
  catalog,
  locationName,
  mapState,
  cards = [],
}: {
  catalog: PublicCatalog;
  locationName: string;
  mapState?: string;
  /** Released datasets built on the card standard, listed after the first six. */
  cards?: readonly CardView[];
}) {
  const shownCards = cards.filter((view) => hasAvailableValue(view.reading.state));
  const omittedCards = cards.filter((view) => !hasAvailableValue(view.reading.state));
  const visible = catalog.datasets.filter((d) => d.availableIndicators > 0);
  const omitted = catalog.datasets.filter((d) => d.availableIndicators === 0);
  const freshness = catalog.overview.freshness;
  return (
    <div className="space-y-6">
      <section aria-label="Catalog overview" className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <Overview
          label="Available datasets"
          value={String(catalog.overview.availableDatasets + shownCards.length)}
          note={`of ${datasetCount(cards.length)} logical datasets`}
        />
        <Overview
          label="Available indicators"
          value={String(
            catalog.overview.availableIndicators +
              cards.reduce((n, view) => n + view.reading.measures.available, 0),
          )}
          note={`of ${catalog.overview.totalIndicators + cards.reduce((n, view) => n + view.reading.measures.total, 0)} cataloged measures`}
        />
        <Overview
          label="Geographic coverage"
          value="By source"
          note={
            catalog.selection.mode === "all"
              ? "Reported areas across supported levels"
              : locationName
          }
        />
        <Overview
          label="Latest source date"
          value={freshness.newestSourceDate ? sourceDate(freshness.newestSourceDate) : "Unknown"}
          note={
            freshness.oldestSourceDate
              ? `Earliest: ${sourceDate(freshness.oldestSourceDate)}`
              : "No dated figures available"
          }
        />
      </section>
      {freshness.sourcesWithUnknownDate > 0 && (
        <p className="text-sm text-muted">
          {freshness.sourcesWithUnknownDate} contributing source(s) have no reference date.
        </p>
      )}
      {catalog.overview.failedIndicators > 0 && (
        <p role="status" className="rounded-lg border border-border bg-surface p-4 text-sm">
          Some figures could not be loaded. Available results are shown; a failed read does not mean
          the source reported no data.{" "}
          <Link
            prefetch={false}
            href={catalogJourneyHref(catalog.selection, null, mapState)}
            className="underline"
          >
            Try again
          </Link>
          .
        </p>
      )}
      <details className="rounded-lg border border-border p-4 text-sm">
        <summary className="cursor-pointer font-medium">Geographic coverage by source</summary>
        <p className="mt-3 text-muted">
          Each measure has its own coverage. Reported areas can overlap across levels, so these
          counts are not a percentage of the country or its population. Facility presence and UUC
          listing shares are shown separately on their cards.
        </p>
        <ul className="mt-3 space-y-2">
          {catalog.datasets.map((dataset) => {
            const primary = dataset.indicators.find((i) => i.id === HEADLINES[dataset.id][0]);
            return (
              <li key={dataset.id}>
                <strong>{dataset.title}</strong> · {primary?.label}:{" "}
                {primary?.reportedAreaRecords === null || primary?.reportedAreaRecords === undefined
                  ? "Coverage unknown"
                  : `${primary.reportedAreaRecords.toLocaleString("en-PH")} reported area record(s)`}
              </li>
            );
          })}
        </ul>
      </details>
      <section
        aria-label={`Available datasets for ${locationName}`}
        className="grid gap-4 md:grid-cols-2"
      >
        {visible.map((dataset) => (
          <article
            key={dataset.id}
            className="flex min-w-0 flex-col rounded-xl border border-border bg-background p-5"
          >
            <p className="text-xs font-semibold uppercase tracking-wide text-muted">
              {dataset.id === "nhfr" ? "DOH NHFR · September 2026" : dataset.category}
            </p>
            <h2 className="mt-1 text-xl font-semibold">
              <Link
                prefetch={false}
                href={
                  dataset.id === "bhw" && catalog.selection.mode === "psgc"
                    ? bhwLocalityHref(catalog.selection, mapState)
                    : catalogJourneyHref(catalog.selection, dataset.id, mapState)
                }
                className="underline decoration-transparent underline-offset-4 hover:decoration-current"
              >
                {dataset.title}
              </Link>
            </h2>
            <p className="mt-2 text-sm text-muted">
              {dataset.availableIndicators} of {dataset.totalIndicators} indicators available
            </p>
            {catalog.selection.mode === "all" ? (
              <p className="mt-4 text-sm">
                Available in reported locations. Choose a location to view its figures.
              </p>
            ) : (
              <dl className="mt-4 space-y-4">
                {previewIndicators(dataset).map((indicator, index) => (
                  <div key={indicator.id}>
                    <dt className="text-sm text-muted">{indicator.label}</dt>
                    <dd className="text-xl font-semibold">
                      {isPartialTotal(dataset, indicator) && (
                        <span className="block text-xs font-medium">Partial total</span>
                      )}
                      {formatValue(indicator.values[0], indicator.unit)}
                    </dd>
                    {indicator.values[0].denominator != null && (
                      <dd className="text-xs text-muted">
                        Denominator: {indicator.values[0].denominator.toLocaleString("en-PH")}
                      </dd>
                    )}
                    {indicator.coverage && index === 0 && (
                      <dd className="text-xs text-muted">
                        {indicator.coverage.label}:{" "}
                        {indicator.coverage.covered.toLocaleString("en-PH")} of{" "}
                        {indicator.coverage.total.toLocaleString("en-PH")}
                      </dd>
                    )}
                    {indicator.reason &&
                      !previewIndicators(dataset)
                        .slice(0, index)
                        .some((previous) => previous.reason === indicator.reason) && (
                        <dd className="mt-1 text-xs text-muted">{indicator.reason}</dd>
                      )}
                  </div>
                ))}
                {previewIndicators(dataset).length === 0 && (
                  <div>
                    <dt className="text-sm text-muted">
                      Other indicators are available for this location.
                    </dt>
                  </div>
                )}
              </dl>
            )}
            <div className="mt-auto pt-4">
              <Link
                prefetch={false}
                href={
                  dataset.id === "bhw" && catalog.selection.mode === "psgc"
                    ? bhwLocalityHref(catalog.selection, mapState)
                    : catalogJourneyHref(catalog.selection, dataset.id, mapState)
                }
                className="text-sm font-semibold text-accent underline underline-offset-4"
              >
                {dataset.id === "bhw" && catalog.selection.mode === "all"
                  ? "Open BHW overview →"
                  : dataset.id === "nhfr"
                    ? "Explore health facilities →"
                    : `View ${dataset.title} indicators →`}
              </Link>
              <FullMapLink dataset={dataset} selection={catalog.selection} />
              <SourceDates dataset={dataset} />
            </div>
          </article>
        ))}
        {shownCards.map((view) => (
          <CardTile key={view.card.id} view={view} selection={catalog.selection} />
        ))}
      </section>
      {visible.length === 0 && shownCards.length === 0 && (
        <section role="status" className="rounded-xl border border-border bg-surface p-6">
          <h2 className="text-lg font-semibold">No datasets to display for this selection</h2>
          <p className="mt-2 text-sm text-muted">
            The reasons below distinguish unavailable, unsupported, withheld and failed reads.
            Choose another location or try again.
          </p>
        </section>
      )}
      {(omitted.length > 0 || omittedCards.length > 0) && (
        <section aria-label="Datasets not shown" className="rounded-xl border border-border p-5">
          <h2 className="font-semibold">Datasets not shown</h2>
          <ul className="mt-3 space-y-3 text-sm">
            {omitted.map((dataset) => (
              <li key={dataset.id}>
                <strong>{dataset.title}:</strong> {omissionReason(dataset, catalog.selection)}
                {dataset.id === "poverty" && (
                  <Link
                    prefetch={false}
                    className="ml-2 underline"
                    href={catalogJourneyHref(catalog.selection, "poverty", mapState)}
                  >
                    Find covered areas and sources →
                  </Link>
                )}
              </li>
            ))}
            {omittedCards.map(({ card, reading }) => (
              <li key={card.id}>
                <strong>{card.title}:</strong> {reading.reason}
              </li>
            ))}
          </ul>
        </section>
      )}
    </div>
  );
}

/** The dataset's own full-size map, at the place chosen here (docs/DATASET_HUB_PLAN.md). */
function FullMapLink({
  dataset,
  selection,
}: {
  dataset: CatalogDataset;
  selection: CatalogSelection;
}) {
  const href = subjectMapHref(
    dataset.id,
    selection,
    dataset.sources.map((s) => s.slug),
  );
  if (!href) return null;
  return (
    <Link
      prefetch={false}
      href={href}
      aria-label={`Open full ${dataset.title} map`}
      className="mt-2 block text-sm font-semibold text-accent underline underline-offset-4"
    >
      Open full {dataset.title} map →
    </Link>
  );
}

function Overview({ label, value, note }: { label: string; value: string; note: string }) {
  return (
    <div className="min-w-0 rounded-xl border border-border bg-surface p-4">
      <h2 className="text-xs font-medium text-muted">{label}</h2>
      <p className="mt-2 break-words text-2xl font-semibold">{value}</p>
      <p className="mt-1 break-words text-xs text-muted">{note}</p>
    </div>
  );
}

export function CatalogDetails({
  catalog,
  dataset,
  mapState,
  locationName = "Selected location",
  facilityDetails,
}: {
  catalog: PublicCatalog;
  dataset: CatalogDataset;
  mapState?: string;
  locationName?: string;
  facilityDetails?: ReactNode;
}) {
  const readable = dataset.id === "poverty" || dataset.id === "population" || dataset.id === "nhfr";
  const DetailContainer = readable ? "details" : "div";
  const available = dataset.indicators.filter((i) => hasAvailableValue(i.state));
  const missing = dataset.indicators.filter((i) => !hasAvailableValue(i.state));
  return (
    <section aria-label={`${dataset.title} indicators`} className="space-y-5">
      <Link
        prefetch={false}
        href={catalogJourneyHref(catalog.selection, null, mapState)}
        className="text-sm underline underline-offset-4"
      >
        ← All datasets for this selection
      </Link>
      <div>
        <h2 className="text-2xl font-semibold">
          {dataset.id === "poverty"
            ? "Poverty in 2023"
            : dataset.id === "population"
              ? "Population in 2024"
              : dataset.id === "nhfr"
                ? "Health facilities"
                : `${dataset.title} indicators`}
        </h2>
        {!readable && (
          <p className="mt-2 text-muted">
            {dataset.availableIndicators} of {dataset.totalIndicators} indicators available
          </p>
        )}
      </div>
      {dataset.id === "poverty" && (
        <PovertyOverview
          mapState={mapState}
          dataset={dataset}
          selection={catalog.selection}
          locationName={locationName}
        />
      )}
      {dataset.id === "population" && (
        <PopulationOverview
          dataset={dataset}
          selection={catalog.selection}
          locationName={locationName}
        />
      )}
      {dataset.id === "nhfr" && (
        <NhfrOverview
          key={JSON.stringify(catalog.selection)}
          dataset={dataset}
          selection={catalog.selection}
          locationName={locationName}
        />
      )}
      <FullMapLink dataset={dataset} selection={catalog.selection} />
      {facilityDetails}
      {dataset.id === "nhfr" && <FacilityContext catalog={catalog} mapState={mapState} />}
      {dataset.detailHref && dataset.id !== "nhfr" && (
        <Link
          href={
            dataset.id === "bhw"
              ? catalog.selection.mode === "psgc"
                ? bhwLocalityHref(catalog.selection, mapState)
                : bhwOverviewHref(mapState)
              : dataset.detailHref
          }
          className="inline-block text-sm text-accent underline underline-offset-4"
        >
          Open existing {dataset.title} dashboard →
        </Link>
      )}
      <DetailContainer className="space-y-4">
        {readable && (
          <summary className="cursor-pointer rounded border border-border p-4 font-medium">
            Exact data, availability and sources
          </summary>
        )}
        {catalog.selection.mode === "all" && (
          <p className="rounded-lg border border-border bg-surface p-4 text-sm">
            This is an availability summary, not a national data table. Choose a location above for
            its figures.
          </p>
        )}
        {available.length > 0 ? (
          <div
            className="overflow-x-auto rounded-lg border border-border"
            role="region"
            aria-label="Scrollable indicator table"
            tabIndex={0}
          >
            <table className="w-full text-left text-sm">
              <caption className="sr-only">
                Available {dataset.title} measures for the selected scope
              </caption>
              <thead className="bg-surface">
                <tr>
                  <th scope="col" className="p-3">
                    Indicator
                  </th>
                  <th scope="col" className="p-3">
                    Value
                  </th>
                  <th scope="col" className="p-3">
                    Source and coverage
                  </th>
                </tr>
              </thead>
              <tbody>
                {available.map((indicator) => (
                  <tr key={indicator.id} className="border-t border-border align-top">
                    <th scope="row" className="min-w-40 p-3 font-medium">
                      {indicator.label}
                      <p className="mt-2 text-xs font-normal text-muted">
                        {measureDefinition(indicator)}
                      </p>
                      {derivationNote(indicator) && (
                        <p className="mt-2 text-xs font-normal text-muted">
                          {derivationNote(indicator)}
                        </p>
                      )}
                    </th>
                    <td className="min-w-40 p-3">
                      {indicator.values.length ? (
                        <ul className="space-y-2">
                          {indicator.values.map((value, index) => (
                            <li key={index}>
                              {value.label && `${value.label}: `}
                              {formatValue(value, indicator.unit)}
                              {value.numerator != null && (
                                <span className="block text-xs text-muted">
                                  Numerator: {value.numerator.toLocaleString("en-PH")}
                                </span>
                              )}
                              {value.denominator != null && (
                                <span className="block text-xs text-muted">
                                  Denominator: {value.denominator.toLocaleString("en-PH")}
                                </span>
                              )}
                              {value.ciLow != null && value.ciHigh != null && (
                                <span className="block text-xs text-muted">
                                  {dataset.id === "poverty"
                                    ? indicator.id === "poverty.official-incidence"
                                      ? "95% confidence interval"
                                      : "90% confidence interval"
                                    : "Confidence interval"}
                                  : {value.ciLow}–{value.ciHigh}
                                </span>
                              )}
                            </li>
                          ))}
                        </ul>
                      ) : (
                        "Available in reported locations"
                      )}
                    </td>
                    <td className="min-w-48 p-3 text-xs text-muted">
                      {dataset.sources.find((s) => s.slug === indicator.sourceSlug)?.sourceName ??
                        "Source details unavailable"}
                      <p className="mt-2">
                        Reported area records:{" "}
                        {indicator.reportedAreaRecords?.toLocaleString("en-PH") ?? "Unknown"}.
                        Overlapping geographic levels are not additive.
                      </p>
                      {isPartialTotal(dataset, indicator) && (
                        <p className="font-medium">Partial total</p>
                      )}
                      {indicator.coverage && (
                        <p className="mt-2">
                          {indicator.coverage.label}:{" "}
                          {indicator.coverage.covered.toLocaleString("en-PH")} of{" "}
                          {indicator.coverage.total.toLocaleString("en-PH")}
                        </p>
                      )}
                      {indicator.reason && <p className="mt-2">{indicator.reason}</p>}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        ) : (
          <p role="status">{omissionReason(dataset, catalog.selection)}</p>
        )}
        {missing.length > 0 && (
          <details className="rounded-lg border border-border p-4">
            <summary className="cursor-pointer text-sm font-medium">
              {missing.length} indicators unavailable or withheld
            </summary>
            <ul className="mt-3 space-y-3 text-sm">
              {missing.map((indicator) => (
                <li key={indicator.id}>
                  <strong>{indicator.label}</strong> · {indicator.state}: {indicator.reason}
                  <p className="mt-1 text-muted">{measureDefinition(indicator)}</p>
                </li>
              ))}
            </ul>
          </details>
        )}
        <SourceDates dataset={dataset} />
      </DetailContainer>
    </section>
  );
}
