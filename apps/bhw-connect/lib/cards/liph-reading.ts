import { formatPct } from "@/lib/format";
import { counted } from "./format";
import { LIPH_YEARS } from "./liph";
import type { CardFigure, CardMap, CardReading } from "./types";

export type LiphPlan = {
  id: number;
  plan_name: string;
  geo_code: string;
  node_code: string | null;
  region_code: string;
  years: readonly { plan_year: number; n_items: number }[];
};
export type LiphCount = {
  plan_year: number;
  breakdown: "all" | "payer" | "program" | "expense";
  category_no: number;
  label: string;
  n_items: number;
};
type Reading = Omit<CardReading, "source">;
type Breakdown = Exclude<LiphCount["breakdown"], "all">;

/** "No funding source yet" is a category of the source, and not a payer. */
const UNFUNDED = 7;
const itemsWord = (n: number) => counted(n, "item", "items");
const plansWord = (n: number) => counted(n, "plan", "plans");
const share = (n: number, total: number) => (n / total) * 100;
const total = (counts: readonly LiphCount[], year: number) =>
  counts.find((c) => c.breakdown === "all" && c.plan_year === year)?.n_items ?? 0;
const inYear = (plan: LiphPlan, year: number) =>
  plan.years.find((y) => y.plan_year === year)?.n_items ?? 0;

const PLANS = "These are plans, not spending. A planned item may still not be funded.";
const PESOS =
  "Peso amounts are held back, because some costs in the source were typed wrongly and are too large to be real.";
const COUNTS = "Every item counts once, whatever its cost. More items does not mean more money.";
const NO_ITEMS =
  "“No items” means that the source had none for that year on October 29, 2026. It does not mean that there is no plan.";

const largest = (counts: readonly LiphCount[], breakdown: Breakdown, year: number) =>
  counts
    .filter((c) => c.breakdown === breakdown && c.plan_year === year)
    .reduce<LiphCount | null>((top, c) => (top && top.n_items >= c.n_items ? top : c), null);

/** One sentence about who is expected to pay for most items. */
function payerSentence(counts: readonly LiphCount[], year: number): string {
  const all = total(counts, year);
  const top = largest(counts, "payer", year);
  if (!top) return `No items are planned for ${year}.`;
  const pct = formatPct(share(top.n_items, all));
  return top.category_no === UNFUNDED
    ? `The largest group has no funding source yet: ${pct} of items for ${year}.`
    : `The payer named most often is “${top.label}”, for ${pct} of items for ${year}.`;
}

const ASK: Record<Breakdown, { id: string; question: string; notes: readonly string[] }> = {
  payer: {
    id: "payers",
    question: "Who is expected to pay?",
    notes: ["“No funding source yet” means that the plan lists the item as unfunded."],
  },
  program: {
    id: "programs",
    question: "Which health programs are the items for?",
    notes: ["Programs are in the order of the source."],
  },
  expense: {
    id: "expenses",
    question: "What kind of expenses are planned?",
    notes: [],
  },
};

function breakdownFigure(
  breakdown: Breakdown,
  counts: readonly LiphCount[],
  year: number,
  where: string,
  country?: readonly LiphCount[],
): CardFigure {
  const of = (from: readonly LiphCount[]) =>
    from.filter((c) => c.breakdown === breakdown && c.plan_year === year);
  const all = total(counts, year);
  const wide = country ? total(country, year) : 0;
  const top = largest(counts, breakdown, year);
  // A category used elsewhere in the country but not here is a true zero.
  const categories = [
    ...new Map([...(country ? of(country) : []), ...of(counts)].map((c) => [c.category_no, c])),
  ]
    .map(([, c]) => c)
    .sort((a, b) => a.category_no - b.category_no);
  const { id, question, notes } = ASK[breakdown];
  return {
    id,
    question,
    caption: `${where} · ${itemsWord(all)} planned for ${year}`,
    takeaway:
      breakdown === "payer"
        ? payerSentence(counts, year)
        : `“${top!.label}” has the most items: ${top!.n_items.toLocaleString("en-PH")} of ${all.toLocaleString("en-PH")}.`,
    columns: [
      { key: "n", label: "Items" },
      { key: "share", label: "Share of items", unit: "%" },
      ...(country ? [{ key: "country", label: "Share in the whole country", unit: "%" }] : []),
    ],
    rows: categories.map((c) => {
      const n = of(counts).find((own) => own.category_no === c.category_no)?.n_items ?? 0;
      const nationwide = country && of(country).find((w) => w.category_no === c.category_no);
      return {
        id: String(c.category_no),
        label: c.label,
        tone: breakdown === "payer" && c.category_no === UNFUNDED ? "low" : "good",
        cells: {
          n,
          share: share(n, all),
          ...(country ? { country: share(nationwide?.n_items ?? 0, wide) } : {}),
        },
        bar: { share: share(n, all) },
      };
    }),
    notes: [...notes, COUNTS, PESOS, PLANS],
  };
}

