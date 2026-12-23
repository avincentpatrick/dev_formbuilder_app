/** The readers `pages-golden.test.tsx` replaces: made-up data in, the real pages out. */
import { vi } from "vitest";
import * as made from "./made-up-pages";
import type { GeoLevel } from "@/lib/filters/schema";
import { UUC_EDITIONS } from "@/lib/uuc-phc/editions";

vi.mock("next/navigation", async (original) => ({
  ...(await original<object>()),
  usePathname: () => "/",
  useRouter: () => ({ push: () => undefined, replace: () => undefined, refresh: () => undefined }),
  useSearchParams: () => new URLSearchParams(),
}));
// Written by a provider when the page is read, so its words are never the same twice.
vi.mock("@/components/narrative/ai-insight", () => ({ AiInsight: () => "AI insight" }));
// A map drawn in the browser, with tests of its own.
vi.mock("@/components/maps/dataset-map-card", () => ({ DatasetMapCard: () => "Map" }));

vi.mock("@/lib/db/geo", async (original) => ({
  ...(await original<object>()),
  getGeoByCode: async (code: string) => made.PLACES[code] ?? null,
  getGeoAncestors: async (_: string, level: GeoLevel) => ({
    region: level === "national" ? null : made.PLACES["01"],
    province: ["province", "citymun"].includes(level) ? made.PLACES["01028"] : null,
    citymun: level === "citymun" ? made.PLACES["0102801"] : null,
  }),
}));
vi.mock("@/lib/db/uuc-phc-edition", () => {
  const defaultUucEdition = async () => UUC_EDITIONS[0];
  return {
    defaultUucEdition,
    getAvailableUucEditions: async () => UUC_EDITIONS,
    resolveUucEdition: async (params?: Promise<{ edition?: string }>) => {
      const year = (await params)?.edition;
      return {
        edition: UUC_EDITIONS.find((e) => e.year === year) ?? UUC_EDITIONS[0],
        defaultEdition: UUC_EDITIONS[0],
        available: UUC_EDITIONS,
      };
    },
  };
});
vi.mock("@/lib/db/uuc-phc", async (original) => ({
  ...(await original<object>()),
  getUucPhcCounts: async (...args: [string, GeoLevel, string]) => made.uucCounts(...args),
  getUucPhcChildren: async (_: string, level: GeoLevel) => made.uucChildren(level),
  getUucPhcBarangays: async () => made.uucBarangays(),
}));
vi.mock("@/lib/db/uuc-phc-indicators", async (original) => ({
  ...(await original<object>()),
  getUucPhcBarangayDetails: async () => made.uucBarangayDetails(),
}));
vi.mock("@/lib/db/uuc-phc-criteria", async (original) => ({
  ...(await original<object>()),
  getUucPhcCriteria: async (code: string, level: GeoLevel) => made.uucCriteria(code, level),
  getUucPhcCriteriaChildren: async (_: string, level: GeoLevel) => made.uucCriteriaChildren(level),
}));
vi.mock("@/lib/db/uuc-phc-bhw-coverage", async (original) => ({
  ...(await original<object>()),
  getUucBhwCoverage: async (code: string, level: GeoLevel) => made.uucCoverage(code, level),
  getUucBhwCoverageChildren: async (_: string, level: GeoLevel) => made.uucCoverageChildren(level),
}));
vi.mock("@/lib/db/uuc-phc-indicator-dist", async (original) => ({
  ...(await original<object>()),
  getUucPhcIndicatorDist: async (code: string, level: GeoLevel) => made.uucDists(code, level),
}));
vi.mock("@/lib/db/uuc-phc-quality", async (original) => ({
  ...(await original<object>()),
  getUucPhcQualityTotals: async () => made.uucQuality(),
  getUucPhcBenchmarkGaps: async () => made.uucGaps(),
  // The two lists agree. What the page says when they do not is being reworded in another change.
  getUucPhcPublishedDeltas: async () => [],
}));
vi.mock("@/lib/db/uuc-phc-changes", async (original) => ({
  ...(await original<object>()),
  getUucPhcListChanges: async () => made.uucListChanges(),
  getUucPhcValueChanges: async () => made.uucValueChanges(),
}));
vi.mock("@/lib/db/fhsis", async (original) => ({
  ...(await original<object>()),
  getFhsisDefinitions: async () => made.morbidityDefinitions,
  getFhsisBreakdowns: async (code: string, level: GeoLevel) =>
    level === "citymun" ? [] : made.morbidityBreakdowns(code, level),
}));
vi.mock("@/lib/db/data-quality", () => ({ getDataCompleteness: async () => made.completeness() }));
vi.mock("@/lib/db/dataset", async (original) => ({
  ...(await original<object>()),
  getActiveDataset: async () => made.activeDataset(),
}));
vi.mock("@/lib/db/districts", async (original) => ({
  ...(await original<object>()),
  getDistrictIndex: async () => made.districts(),
  getDistrictDetail: async () => made.districtDetail(),
  getDistrictDatasetGaps: async () => ({ uncoveredCitymunCount: 23, unplacedBarangayCount: 41 }),
  getDistrictBhwFigures: async () => made.districtFigures(),
}));
vi.mock("@/lib/db/indicators", async (original) => ({
  ...(await original<object>()),
  getBhwCounts: async () => ({
    nTotal: 9000,
    nAccredited: 5400,
    pctAccredited: 60,
    avgActiveYears: 9.1,
    anyHonorariumPct: 90,
  }),
}));
vi.mock("@/lib/db/nhfr", async (original) => ({
  ...(await original<object>()),
  getNhfrCounts: async (code: string, level: GeoLevel) => made.nhfrCounts(code, level),
  getNhfrChildren: async (_: string, level: GeoLevel) => made.nhfrChildren(level),
  getNhfrTypes: async (_: string, level: GeoLevel) => made.nhfrTypes(level),
}));
vi.mock("@/lib/db/nhfr-exploration", () => ({
  getNhfrExploration: async () => made.nhfrExploration(),
}));
vi.mock("@/lib/catalog/catalog", () => ({ getPublicDataset: async () => made.bhwDataset() }));
