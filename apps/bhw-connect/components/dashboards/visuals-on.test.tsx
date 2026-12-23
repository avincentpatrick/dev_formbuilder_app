/** The FHSIS and UUC for PHC pages with BHW_VISUALS_DASHBOARDS on: only additions, and files that agree. */
import "./dashboards-mocks";
import { readFileSync } from "node:fs";
import type { ReactNode } from "react";
import { prerender } from "react-dom/static";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { GET } from "@/app/api/export/dashboard/route";
import HealthServices from "@/app/health-services/page";
import UucPhcLanding from "@/app/uuc-phc/page";

vi.mock("@/lib/db/geo", async (original) => ({
  ...(await original<object>()),
  getGeoByCode: async (code: string) =>
    code === "01" ? { geoCode: "01", geoLevel: "region", geoName: "Place A & B" } : null,
}));

const html = async (node: ReactNode) => new Response((await prerender(node)).prelude).text();
const plain = (text: string) => text.replaceAll("&amp;", "&");
const links = (page: string) =>
  [...page.matchAll(/href="([^"]*\/api\/export\/dashboard\?[^"]+)"/g)].map((m) => plain(m[1]));
const get = (path: string) => GET(new Request(new URL(path, "http://localhost")));
const words = (page: string) =>
  page
    .replace(/<!-- -->/g, "")
    .split(/<[^>]+>/)
    .map((part) => part.trim())
    .filter(Boolean);

beforeEach(() => vi.stubEnv("BHW_VISUALS_DASHBOARDS", " On "));
afterEach(() => vi.unstubAllEnvs());

describe.each([
  ["fhsis-national", () => <HealthServices searchParams={Promise.resolve({})} />, 4],
  ["uuc-2026", () => <UucPhcLanding searchParams={Promise.resolve({})} />, 1],
] as const)("%s", (name, page, figures) => {
  it("keeps every word of the page as it was, in the same order", async () => {
    const before = words(
      readFileSync(new URL(`./__golden__/${name}.html`, import.meta.url), "utf8").replace(
        />\r?\n</g,
        "><",
      ),
    );
    const now = words(await html(page()));
    let at = -1;
    for (const word of before) {
      at = now.indexOf(word, at + 1);
      expect(at, word).toBeGreaterThanOrEqual(0);
    }
  });

  it("offers every figure in six formats, and each file arrives", async () => {
    const paths = links(await html(page()));
    expect(paths).toHaveLength(figures * 6);
    for (const path of paths) {
      const response = await get(path);
      expect(response.status, path).toBe(200);
      expect((await response.arrayBuffer()).byteLength).toBeGreaterThan(200);
      expect(response.headers.get("content-disposition")).toMatch(
        /filename="[a-z0-9-]+\.(csv|xlsx|png|svg|pdf|pptx)"/,
      );
    }
  }, 60_000);
});

const areas = "/api/export/dashboard?figure=fhsis-areas&geoLevel=national&geoCode=PH&indicator=fic";
const program =
  "/api/export/dashboard?figure=fhsis-program&geoLevel=region&geoCode=01&program=immunization&unit=percent";

describe("the files", () => {
  it("say a missing value in words, keep a real zero, and mark what is over 100%", async () => {
    const csv = await (await get(`${areas}&format=csv`)).text();
    expect(csv).toContain('"Place E","Not reported in 2025","Not reported","Not reported",""');
    expect(csv).toContain('"Place A & B",0,0,100,""');
    expect(csv).toContain('"Place D",110,110,100,"Over 100% (†)"');
    expect(csv).toContain("No value reported: Place E.");
    expect(csv).toContain("† The source recorded more services");
  });

  it("draw what the page draws, and escape names", async () => {
    const svg = await (await get(`${areas}&format=svg`)).text();
    expect(svg).toContain("Place &lt;C&gt;");
    expect(svg).toContain("110%");
    expect(svg).not.toContain("<C>");
  });

  it("list an indicator nobody reported, though the chart cannot draw it", async () => {
    const csv = await (await get(`${program}&format=csv`)).text();
    expect(csv).toContain('"A vaccine nobody reported","Not reported in 2025"');
    expect(csv).toContain("Place A & B");
  });

  it("give a region without barangays no share", async () => {
    const csv = await (
      await get("/api/export/dashboard?figure=uuc-regions&edition=2026&format=csv")
    ).text();
    expect(csv).toContain('"Region None",0,100,0');
    expect(csv).toContain('"Region Unknown",0,0,"Not available"');
  });
});

describe("the route", () => {
  it.each([
    [`${areas}&format=exe`, 400],
    [areas, 400],
    ["/api/export/dashboard?figure=other&format=csv", 400],
    [`${areas.replace("indicator=fic", "indicator=nope")}&format=csv`, 404],
    [`${areas.replace("geoCode=PH", "geoCode=99")}&format=csv`, 404],
    [`${program.replace("geoLevel=region", "geoLevel=province")}&format=csv`, 404],
    [`${program.replace("unit=percent", "unit=count")}&format=csv`, 404],
    ["/api/export/dashboard?figure=uuc-regions&edition=1999&format=csv", 404],
  ])("%s answers %i", async (path, status) => {
    expect((await get(path)).status).toBe(status);
  });

  it.each([undefined, "off", "", "true"])("is absent with the switch at %s", async (value) => {
    vi.stubEnv("BHW_VISUALS_DASHBOARDS", value);
    expect((await get(`${areas}&format=csv`)).status).toBe(404);
  });
});
