import { beforeEach, describe, expect, it, vi } from "vitest";
import {
  fhsisCaption,
  fhsisPeriodLabel,
  fhsisRateLabel,
  toFhsisIndicator,
  workforceRatio,
  sortFhsisChildren,
  isFhsisLevel,
  getFhsisArea,
  getFhsisChildren,
  getFhsisScorecard,
  FHSIS_SCORECARD_KEYS,
  getFhsisBreakdowns,
  fhsisBreakdownLabel,
  fhsisLimitedGeography,
  fhsisPrograms,
  fhsisProgramHref,
  orderFhsisProgramIndicators,
  resolveFhsisProgram,
  type IndicatorDefinition,
  type IndicatorRow,
} from "./fhsis";

const mocks = vi.hoisted(() => ({ from: vi.fn(), id: vi.fn(), children: vi.fn() }));
vi.mock("./supabase", () => ({ createSupabaseServerClient: () => ({ from: mocks.from }) }));
vi.mock("./dataset", () => ({
  DATASET_SLUGS: { fhsis: "fhsis-2025" },
  getDatasetIdBySlug: mocks.id,
}));
vi.mock("./geo", () => ({ getChildGeos: mocks.children }));
const definition: IndicatorDefinition = {
  indicator_key: "fic",
  program_area: "immunization",
  label: "FIC",
  numerator_def: "Fully immunised children",
  denominator_def: "Projected eligible children",
  unit: "percent (0-100, may exceed)",
  source_workbook: "synthetic.xlsx",
  uuc_criterion_d: true,
};
const row: IndicatorRow = {
  id: 1,
  dataset_id: 12,
  geo_code: "PH",
  geo_level: "national",
  indicator_key: "fic",
  breakdown: "total",
  numerator_exact: null,
  denominator_exact: null,
  numerator: 0,
  denominator: 100,
  rate_pct: 0,
  over_100: false,
  source_psgc: null,
  source_area_name: null,
};
function query(data: unknown, error: unknown = null) {
  const q = {
    data,
    error,
    select: vi.fn(),
    eq: vi.fn(),
    neq: vi.fn(),
    not: vi.fn(),
    order: vi.fn(),
    in: vi.fn(),
    limit: vi.fn(),
    range: vi.fn(),
  };
  for (const fn of [q.select, q.eq, q.neq, q.not, q.order, q.in, q.limit, q.range])
    fn.mockReturnValue(q);
  return q;
}
beforeEach(() => {
  vi.clearAllMocks();
  mocks.id.mockResolvedValue(12);
  mocks.children.mockResolvedValue([]);
});
describe("FHSIS interpretation", () => {
  it("shows confirmed composite rates as undefined for zero or missing denominators, retaining counts", () => {
    for (const indicator_key of [
      "ncd_cervical_lesions",
      "infect_schisto_treated",
      "ncd_60plus_assessed",
      "ncd_60plus_htn",
      "ncd_60plus_dm",
    ]) {
      const def = { ...definition, indicator_key };
      const value = toFhsisIndicator(def, { ...row, numerator: 3, denominator: 0 });
      expect(fhsisRateLabel(value)).toBe("Not defined (zero denominator)");
      expect(value.numerator).toBe(3);
      expect(fhsisRateLabel(toFhsisIndicator(def, { ...row, denominator: null }))).toBe(
        "Not defined (denominator missing)",
      );
      expect(fhsisRateLabel(toFhsisIndicator(def, row))).toBe("0%");
      expect(
        fhsisRateLabel(toFhsisIndicator(def, { ...row, denominator: null, rate_pct: null })),
      ).toBe("Rate not reported");
      expect(fhsisRateLabel(toFhsisIndicator(def))).toBe("Not reported in 2025");
    }
  });
  it("labels population-per-unit ratios and does not present zero-unit ratios as zero population", () => {
    const ratio = { ...definition, unit: "persons per rural health unit" };
    expect(
      fhsisRateLabel(toFhsisIndicator(ratio, { ...row, rate_pct: 1234.5, over_100: true })),
    ).toBe("1,234.5 persons per rural health unit");
    expect(fhsisRateLabel(toFhsisIndicator(ratio, { ...row, denominator: 0, rate_pct: 0 }))).toBe(
      "Not defined (zero units)",
    );
    expect(fhsisRateLabel(toFhsisIndicator(ratio, { ...row, denominator: 5, rate_pct: 0 }))).toBe(
      "0 persons per rural health unit",
    );
    expect(fhsisLimitedGeography("demo_population")).toBe(false);
    expect(fhsisLimitedGeography("demo_households")).toBe(false);
    expect(fhsisLimitedGeography("demo_rhu")).toBe(true);
  });
  it("keeps birth and mortality scales distinct from coverage percentages", () => {
    for (const [unit, suffix] of [
      ["births per 1,000 age-group population", " per 1,000 age-group population"],
      ["deaths per 1,000 live births", " per 1,000 live births"],
      ["deaths per 100,000 live births", " per 100,000 live births"],
    ]) {
      const value = toFhsisIndicator(
        { ...definition, unit },
        { ...row, rate_pct: 120, over_100: true },
      );
      expect(fhsisRateLabel(value)).toBe(`120${suffix}`);
      expect(value.over100).toBe(false);
    }
    expect(fhsisBreakdownLabel("age:29d-11m:female")).toBe("29 days–11 months, female");
    expect(fhsisBreakdownLabel("age:60plus:total")).toBe("60 years and above, both sexes");
  });
  it("prefers precise source values, including zero, without rounding to legacy integers", () => {
    const actual = toFhsisIndicator(definition, {
      ...row,
      numerator: 12,
      numerator_exact: 0,
      denominator_exact: 12.375,
    });
    expect(actual.numerator).toBe(0);
    expect(actual.denominator).toBe(12.375);
  });
  it("identifies quarterly sources separately from annual indicators", () => {
    expect(fhsisPeriodLabel("anc8")).toBe("Q3–Q4 2025");
    expect(fhsisPeriodLabel("water_basic")).toBe("Q4 2025");
    expect(fhsisPeriodLabel("sanitation_basic")).toBe("Q4 2025");
    expect(fhsisPeriodLabel("fic")).toBe("Annual 2025");
  });
  it("distinguishes zero, an absent row and a reported row without a rate", () => {
    expect(fhsisRateLabel(toFhsisIndicator(definition, row))).toBe("0%");
    expect(fhsisRateLabel(toFhsisIndicator(definition))).toBe("Not reported in 2025");
    const partial = toFhsisIndicator(definition, { ...row, numerator: 23, rate_pct: null });
    expect(fhsisRateLabel(partial)).toBe("Rate not reported");
    expect(partial.numerator).toBe(23);
  });
  it("retains overshoots, including when the source flag was missing", () => {
    expect(fhsisRateLabel(toFhsisIndicator(definition, { ...row, rate_pct: 2233 }))).toBe(
      "2,233%†",
    );
  });
  it("never labels a TB notification rate as excess percentage coverage", () => {
    const tb = toFhsisIndicator(
      { ...definition, unit: "cases per 100,000 population" },
      { ...row, rate_pct: 350, over_100: true },
    );
    expect(fhsisRateLabel(tb)).toBe("350 per 100,000");
    expect(fhsisRateLabel({ ...tb, rate: 0.126738, unit: "cases per 10,000 population" })).toBe(
      "0.127 per 10,000",
    );
    expect(fhsisRateLabel({ ...tb, rate: 0.0063067, unit: "percent (0-100, may exceed)" })).toBe(
      "0.00631%",
    );
    expect(tb.over100).toBe(false);
  });
  it("uses the indicator's denominator in the caption", () => {
    expect(fhsisCaption(toFhsisIndicator(definition, row), "Example town")).toContain(
      "Denominator N = 100: Projected eligible children",
    );
    expect(fhsisCaption(toFhsisIndicator(definition), "Example town")).toContain(
      "N = not reported",
    );
  });
  it("does not invent workforce ratios for missing/suppressed counts or zero staff", () => {
    expect(workforceRatio(null, 10)).toBeNull();
    expect(workforceRatio(100, null)).toBeNull();
    expect(workforceRatio(100, 0)).toBeNull();
    expect(workforceRatio(0, 10)).toBe(0);
    expect(workforceRatio(100, 10)).toBe(10);
  });
  it("sorts real zero coverage first and missing coverage last without mutating input", () => {
    const children = [null, 120, 0, 50].map((rate, index) => ({
      geoCode: `${index}`,
      geoLevel: "region" as const,
      geoName: `Area ${index}`,
      incomeClass: null,
      indicator: toFhsisIndicator(
        definition,
        rate === null ? undefined : { ...row, rate_pct: rate },
      ),
    }));
    expect(sortFhsisChildren(children).map((c) => c.indicator.rate)).toEqual([0, 50, 120, null]);
    expect(children[0].indicator.rate).toBeNull();
  });
  it("ranks case rates and counts highest first, still with missing values last", () => {
    const perCapita = { ...definition, unit: "cases per 100,000 population" };
    const children = [null, 12, 40].map((rate, index) => ({
      geoCode: `${index}`,
      geoLevel: "region" as const,
      geoName: `Area ${index}`,
      incomeClass: null,
      indicator: toFhsisIndicator(
        perCapita,
        rate === null ? undefined : { ...row, rate_pct: rate },
      ),
    }));
    expect(sortFhsisChildren(children).map((c) => c.indicator.rate)).toEqual([40, 12, null]);
  });
  it("permits only the three drill-down levels", () => {
    expect(["region", "province", "citymun"].every(isFhsisLevel)).toBe(true);
    expect(isFhsisLevel("barangay")).toBe(false);
    expect(isFhsisLevel("national")).toBe(false);
  });
});
describe("FHSIS read boundary", () => {
  it("scopes facts to the FHSIS dataset, geography and total breakdown", async () => {
    const facts = query([row]),
      workforce = query([]);
    mocks.from.mockImplementation((table: string) =>
      table === "ref_fhsis_indicator"
        ? query([definition])
        : table === "fact_fhsis_indicator"
          ? facts
          : workforce,
    );
    const area = await getFhsisArea("PH", "national");
    expect(mocks.id).toHaveBeenCalledWith("fhsis-2025");
    for (const args of [
      ["dataset_id", 12],
      ["geo_code", "PH"],
      ["geo_level", "national"],
      ["breakdown", "total"],
    ])
      expect(facts.eq).toHaveBeenCalledWith(...args);
    expect(workforce.neq).toHaveBeenCalledWith("cadre", "bhw");
    expect(area?.indicators[0].rate).toBe(0);
  });
  it("a successful empty result means not reported, while a failed read is unavailable", async () => {
    mocks.from.mockImplementation((table: string) => {
      if (table === "ref_fhsis_indicator") return query([definition]);
      const q = query([]);
      q.limit.mockReturnValue(query([{ id: 99 }]));
      return q;
    });
    expect((await getFhsisArea("PH", "national"))?.indicators[0].reported).toBe(false);
    mocks.from.mockImplementation((table: string) =>
      table === "ref_fhsis_indicator" ? query([definition]) : query(null, { message: "timeout" }),
    );
    expect(await getFhsisArea("PH", "national")).toBeNull();
  });
  it("does not claim nationwide non-reporting when no public total rows are available", async () => {
    mocks.from.mockImplementation((table: string) =>
      query(table === "ref_fhsis_indicator" ? [definition] : []),
    );
    expect(await getFhsisArea("PH", "national")).toBeNull();
  });

  it("includes children with no FIC report rather than dropping them", async () => {
    mocks.children.mockResolvedValue([
      { geoCode: "01", geoLevel: "region", geoName: "Example region", incomeClass: null },
    ]);
    const facts = query([]);
    mocks.from.mockImplementation((table: string) =>
      table === "ref_fhsis_indicator" ? query([definition]) : facts,
    );
    const children = await getFhsisChildren("PH", "national");
    expect(children).toHaveLength(1);
    expect(children?.[0].indicator.reported).toBe(false);
    expect(facts.eq).toHaveBeenCalledWith("indicator_key", "fic");
    expect(facts.eq).toHaveBeenCalledWith("breakdown", "total");
  });
});