function yearsFigure(
  counts: readonly LiphCount[],
  where: string,
  plans?: readonly LiphPlan[],
): CardFigure {
  const years = LIPH_YEARS.map((year) => ({
    year,
    n: total(counts, year),
    plans: plans?.filter((p) => inYear(p, year)).length ?? 0,
  }));
  const most = Math.max(...years.map((y) => y.n));
  const none = years.filter((y) => !y.n).map((y) => y.year);
  return {
    id: "years",
    question: "How many items are planned for each year?",
    caption: `${where} · 2026 to 2028`,
    takeaway: plans
      ? `${plansWord(years[0].plans)} of ${plans.length} ${years[0].plans === 1 ? "has" : "have"} items for 2026, and ${years[2].plans} for 2028.`
      : none.length
        ? `The source has no items here for ${none.join(" and ")}.`
        : `The plan has items for all three years.`,
    columns: [
      { key: "n", label: "Items" },
      ...(plans ? [{ key: "plans", label: "Plans with items" }] : []),
    ],
    rows: years.map((y) => ({
      id: String(y.year),
      label: String(y.year),
      tone: "good",
      cells: { n: y.n || "No items", ...(plans ? { plans: y.plans } : {}) },
      bar: y.n ? { share: share(y.n, most) } : undefined,
    })),
    notes: [
      "The bars compare the three years with each other.",
      "Years are not added together: an item that continues is listed again in each year.",
      "A lower count for a later year can mean that encoding is not finished.",
      NO_ITEMS,
    ],
  };
}

function listFigure(
  plans: readonly LiphPlan[],
  regions: ReadonlyMap<string, string>,
  here?: string,
): CardFigure {
  const some = plans.filter((p) => p.years.length).length;
  return {
    id: "plans",
    question: here ? "Which plans in this region have items?" : "Which plans have items?",
    caption: "Listed by region, then name, not by number of items",
    takeaway: `${some} of ${plansWord(plans.length)} ${some === 1 ? "has" : "have"} items for at least one year.`,
    columns: LIPH_YEARS.map((year) => ({
      key: `y${year}`,
      label: `Items for ${year}`,
      empty: "No items",
    })),
    rows: [...plans]
      .sort(
        (a, b) =>
          a.region_code.localeCompare(b.region_code) || a.plan_name.localeCompare(b.plan_name),
      )
      .map((p) => ({
        id: p.geo_code,
        label: p.geo_code === here ? `${p.plan_name} (this place)` : p.plan_name,
        group: regions.get(p.region_code),
        cells: Object.fromEntries(LIPH_YEARS.map((year) => [`y${year}`, inYear(p, year) || null])),
      })),
    notes: [
      "Places are not ranked. Some offices list every medicine, and others list them as one item.",
      NO_ITEMS,
    ],
  };
}

const GROUPS = [
  { key: "items", label: "Has planned items", tone: "good" },
  { key: "none", label: "No items in the source", tone: "none" },
] as const;

export function liphMap(plans: readonly LiphPlan[], shapes: string[]): CardMap {
  return {
    question: "Which places have planned items in the source?",
    places: [...plans]
      .sort((a, b) => a.plan_name.localeCompare(b.plan_name))
      .map((p) => ({ code: p.geo_code, name: p.plan_name, shape: p.node_code ?? undefined })),
    layers: LIPH_YEARS.map((year) => {
      const some = plans.filter((p) => inYear(p, year)).length;
      return {
        key: String(year),
        label: String(year),
        takeaway: `${some} of ${plansWord(plans.length)} ${some === 1 ? "has" : "have"} items for ${year}.`,
        groups: GROUPS,
        results: Object.fromEntries(
          plans.map((p) => [p.geo_code, { group: inYear(p, year) ? "items" : "none" }]),
        ),
      };
    }),
    shapes,
    notes: [
      "The map shows only whether the source has items, not how many, because counts depend on how each office lists them.",
      "Some independent cities have no boundary of their own at this scale. Their results are in the list only.",
    ],
  };
}

