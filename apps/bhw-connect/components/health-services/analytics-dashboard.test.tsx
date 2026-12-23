/** The Health services page with BHW_ANALYTICS_FHSIS on: what it shows, what it must never show, its files. */
import { ROWS, reads } from "./made-up-fhsis";
import type { ReactNode } from "react";
import { prerender } from "react-dom/static";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { GET } from "@/app/api/export/dashboard/route";
import HealthServicesArea from "@/app/health-services/[geoLevel]/[geoCode]/page";
import HealthServices from "@/app/health-services/page";
import { FHSIS_OVER_100_NOTE, FHSIS_PROGRAMS } from "@/lib/db/fhsis";
import { fhsisAnalyticsOn } from "@/lib/health-services/analytics-switch";

const html = async (node: ReactNode) =>
  (await new Response((await prerender(node)).prelude).text())
    .replaceAll("<!-- -->", "")
    .replaceAll("&amp;", "&");
type Query = Record<string, string>;
const national = async (query: Query = {}) =>
  html(await HealthServices({ searchParams: Promise.resolve(query) }));
const area = async (geoLevel: string, geoCode: string, query: Query = {}) =>
  html(
    await HealthServicesArea({
      params: Promise.resolve({ geoLevel, geoCode }),
      searchParams: Promise.resolve(query),
    }),
  );
const get = (path: string) => GET(new Request(new URL(path, "http://localhost")));
const figure = (name: string, place: string, rest = "") =>
  `/api/export/dashboard?figure=${name}&${place}${rest}`;
const REGION = "geoLevel=region&geoCode=01";
/** From one heading's section to the next section. */
const section = (page: string, heading: string) => {
  const from = page.indexOf(`<section aria-labelledby="${heading}"`);
  expect(from, heading).toBeGreaterThan(0);
  return page.slice(from, page.indexOf("<section aria-labelledby=", from + 20));
};

beforeEach(() => vi.stubEnv("BHW_ANALYTICS_FHSIS", "on"));
afterEach(() => vi.unstubAllEnvs());

describe("the switch", () => {
  it.each([undefined, "", "off", "true", "1", "onn"])("is off at %s", async (value) => {
    vi.stubEnv("BHW_ANALYTICS_FHSIS", value);
    expect(fhsisAnalyticsOn()).toBe(false);
    expect(await national()).not.toContain('data-testid="fhsis-analytics"');
  });
  it("is read at each request", async () => {
    expect(await national()).toContain('data-testid="fhsis-analytics"');
    vi.stubEnv("BHW_ANALYTICS_FHSIS", "off");
    expect(await national()).not.toContain('data-testid="fhsis-analytics"');
  });
});