describe("FHSIS scorecard", () => {
  const region = { geoCode: "01", geoLevel: "region", geoName: "Region I", incomeClass: null };
  const readWith = (facts: ReturnType<typeof query>) =>
    mocks.from.mockImplementation((table: string) =>
      table === "ref_fhsis_indicator" ? query([definition]) : facts,
    );
  it("reads totals only, and keeps a place and a measure with no row as missing", async () => {
    mocks.children.mockResolvedValue([region, { ...region, geoCode: "02", geoName: "Region II" }]);
    const facts = query([{ ...row, geo_code: "01", rate_pct: 0 }]);
    readWith(facts);
    const rows = await getFhsisScorecard("PH", "national");
    expect(rows?.map((r) => [r.geoCode, r.indicators[0].reported, r.indicators[0].rate])).toEqual([
      ["01", true, 0],
      ["02", false, null],
    ]);
    // Only what the dictionary defines: no invented measure.
    expect(rows?.[0].indicators).toHaveLength(1);
    expect(facts.eq).toHaveBeenCalledWith("breakdown", "total");
    expect(facts.eq).toHaveBeenCalledWith("geo_level", "region");
    expect(facts.in).toHaveBeenCalledWith("indicator_key", [...FHSIS_SCORECARD_KEYS]);
  });
  it("does not return a partial scorecard after a later page fails", async () => {
    mocks.children.mockResolvedValue([region]);
    const facts = query([]);
    facts.range
      .mockReturnValueOnce(query(Array.from({ length: 500 }, () => ({ ...row, geo_code: "01" }))))
      .mockReturnValueOnce(query(null, { message: "failed" }));
    readWith(facts);
    expect(await getFhsisScorecard("PH", "national")).toBeNull();
    expect(facts.range).toHaveBeenLastCalledWith(500, 999);
  });
  it("asks nothing for a place with no areas under it", async () => {
    expect(await getFhsisScorecard("0102801", "citymun")).toEqual([]);
    expect(mocks.from).not.toHaveBeenCalled();
  });
});