const figuresFor = (
  counts: readonly LiphCount[],
  year: number,
  where: string,
  country?: readonly LiphCount[],
) =>
  (["payer", "program", "expense"] as const).map((breakdown) =>
    breakdownFigure(breakdown, counts, year, where, country),
  );
/** The earliest year with items: 2026, unless this plan starts later. */
const firstYear = (counts: readonly LiphCount[]) => LIPH_YEARS.find((y) => total(counts, y));
const measures = (counts: readonly LiphCount[]) => ({
  available: LIPH_YEARS.filter((year) => total(counts, year)).length,
  total: LIPH_YEARS.length,
});

/** The country or one region. Counts of items are added; nothing is ranked or averaged. */
export function liphAreaReading(input: {
  plans: readonly LiphPlan[];
  counts: readonly LiphCount[];
  country?: readonly LiphCount[];
  regions?: ReadonlyMap<string, string>;
  shapes: string[];
  national: boolean;
}): Reading {
  const { plans, counts, country, regions, shapes, national } = input;
  const where = national ? "All plans in the country" : "All plans in this region";
  const areaText = national ? "in the country" : "in this region";
  const year = firstYear(counts);
  const some = year ? plans.filter((p) => inYear(p, year)).length : 0;
  return {
    state: year ? "available" : "partial",
    reason: year ? null : "The source lists the plans here, but has no items in them.",
    sentence: year
      ? `${some} of the ${plansWord(plans.length)} ${areaText} ${some === 1 ? "has" : "have"} items for ${year}. ${payerSentence(counts, year)}`
      : `None of the ${plansWord(plans.length)} ${areaText} has items in the source.`,
    headlines: year
      ? [
          { label: `Plans with items for ${year}`, value: `${some} of ${plans.length}` },
          {
            label: `Items planned for ${year}`,
            value: total(counts, year).toLocaleString("en-PH"),
          },
        ]
      : [],
    figures: regions
      ? [
          ...(year
            ? [...figuresFor(counts, year, where, country), yearsFigure(counts, where, plans)]
            : []),
          listFigure(plans, regions),
        ]
      : [],
    map: regions ? liphMap(plans, shapes) : null,
    hasMap: true,
    measures: measures(counts),
  };
}

export function liphPlaceReading(input: {
  plan: LiphPlan;
  counts: readonly LiphCount[];
  country?: readonly LiphCount[];
  peers?: readonly LiphPlan[];
  regions?: ReadonlyMap<string, string>;
  shapes: string[];
}): Reading {
  const { plan, counts, country, peers, regions, shapes } = input;
  const name = plan.plan_name;
  const year = firstYear(counts);
  const unfunded = year
    ? (counts.find(
        (c) => c.plan_year === year && c.breakdown === "payer" && c.category_no === UNFUNDED,
      )?.n_items ?? 0)
    : 0;
  return {
    state: year ? "available" : "partial",
    reason: year
      ? null
      : "The source has a plan record for this place, but no items in it. This does not mean that the place has no plan: its items may be missing from the source.",
    sentence: year
      ? `${name} lists ${itemsWord(total(counts, year))} for ${year}. ${payerSentence(counts, year)}`
      : `${name} has no planned items in the source.`,
    headlines: year
      ? [
          {
            label: `Items planned for ${year}`,
            value: total(counts, year).toLocaleString("en-PH"),
          },
          {
            label: "Items with no funding source yet",
            value: unfunded.toLocaleString("en-PH"),
            note: `Of the items for ${year}`,
          },
        ]
      : [],
    figures: [
      ...(year && country
        ? [...figuresFor(counts, year, name, country), yearsFigure(counts, name)]
        : []),
      ...(peers && regions ? [listFigure(peers, regions, plan.geo_code)] : []),
    ],
    map: peers ? liphMap(peers, shapes) : null,
    hasMap: true,
    measures: measures(counts),
  };
}
