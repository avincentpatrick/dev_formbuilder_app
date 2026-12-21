import { restoredNhfrMapHref } from "@/lib/catalog/nhfr-navigation";
import { restoredPopulationMapHref } from "@/lib/catalog/population-navigation";
import { restoredPovertyMapHref } from "@/lib/catalog/poverty-navigation";
import Link from "next/link";
import { withBasePath } from "@/lib/base-path";
import { catalogJourneyHref } from "@/lib/catalog/journey";
import { restoredBhwMapHref } from "@/lib/maps/catalog-return";
import type { CatalogGeography } from "@/lib/catalog/geography";
import type { CatalogSelection } from "@/lib/catalog/types";
import type { DatasetId } from "@/lib/cards/types";

export function LocationControls({
  geography,
  selection,
  dataset,
  mapState,
}: {
  geography: Extract<CatalogGeography, { state: "available" }>;
  selection: CatalogSelection;
  dataset?: DatasetId | null;
  mapState?: string;
}) {
  const snapshot = (
    dataset === "nhfr"
      ? restoredNhfrMapHref(mapState)
      : dataset === "population"
        ? restoredPopulationMapHref(mapState)
        : dataset === "poverty"
          ? restoredPovertyMapHref(mapState)
          : !dataset || dataset === "bhw"
            ? restoredBhwMapHref(mapState)
            : null
  )?.split("?")[1];
  const href = (scope: CatalogSelection) =>
    catalogJourneyHref(scope, scope.mode === "district" ? null : dataset, snapshot);
  return (
    <section
      aria-label="Catalog location"
      className="rounded-xl border border-border bg-surface p-5"
    >
      <div className="flex flex-wrap items-center gap-3">
        <Link
          prefetch={false}
          href={catalogJourneyHref({ mode: "all" }, dataset === "nhfr" ? null : dataset, snapshot)}
          aria-current={selection.mode === "all" ? "page" : undefined}
          className="rounded-md border border-border px-3 py-2 text-sm hover:border-accent focus-visible:outline-2 focus-visible:outline-accent"
        >
          All locations
        </Link>
        <Link
          prefetch={false}
          href={href({ mode: "psgc", level: "national", code: "PH" })}
          aria-current={
            selection.mode === "psgc" && selection.level === "national" ? "page" : undefined
          }
          className="rounded-md border border-border px-3 py-2 text-sm hover:border-accent focus-visible:outline-2 focus-visible:outline-accent"
        >
          National figures
        </Link>
        <Link
          prefetch={false}
          href={href({ mode: "district", districtCode: "" })}
          className="rounded-md border border-border px-3 py-2 text-sm underline"
        >
          Congressional districts
        </Link>
        <span className="text-sm text-muted">Browse by PSGC</span>
        {dataset && (
          <p className="text-sm text-muted">
            Congressional districts starts a new district selection; choose a district before its
            dataset.
          </p>
        )}
      </div>
      {geography.ancestors.length > 0 && (
        <nav aria-label="Location ancestors" className="mt-4 flex flex-wrap gap-2 text-sm">
          {geography.ancestors.map((place) => (
            <Link
              prefetch={false}
              key={place.code}
              className="underline underline-offset-4"
              href={href({ mode: "psgc", level: place.level, code: place.code })}
            >
              {place.name}
            </Link>
          ))}
          <span aria-current="location">{geography.current?.name}</span>
        </nav>
      )}
      {geography.children.length > 0 ? (
        <form
          action={withBasePath("/catalog")}
          method="get"
          className="mt-4 flex flex-wrap items-end gap-3"
        >
          <input type="hidden" name="mode" value="psgc" />
          {dataset && <input type="hidden" name="dataset" value={dataset} />}
          {snapshot && <input type="hidden" name="mapState" value={snapshot} />}
          <div className="min-w-0 flex-1 basis-64">
            <label htmlFor="catalog-location" className="mb-1 block text-sm font-medium">
              {geography.current && geography.current.level !== "national"
                ? `Browse within ${geography.current.name}`
                : "Choose a region"}
            </label>
            <select
              id="catalog-location"
              name="location"
              required
              defaultValue=""
              className="w-full rounded-md border border-border bg-background px-3 py-2 text-sm"
            >
              <option value="" disabled>
                Select a location
              </option>
              {geography.children.map((place) => (
                <option key={place.code} value={`${place.level}:${place.code}`}>
                  {place.name} · {place.level === "citymun" ? "city/municipality" : place.level}
                </option>
              ))}
            </select>
          </div>
          <button
            type="submit"
            className="rounded-md bg-accent px-4 py-2 text-sm font-semibold text-white"
          >
            Show datasets
          </button>
        </form>
      ) : (
        <p className="mt-4 text-sm text-muted">
          {geography.current?.level === "barangay"
            ? "This is the barangay level. Only supported source figures are shown."
            : "No further locations are listed here."}
        </p>
      )}
      <p className="mt-3 text-sm text-muted">
        All locations shows where data is available. National figures describe the country only
        where the source supports them.{" "}
        <Link href="/districts" className="underline underline-offset-4">
          Congressional district mapping
        </Link>{" "}
        includes source receipts and correction history.
      </p>
    </section>
  );
}