describe("FHSIS age and sex breakdowns", () => {
  it("retains source groups and counts without inventing sex-specific rates", async () => {
    const facts = query([
      { ...row, breakdown: "male", numerator_exact: 8, denominator: null, rate_pct: null },
    ]);
    mocks.from.mockImplementation((table: string) =>
      table === "ref_fhsis_indicator" ? query([definition]) : facts,
    );
    const result = await getFhsisBreakdowns("PH", "national");
    expect(result?.[0].breakdown).toBe("male");
    expect(result?.[0].numerator).toBe(8);
    expect(result?.[0].rate).toBeNull();
    expect(facts.neq).toHaveBeenCalledWith("breakdown", "total");
    expect(facts.eq).toHaveBeenCalledWith("geo_code", "PH");
    expect(facts.eq).toHaveBeenCalledWith("geo_level", "national");
    expect(facts.eq).toHaveBeenCalledWith("dataset_id", 12);
  });
  it("does not return a partial list after a later page fails", async () => {
    const facts = query([]);
    facts.range
      .mockReturnValueOnce(
        query(Array.from({ length: 500 }, () => ({ ...row, breakdown: "male" }))),
      )
      .mockReturnValueOnce(query(null, { message: "failed" }));
    mocks.from.mockImplementation((table: string) =>
      table === "ref_fhsis_indicator" ? query([definition]) : facts,
    );
    expect(await getFhsisBreakdowns("PH", "national")).toBeNull();
    expect(facts.range).toHaveBeenLastCalledWith(500, 999);
  });
  it("labels counts, age groups and limited geography explicitly", () => {
    expect(fhsisBreakdownLabel("10-14")).toBe("Age 10–14");
    expect(
      fhsisRateLabel(
        toFhsisIndicator({ ...definition, unit: "count" }, { ...row, rate_pct: null }),
      ),
    ).toBe("Count only");
    expect(fhsisLimitedGeography("maternal_hepb_screened")).toBe(true);
    expect(fhsisLimitedGeography("infect_leprosy_new")).toBe(true);
    expect(fhsisLimitedGeography("fp_end_total")).toBe(true);
    expect(fhsisPeriodLabel("fp_demand_q4")).toBe("Q4 2025");
    expect(fhsisPeriodLabel("fp_begin_total")).toBe("Beginning of 2025");
    expect(fhsisPeriodLabel("fp_end_total")).toBe("End of 2025");
    expect(fhsisPeriodLabel("ncd_dec_60plus_htn_total")).toBe("December 2025");
    expect(fhsisLimitedGeography("ncd_senior_ppv")).toBe(true);
    expect(fhsisLimitedGeography("ncd_20_59_assessed")).toBe(false);
    expect(fhsisLimitedGeography("ncd_60plus_assessed")).toBe(false);
    expect(fhsisLimitedGeography("oral_infant_first")).toBe(true);
    expect(fhsisLimitedGeography("school_hpv1")).toBe(true);
    expect(fhsisLimitedGeography("child_ors")).toBe(true);
    expect(fhsisLimitedGeography("nutrition_mam_cured")).toBe(true);
    expect(fhsisLimitedGeography("vax_opv1_0_12m")).toBe(false);
  });
});

