/**
 * The deeper charts of Health services with BHW_ANALYTICS_FHSIS on: leading causes, age and sex, staff and
 * every area. Above all, that none of them brings the ages 10 to 14 of a city or municipality closer.
 */
import { DEFINITIONS, MORBIDITY, PLACES, ROWS } from "./made-up-fhsis";
import type { ReactNode } from "react";
import { prerender } from "react-dom/static";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { GET } from "@/app/api/export/dashboard/route";
import HealthServicesArea from "@/app/health-services/[geoLevel]/[geoCode]/page";
import Morbidity from "@/app/health-services/morbidity/[indicator]/[geoCode]/page";
import HealthServices from "@/app/health-services/page";
import {
  FHSIS_OVER_100_NOTE,
  getFhsisArea,
  getFhsisBreakdowns,
  getFhsisSpread,
  isAboutAge10to14,
} from "@/lib/db/fhsis";
import type { GeoLevel } from "@/lib/filters/schema";
import {
  fhsisAgePyramid,
  fhsisSpread,
  fhsisStaffBars,
  isCityOrMunicipality,
  opensGroups,
} from "@/lib/health-services/depth-charts";

// Two places the source files among the provinces that are a city and a municipality, with everything
// Province One has; and an indicator that is itself about ages 10 to 14, with a value for each place.
const BIRTHS = "vital_births_10_14";
const HUC = "02999";
const PATEROS = "02998";
const add = (geoCode: string, geoName: string) => {
  PLACES.push({ geoCode, geoLevel: "province", geoName, incomeClass: null });
  ROWS.push(
    ...ROWS.filter((r) => r.geo_code === "01028").map((r) => ({ ...r, geo_code: geoCode })),
  );
};
add(HUC, "CITY OF MADE UP (HUC)");
add(PATEROS, "PATEROS");
DEFINITIONS.push({
  ...DEFINITIONS.find((d) => d.indicator_key === "vital_births")!,
  indicator_key: BIRTHS,
  label: "Adolescent births, mothers aged 10–14",
});
ROWS.push(
  ...ROWS.filter((r) => r.indicator_key === "vital_births").map((r) => ({
    ...r,
    indicator_key: BIRTHS,
    numerator: 6666,
  })),
);
// Fully immunised children by sex and by age, so that both headings are drawn: one group has no rate.
for (const [breakdown, rate_pct] of [
  ["male", 61],
  ["female", 62],
  ["10-14", 63],
  ["15-19", null],
] as const)
  ROWS.push(
    ...ROWS.filter((r) => r.indicator_key === "fic" && r.breakdown === "total").map((r) => ({
      ...r,
      breakdown,
      rate_pct,
      numerator: breakdown === "10-14" ? 5555 : 700,
      over_100: false,
    })),
  );

const html = async (node: ReactNode) =>
  (await new Response((await prerender(node)).prelude).text())
    .replaceAll("<!-- -->", "")
    .replaceAll("&amp;", "&");
type Query = Record<string, string>;
const area = async (geoLevel: GeoLevel, geoCode: string, query: Query = {}) =>
  html(
    geoLevel === "national"
      ? await HealthServices({ searchParams: Promise.resolve(query) })
      : await HealthServicesArea({
          params: Promise.resolve({ geoLevel, geoCode }),
          searchParams: Promise.resolve(query),
        }),
  );
const disease = async (geoCode: string) =>
  html(await Morbidity({ params: Promise.resolve({ indicator: MORBIDITY, geoCode }) }));
const file = (figure: string, geoLevel: string, geoCode: string, rest = "", format = "csv") =>
  GET(
    new Request(
      `http://localhost/api/export/dashboard?figure=${figure}&geoLevel=${geoLevel}&geoCode=${geoCode}${rest}&format=${format}`,
    ),
  );
const section = (page: string, heading: string) => {
  const from = page.indexOf(`<section aria-labelledby="${heading}"`);
  expect(from, heading).toBeGreaterThan(0);
  const to = page.indexOf("<section aria-labelledby=", from + 20);
  return page.slice(from, to < 0 ? undefined : to);
};
const CITIES = [
  ["a municipality", "citymun", "0102801"],
  ["an independent city", "province", HUC],
  ["Pateros", "province", PATEROS],
] as const;

beforeEach(() => vi.stubEnv("BHW_ANALYTICS_FHSIS", "on"));
afterEach(() => vi.unstubAllEnvs());