describe("the headline strip", () => {
  it("shows eight measures with the source's own rate and counts, each beside the areas next to it", async () => {
    const strip = section(await area("region", "01"), "headlines-heading");
    expect(strip.match(/data-testid="headline-/g)).toHaveLength(8);
    // Region III reported nothing: it is counted as missing, not drawn at zero.
    expect(strip).toContain("2 of 3 regions with a rate");
    expect(strip).toContain("Q3–Q4 2025");
  });
  it("links each measure to its row, in a table that starts open", async () => {
    const page = await area("region", "01");
    const href = /href="([^"]*#indicator-tb_tsr_dstb)"/.exec(page)![1];
    expect(href).toContain("program=tb");
    expect(href).toContain("table=open");
    const there = await area("region", "01", { program: "tb", table: "open" });
    expect(there).toMatch(/<details[^>]*open=""[^>]*data-testid="program-table"/);
    expect(there).toContain('id="indicator-tb_tsr_dstb"');
    expect(await area("region", "01", { program: "tb" })).not.toMatch(
      /<details[^>]*open=""[^>]*data-testid="program-table"/,
    );
  });
});

describe("the scorecard", () => {
  it("keeps the page's order, hatches what is missing, and says it is not a ranking", async () => {
    const card = section(await national(), "scorecard-heading");
    expect(card).toContain("lowest reported coverage first");
    expect(card).toContain("This is not a ranking.");
    const names = [...card.matchAll(/<th scope="row"[^>]*>.*?<\/th>/g)].map(([th]) =>
      th.replace(/<[^>]+>/g, ""),
    );
    expect(names).toEqual(["REGION I (PLACE A & B)", "REGION &lt;II&gt;", "REGION III"]);
    expect(card).toContain("Not reported");
    expect(card).toContain("No area here reported a rate: Breastfed within an hour.");
  });
  it("marks a rate over 100% with †, and the note is on the page and on the slide", async () => {
    const page = await area("region", "01");
    const card = section(page, "scorecard-heading");
    expect(card).toContain("112.4%†");
    expect(card).toContain('href="#over-100"');
    expect(page.split(FHSIS_OVER_100_NOTE)).toHaveLength(2);
    expect(page.indexOf('id="over-100"')).toBeLessThan(page.indexOf('data-testid="about-figures"'));
  });
  it("is one read of the fact table, however many measures it has", async () => {
    const { getFhsisScorecard } = await import("@/lib/db/fhsis");
    reads.length = 0;
    const rows = await getFhsisScorecard("PH", "national");
    expect(rows).toHaveLength(3);
    expect(reads.filter((table) => table === "fact_fhsis_indicator")).toHaveLength(1);
  });
  it("is not on a city or municipality, which has no areas under it", async () => {
    expect(await area("citymun", "0102801")).not.toContain("scorecard-heading");
  });
});

describe("the program charts", () => {
  it("put percentages on dots and counts in a figure of their own", async () => {
    const page = await area("province", "01028", { program: "family_planning" });
    const program = section(page, "indicators-heading");
    expect(program).toContain("figure=fhsis-dots");
    expect(program).toContain("figure=fhsis-counts");
    expect(program).toContain("These counts can overlap; do not add them.");
    // Its region and the country are beside it in the table too.
    expect(program).toMatch(/<th[^>]*>REGION I<\/th>/);
    expect(program).toMatch(/<th[^>]*>Philippines<\/th>/);
  });
  it("draw no chart that puts people and households on one scale", async () => {
    const page = await national({ program: "demographics" });
    expect(page).not.toContain("figure=fhsis-counts");
    expect(page).toContain("Label of demo_households");
  });
});

it("never shows an age group outside its own section", async () => {
  // The rows hold a 10-14 group of 7,777 at 77.7% in every place.
  expect(ROWS.some((row) => row.breakdown === "10-14" && row.geo_level === "citymun")).toBe(true);
  for (const page of [
    await area("citymun", "0102801", { program: "maternal" }),
    await area("province", "01028", { program: "maternal" }),
  ]) {
    const closed = section(page, "breakdowns-heading");
    expect(closed).toContain("7,777");
    expect(closed).not.toMatch(/<details[^>]*open/);
    expect(page.replace(closed, "")).not.toMatch(/7,777|77\.7/);
  }
  for (const name of [
    "fhsis-headlines",
    "fhsis-dots",
    "fhsis-scorecard",
    "fhsis-causes",
    "fhsis-spread",
    "fhsis-staff",
  ]) {
    const path = figure(name, REGION, "&program=maternal&indicator=anc4&format=csv");
    const csv = await (await get(path)).text();
    expect(csv).not.toMatch(/7777|77\.7/);
  }
});

it("has every link to a caution lead to one", async () => {
  for (const { key } of FHSIS_PROGRAMS) {
    const page = await area("region", "01", { program: key });
    const targets = [...page.matchAll(/href="#([^"]+)"/g)].map((m) => m[1]);
    expect(targets.length).toBeGreaterThan(4);
    for (const id of targets) expect(page, id).toContain(`id="${id}"`);
  }
});

describe("the files", () => {
  const pages: [string, () => Promise<string>][] = [
    ["the country", () => national({ program: "family_planning" })],
    ["a province", () => area("province", "01028", { program: "maternal" })],
    ["a municipality", () => area("citymun", "0102801")],
  ];
  it.each(pages)(
    "of %s all arrive, in six formats",
    async (_, page) => {
      const paths = [...(await page()).matchAll(/href="([^"]*\/api\/export\/dashboard\?[^"]+)"/g)];
      expect(paths.length).toBeGreaterThanOrEqual(18);
      expect(paths.length % 6).toBe(0);
      const answers = await Promise.all(
        paths.map(async ([, path]) => {
          const response = await get(path);
          return [path, response.status, (await response.arrayBuffer()).byteLength > 200];
        }),
      );
      expect(answers.filter(([, status, full]) => status !== 200 || !full)).toEqual([]);
    },
    120_000,
  );
  it("hold every row, say what is missing, and keep the † and its note", async () => {
    const path = figure("fhsis-scorecard", REGION, "&indicator=fic&format=csv");
    const csv = await (await get(path)).text();
    expect(csv).toContain("112.4");
    expect(csv).toContain("Over 100% (†)");
    expect(csv).toContain(FHSIS_OVER_100_NOTE);
    expect(csv).toContain("Not reported");
    expect(csv).toContain("Not a ranking of areas.");
    expect(csv).toContain("FHSIS 2025 (partial release)");
  });
  it("escape a name", async () => {
    const path = figure("fhsis-scorecard", "geoLevel=national&geoCode=PH", "&indicator=fic");
    const svg = await (await get(`${path}&format=svg`)).text();
    expect(svg).toContain("REGION &lt;II&gt;");
    expect(svg).not.toContain("<II>");
  });
});

describe("the file route", () => {
  const headlines = figure("fhsis-headlines", REGION, "&format=csv");
  const workforce = figure("fhsis-workforce", REGION, "&format=csv");
  const uuc = "/api/export/dashboard?figure=uuc-regions&edition=1999&format=csv";
  it.each([
    ["both off", "off", "off", [404, 404, 404]],
    ["only this one on", "on", "off", [200, 200, 400]],
    // The edition does not exist: 404 means the figure is known, 400 that it is not.
    ["only the older one on", "off", "on", [400, 200, 404]],
    ["both on", "on", "on", [200, 200, 404]],
  ])("with %s", async (_, analytics, visuals, expected) => {
    vi.stubEnv("BHW_ANALYTICS_FHSIS", analytics);
    vi.stubEnv("BHW_VISUALS_DASHBOARDS", visuals);
    const answers = await Promise.all([headlines, workforce, uuc].map(get));
    expect(answers.map((answer) => answer.status)).toEqual(expected);
  });
  it.each([
    figure("fhsis-dots", REGION, "&program=nope&format=csv"),
    figure("fhsis-counts", REGION, "&program=demographics&format=csv"),
    figure("fhsis-scorecard", "geoLevel=citymun&geoCode=0102801", "&indicator=fic&format=csv"),
    figure("fhsis-headlines", "geoLevel=region&geoCode=99", "&format=csv"),
  ])("has no figure at %s", async (path) => {
    expect((await get(path)).status).toBe(404);
  });
});