it("loads one morbidity disease on demand and excludes its age grid from overview", async () => {
  const defs = query([{ ...definition, indicator_key: "morb_01_001", program_area: "morbidity" }]);
  const facts = query([{ ...row, indicator_key: "morb_01_001", breakdown: "age:1-4:total" }]);
  mocks.from.mockImplementation((table: string) =>
    table === "ref_fhsis_indicator" ? defs : facts,
  );
  const result = await getFhsisBreakdowns("PH", "national", "morb_01_001");
  expect(result).toHaveLength(1);
  expect(facts.eq).toHaveBeenCalledWith("indicator_key", "morb_01_001");
  expect(facts.not).not.toHaveBeenCalled();
  await getFhsisBreakdowns("PH", "national");
  expect(facts.not).toHaveBeenCalledWith("indicator_key", "like", "morb_%");
});

describe("program areas", () => {
  const rows = [
    { program_area: "ncd", reported: true },
    { program_area: "immunization", reported: false },
    { program_area: "new_area", reported: true },
    { program_area: "ncd", reported: false },
  ];
  it("orders known programs first, keeps unknown ones last, and counts what is reported", () => {
    expect(fhsisPrograms(rows)).toEqual([
      { key: "immunization", label: "Immunisation", total: 1, reported: 0 },
      { key: "ncd", label: "Chronic disease", total: 2, reported: 1 },
      { key: "new_area", label: "New area", total: 1, reported: 1 },
    ]);
  });
  it("honours a known requested program and otherwise opens the first one with reports", () => {
    const programs = fhsisPrograms(rows);
    expect(resolveFhsisProgram("immunization", programs)).toBe("immunization");
    expect(resolveFhsisProgram("bogus", programs)).toBe("ncd");
    expect(resolveFhsisProgram(undefined, programs)).toBe("ncd");
    expect(resolveFhsisProgram(undefined, [])).toBeNull();
  });
  it("builds program links that keep the indicator toggle and the anchor", () => {
    expect(fhsisProgramHref("national", "PH", "ncd")).toBe("/health-services?program=ncd");
    expect(
      fhsisProgramHref("citymun", "0102801", "tb", { showAll: true, hash: "indicators-heading" }),
    ).toBe("/health-services/citymun/0102801?program=tb&indicators=all#indicators-heading");
  });
  it("lists diseases highest case rate first with missing rates last, and leaves others alone", () => {
    const items = [{ rate: 5 }, { rate: null }, { rate: 40 }, { rate: null }, { rate: 0 }];
    expect(orderFhsisProgramIndicators("morbidity", items).map((i) => i.rate)).toEqual([
      40,
      5,
      0,
      null,
      null,
    ]);
    expect(orderFhsisProgramIndicators("ncd", items)).toBe(items);
  });
});