describe("ages 10 to 14 of cities and municipalities", () => {
  it("knows a city or municipality at whichever level it stands", () => {
    const at = (geoName: string, geoLevel: GeoLevel = "province") =>
      isCityOrMunicipality({ geoName, geoLevel });
    expect(at("ANYWHERE", "citymun")).toBe(true);
    expect(at("CITY OF BAGUIO (HUC)")).toBe(true);
    expect(at("PATEROS")).toBe(true);
    expect(at("BENGUET")).toBe(false);
    expect(at("NATIONAL CAPITAL REGION (NCR)", "region")).toBe(false);
  });
  it.each(CITIES)(
    "has the same page for a disease as with the switch off: %s",
    async (...[, , code]) => {
      const on = await disease(code);
      expect(on).toContain("8,881");
      expect(on).not.toContain("<svg");
      vi.stubEnv("BHW_ANALYTICS_FHSIS", "off");
      expect(on).toBe(await disease(code));
    },
  );
  it("opens a headline measure's groups only where the area is neither", async () => {
    const fic = (await getFhsisArea("01028", "province"))!.indicators.find(
      (i) => i.indicator_key === "fic",
    )!;
    const opens = (code: string) =>
      opensGroups(
        PLACES.find((p) => p.geoCode === code)!,
        fic,
      );
    expect(["PH", "01", "01028"].map(opens)).toEqual([true, true, true]);
    expect(["0102801", HUC, PATEROS].map(opens)).toEqual([false, false, false]);
  });
  it.each(CITIES)("keeps every group closed, with no new file: %s", async (_, level, code) => {
    for (const [program, mark] of [
      ["immunization", "5,555"],
      ["maternal", "7,777"],
    ]) {
      const page = await area(level, code, { program });
      const groups = section(page, "breakdowns-heading");
      expect(groups).toContain(mark);
      expect(groups).not.toMatch(/<details[^>]*open|data-testid="groups-|data-slide-active/);
      // Nothing of them stands before the first closed block.
      expect(groups.slice(0, groups.indexOf("<details"))).not.toContain(mark);
      expect(page.replace(groups, "")).not.toContain(mark);
      expect(page).not.toMatch(/fhsis-groups|fhsis-ages/);
    }
    for (const [name, key] of [
      ["fhsis-ages", MORBIDITY],
      ["fhsis-groups", "fic"],
      ["fhsis-groups", "anc4"],
    ])
      expect((await file(name, level, code, `&indicator=${key}`)).status).toBe(404);
  });
  it("puts no areas together for an indicator that is itself about them", async () => {
    expect(DEFINITIONS.filter(isAboutAge10to14).map((d) => d.indicator_key)).toEqual([BIRTHS]);
    for (const [level, code] of [
      ["national", "PH"],
      ["region", "01"],
      ["province", "01028"],
    ] as const) {
      expect(await getFhsisSpread(code, level, BIRTHS)).toEqual([]);
      const page = await area(level, code, { compare: BIRTHS });
      expect(page).toContain("is not drawn for ages 10 to 14");
      expect(page).not.toContain("figure=fhsis-spread");
      expect((await file("fhsis-spread", level, code, `&indicator=${BIRTHS}`)).status).toBe(404);
    }
  });
  it("knows the real keys and labels of those indicators", () => {
    const about = (indicator_key: string, label = "") => isAboutAge10to14({ indicator_key, label });
    expect(about("vital_births_10_14")).toBe(true);
    expect(about("vital_births_under10")).toBe(true);
    expect(about("x", "Live births to mothers younger than 10 years")).toBe(true);
    expect(about("x", "Mothers aged 10–14")).toBe(true);
    expect(about("infect_deworm_10_19", "Adolescents aged 10–19 years")).toBe(false);
    expect(about("vax_hepb_late", "Hepatitis B after 24 hours up to 14 days")).toBe(false);
  });
});

describe("leading causes", () => {
  it("puts causes in order of their rate beside the larger areas, on every program", async () => {
    for (const program of ["immunization", "morbidity"]) {
      const causes = section(await area("province", "01028", { program }), "causes-heading");
      expect(causes).toContain("Every disease with a rate");
      expect(causes).toContain("These are case reports, not unique patients.");
      expect(causes).toContain("for every 100,000 people");
      expect(causes).toMatch(/<th[^>]*>REGION I<\/th>/);
      const rates = [...causes.matchAll(/<td[^>]*>([\d.]+) per 100,000/g)].map((m) => Number(m[1]));
      const own = rates.filter((_, i) => i % 3 === 0);
      expect(own).toHaveLength(3);
      expect(own).toEqual(own.toSorted((a, b) => b - a));
    }
  });
  it("draws the diseases once: their program has no second bar chart of them", async () => {
    const page = await area("region", "01", { program: "morbidity" });
    expect(section(page, "indicators-heading")).not.toContain("figure=fhsis-program");
    expect(page).toContain('href="#causes-heading"');
  });
  it("is absent where nothing was reported, and never says 0", async () => {
    expect(await area("region", "03")).not.toContain("causes-heading");
    expect((await file("fhsis-causes", "region", "03")).status).toBe(404);
  });
  it("gives every disease in its file, with the area's own words for a missing rate", async () => {
    const csv = await (await file("fhsis-causes", "region", "01")).text();
    for (const key of ["morb_flu", "morb_dengue", MORBIDITY])
      expect(csv).toContain(`Label of ${key}`);
    expect(csv).toContain("do not add them");
  });
});

describe("a disease's age and sex", () => {
  it.each(["PH", "01", "01028"])(
    "is a pyramid at %s, with all 50 numbers in the table",
    async (code) => {
      const page = await disease(code);
      expect(page).toContain('data-testid="morbidity-analytics"');
      expect(page).toContain("<svg");
      // The source's own both-sexes number, a real zero, and a count it left out.
      expect(page).toContain("17,763");
      const newborn = /<th scope="row"[^>]*>0–6 days<\/th>(.*?)<\/tr>/.exec(page)![1];
      expect([...newborn.matchAll(/<td[^>]*>([^<]*)/g)].map((m) => m[1])).toEqual([
        "0",
        "Not reported",
        "0",
      ]);
      expect(page.match(/<td/g)).toHaveLength(17 * 3);
    },
  );
  it("draws no bar for a count the source left out, and says so", async () => {
    const region = PLACES.find((p) => p.geoCode === "01")!;
    const groups = await getFhsisBreakdowns("01", "region", MORBIDITY);
    const newborn = fhsisAgePyramid(region, groups!)!.chart.rows.at(-1)!;
    expect(newborn).toMatchObject({ left: 0, right: null });
    expect(newborn.tip).toContain("female not reported");
  });
  it("keeps every sentence of the page it takes the place of", async () => {
    const text = (markup: string) => markup.replace(/<[^>]*>/g, "").replace(/\s+/g, " ");
    const on = text(await disease("01"));
    vi.stubEnv("BHW_ANALYTICS_FHSIS", "off");
    const off = await disease("01");
    const paragraphs = [...off.matchAll(/<p[ >][\s\S]*?<\/p>/g)].map(([p]) => text(p));
    expect(paragraphs.length).toBeGreaterThanOrEqual(5);
    for (const paragraph of paragraphs) expect(on).toContain(paragraph);
  });
  it("stays as it was where nothing was published", async () => {
    expect(await disease("03")).toContain("No separate morbidity breakdown was published");
    expect((await file("fhsis-ages", "region", "03", `&indicator=${MORBIDITY}`)).status).toBe(404);
  });
  it("is a long sheet in its file, and only for a disease", async () => {
    const csv = await (await file("fhsis-ages", "region", "01", `&indicator=${MORBIDITY}`)).text();
    expect(csv).toMatch(/10–14 years"?,"?Male"?,"?8881/);
    expect(csv).toMatch(/0–6 days"?,"?Female"?,"?Not reported/);
    expect((await file("fhsis-ages", "region", "01", "&indicator=fic")).status).toBe(404);
    expect((await file("fhsis-groups", "region", "01", `&indicator=${MORBIDITY}`)).status).toBe(
      404,
    );
  });
});

describe("the groups of a headline measure", () => {
  it("stand open, sexes apart from ages, and say when a group has no rate", async () => {
    const groups = section(await area("region", "01"), "breakdowns-heading");
    const open = groups.slice(groups.indexOf('data-testid="groups-fic"'));
    expect(open).toMatch(/>Sex<\/text>[\s\S]*>Age group<\/text>/);
    expect(open).toContain("No rate; count 700");
    expect(open).toContain("two views of the same services");
    expect(open).toContain("Groups overlap; do not add them.");
    expect(open).toContain("Denominator of fic");
  });
});

describe("staff", () => {
  const row = (cadre: string, lgu: number | null, doh: number | null, total: number | null) => ({
    cadre,
    lgu_hired: lgu,
    doh_hired: doh,
    total,
  });
  it("draws the source's total, never one it worked out", () => {
    const staff = fhsisStaffBars([
      row("nurse", 5, 2, 9),
      row("physician", null, 2, 20),
      row("dentist", 1, 1, null),
      row("midwife", 0, 0, 0),
    ])!;
    expect(staff.chart.rows.map((r) => r.text)).toEqual(["20", "9", "0", "Total not reported"]);
    // Half a split is no split: the whole bar is hatched.
    expect(staff.chart.rows[0].parts).toEqual([{ value: 20, fill: "hatch" }]);
    expect(staff.notes).toHaveLength(1);
    expect(staff.notes[0]).toContain("not the sum of its two parts");
  });
  it("has no chart without a total, and nothing to explain when the parts add up", () => {
    expect(fhsisStaffBars([row("nurse", 1, null, null)])).toBeNull();
    expect(fhsisStaffBars([row("nurse", 1, 1, 2)])!.notes).toEqual([]);
  });
});

describe("every area", () => {
  it("counts the areas with a value, and the ones over 100% apart from the scale", async () => {
    const page = section(await area("region", "01"), "areas-heading");
    expect(page).toContain("Provinces and HUCs: 2 of 2");
    expect(page).toContain("+1 over 100%†");
    expect(page).toContain("This is not a ranking.");
    expect(page).toContain("112.4%†");
    const drawing = await (
      await file("fhsis-spread", "region", "01", "&indicator=fic", "svg")
    ).text();
    expect(drawing).toContain(FHSIS_OVER_100_NOTE.slice(0, 40));
  });
  it("places no area over 100% on the scale", async () => {
    const region = PLACES.find((p) => p.geoCode === "01")!;
    const fic = (await getFhsisArea("01", "region"))!.indicators.find(
      (i) => i.indicator_key === "fic",
    )!;
    const spread = await getFhsisSpread("01", "region", "fic");
    const { chart } = fhsisSpread(region, fic, { larger: [], siblings: [] }, spread!)!;
    expect(chart.rows[0].values).toHaveLength(1);
    expect(Math.max(...chart.rows.flatMap((row) => row.values))).toBeLessThanOrEqual(100);
  });
  it("names a level where nobody reported, and an area without a value in the file", async () => {
    const csv = await (await file("fhsis-spread", "national", "PH", "&indicator=fic")).text();
    expect(csv).toMatch(/region"?,"?REGION III"?,"?Not reported/);
    expect(csv).toContain("Not a ranking of areas.");
    expect(csv).toContain("Town B");
    expect(csv).not.toMatch(/average|mean|median/i);
  });
  it("reads totals only, inside the place only", async () => {
    const spread = await getFhsisSpread("01", "region", "anc4");
    expect(spread!.map((s) => [s.level, s.areas.map((a) => a.geoCode)])).toEqual([
      ["province", ["01028", "01029"]],
      ["citymun", ["0102801", "0102802"]],
    ]);
    expect(JSON.stringify(spread)).not.toMatch(/7777|77\.7/);
    expect(await getFhsisSpread("0102801", "citymun", "anc4")).toEqual([]);
    expect(await getFhsisSpread("01", "region", "no_such")).toBeNull();
  });
});

it("gives every file it links to, on each kind of page", async () => {
  const pages = await Promise.all([
    area("national", "PH", { compare: "tb_tsr_dstb" }),
    area("region", "01"),
    area("province", HUC),
    disease("01"),
  ]);
  const links = new Set(
    pages.flatMap((page) =>
      [...page.matchAll(/href="([^"]*\/api\/export\/dashboard\?[^"]+)"/g)].map((m) => m[1]),
    ),
  );
  for (const name of ["causes", "groups", "spread", "staff", "ages"])
    expect([...links].filter((l) => l.includes(`fhsis-${name}`)).length, name).toBeGreaterThan(5);
  const answers = await Promise.all(
    [...links].map(async (link) => [
      link,
      (await GET(new Request(new URL(link, "http://localhost")))).status,
    ]),
  );
  expect(answers.filter(([, status]) => status !== 200)).toEqual([]);
}, 120_000);

it("has none of its files while the switch is off", async () => {
  vi.stubEnv("BHW_ANALYTICS_FHSIS", "off");
  vi.stubEnv("BHW_VISUALS_DASHBOARDS", "on");
  for (const name of ["causes", "ages", "groups", "spread", "staff"])
    expect((await file(`fhsis-${name}`, "region", "01", "&indicator=fic")).status).toBe(400);
});
