/**
 * Made-up readings of the three standard cards, for tests only: every name and number is invented.
 * They go through the real reading functions, so a test sees what a page would.
 */
import {
  hscAreaReading,
  hscPlaceReading,
  type HscCount,
  type HscIndicator,
  type HscLgu,
  type HscResult,
} from "@/lib/cards/lgu-hsc-reading";
import { lhsAreaReading, lhsPlaceReading, type LhsSystem } from "@/lib/cards/lhs-ml-reading";
import {
  liphAreaReading,
  liphPlaceReading,
  type LiphCount,
  type LiphPlan,
} from "@/lib/cards/liph-reading";
import type { CardId, CardReading } from "@/lib/cards/types";

const regions = new Map([
  ["01", "Region A"],
  ["02", "Region B"],
]);
const shapes = ["provinces/01.json"];

const LEVELS: readonly Partial<LhsSystem>[] = [
  { maturity_level: "functional" },
  { maturity_level: "organizational" },
  { maturity_level: "preparatory" },
  { maturity_level: "preparatory", system_type: "city", node_code: "01399" },
  { maturity_level: "ongoing" },
  { maturity_level: null, form_status: "not_stated" },
  { maturity_level: null, form_status: "no_form" },
];
const systems: LhsSystem[] = LEVELS.map((over, i) => ({
  id: i + 1,
  system_name: `System ${i + 1}`,
  system_type: "province",
  geo_code: `0${1 + (i % 2)}00${i}`,
  node_code: null,
  region_code: `0${1 + (i % 2)}`,
  form_status: "level",
  maturity_level: null,
  boundary_note: i === 4 ? "Recorded before it was divided." : null,
  ...over,
}));
const steps = Array.from({ length: 10 }, (_, i) => ({
  characteristic_no: i + 1,
  n_systems: 6,
  n_preparatory: 6 - (i % 2),
  n_organizational: 5 - (i % 3),
  n_functional: 1 + (i % 4),
}));

const indicators: HscIndicator[] = [
  { unit: "percent", target_value: 95, label: "Fully vaccinated example" },
  { unit: "percent", target_value: 30, label: "Risk assessed example" },
  { unit: "percent", target_value: null, label: "Budget share example" },
  { unit: "yes_no", target_value: 100, label: "Working board example" },
  { unit: "percent", target_value: 73.62, label: "Safe water example" },
].map((over, i) => ({
  id: i + 1,
  indicator_no: 601 + i,
  category: i < 3 ? "First group" : "Second group",
  value_only_reason: over.target_value === null ? "The source states no target." : null,
  supplied_by: "LGU",
  ...over,
})) as HscIndicator[];
const result = (indicator_id: number, value: number | null | "na"): HscResult => ({
  indicator_id,
  result_status: value === "na" ? "not_applicable" : value === null ? "not_reported" : "reported",
  result_value: typeof value === "number" ? value : null,
});
const lgus: HscLgu[] = [
  [96.5, 12, 15, 100, 133.2],
  [80, 30, null, 0, null],
  [99, 40, 11, 100, "na"],
].map((values, i) => ({
  id: i + 1,
  geo_code: `0${1 + (i % 2)}00${i}`,
  node_code: null,
  name: `Place ${i + 1}`,
  lgu_type: i === 2 ? "city" : "province",
  region_code: `0${1 + (i % 2)}`,
  province_code: null,
  results: values.map((value, j) => result(j + 1, value as number | null | "na")),
}));
const counts: HscCount[] = (["province", "city"] as const).flatMap((lgu_type) =>
  indicators.map((indicator, i) => ({
    indicator_no: indicator.indicator_no,
    lgu_type,
    n_lgus: 10,
    n_reported: 8 - i,
    n_not_reported: 1 + i,
    n_not_applicable: 1,
    n_met: indicator.target_value === null ? null : 6 - i,
  })),
);

const year = (y: number, scale: number): LiphCount[] => {
  const row = (
    breakdown: LiphCount["breakdown"],
    category_no: number,
    label: string,
    n: number,
  ) => ({
    plan_year: y,
    breakdown,
    category_no,
    label,
    n_items: n * scale,
  });
  return [
    row("all", 0, "All items", 100),
    row("payer", 1, "Central office example", 45),
    row("payer", 3, "Province example", 35),
    row("payer", 7, "No funding source yet", 20),
    row("program", 1, "Family health and nutrition example program with a long name", 30),
    row("program", 2, "Hospital services example", 60),
    row("program", 3, "Mental health example", 10),
    row("expense", 1, "Capital outlay", 25),
    row("expense", 2, "Personal services", 15),
    row("expense", 3, "Other operating expenses", 60),
  ];
};
const own = [...year(2026, 1), ...year(2027, 0.6)].map((c) => ({
  ...c,
  n_items: Math.round(c.n_items),
}));
const country = [...year(2026, 40), ...year(2027, 30), ...year(2028, 20)];
const plans: LiphPlan[] = [{ 2026: 100, 2027: 60 }, { 2026: 900, 2027: 800, 2028: 700 }, {}].map(
  (years, i) => ({
    id: i + 1,
    plan_name: `Plan ${i + 1}`,
    geo_code: `0${1 + (i % 2)}00${i}`,
    node_code: null,
    region_code: `0${1 + (i % 2)}`,
    years: Object.entries(years).map(([y, n]) => ({ plan_year: Number(y), n_items: n })),
  }),
);

type Made = Omit<CardReading, "source">;
const source = (id: CardId) => ({
  slug: `${id}-example`,
  name: "Example release",
  sourceName: "Example office",
  license: null,
  asOfDate: "2025-12-31",
  lastUpdatedAt: "2026-01-01T00:00:00Z",
});
const made: Record<CardId, { country: () => Made; place: () => Made }> = {
  "lhs-ml": {
    country: () => lhsAreaReading({ systems, steps, regions, shapes, national: true }),
    place: () =>
      lhsPlaceReading({
        system: systems[1],
        steps: steps.map((s) => ({
          characteristic_no: s.characteristic_no,
          preparatory: true,
          organizational: true,
          functional: s.n_functional > 2,
        })),
        peers: systems.filter((s) => s.region_code === "02"),
        regions,
        shapes,
      }),
  },
  "lgu-hsc": {
    country: () =>
      hscAreaReading({ indicators, counts, lgus, regions, shapes, national: true, sga: false }),
    place: () =>
      hscPlaceReading({
        lgu: lgus[0],
        indicators,
        peers: [lgus[0], { ...lgus[1], region_code: "01" }],
        peersText: "in the same region",
        inside: counts
          .filter((c) => c.lgu_type === "city")
          .map((c) => ({ ...c, lgu_type: "municipality" as const })),
        mapLgus: lgus,
        shapes,
        hasMap: true,
      }),
  },
  liph: {
    country: () => liphAreaReading({ plans, counts: country, regions, shapes, national: true }),
    place: () =>
      liphPlaceReading({
        plan: plans[0],
        counts: own,
        country,
        peers: plans.filter((p) => p.region_code === "01"),
        regions,
        shapes,
      }),
  },
};

export const madeUpReading = (id: CardId, scope: "country" | "place"): CardReading => ({
  ...made[id][scope](),
  source: source(id),
});
