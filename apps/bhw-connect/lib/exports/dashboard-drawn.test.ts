import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { GET } from "@/app/api/export/dashboard/route";
import { drawAnalytics } from "@/lib/cards/analytics-svg";
import { NARROW, WIDE } from "@/lib/cards/chart-svg";
import { madeUp } from "@/lib/cards/made-up-analytics";
import { dashboardSvg, type DashboardFigure } from "./dashboard-file";
import { readDashboardFigure } from "./dashboard-figures";
import { DASHBOARD_FORMATS } from "./dashboard-links";

/** The files of a chart the server drew: none of today's figures is one, so the reader is replaced. */
vi.mock("server-only", () => ({}));
vi.mock("./dashboard-figures", () => ({ readDashboardFigure: vi.fn() }));

const chart = madeUp.interval;
const drawn = {
  title: "A made-up estimate <by> province",
  caption: "Made-up release",
  drawn: drawAnalytics(chart, WIDE),
  about: chart.about,
  table: [
    ["Province", "Estimate"],
    ["Sample Province", 12.4],
    ["North Province", "No figure"],
  ],
  notes: ["A note about the interval."],
  source: "Made up",
  filename: "made-up",
} satisfies DashboardFigure;
const get = (format: string) =>
  GET(
    new Request(
      `http://localhost/api/export/dashboard?figure=fhsis-workforce&geoLevel=national&geoCode=PH&format=${format}`,
    ),
  );

beforeEach(() => {
  vi.stubEnv("BHW_VISUALS_DASHBOARDS", "on");
  vi.mocked(readDashboardFigure).mockResolvedValue(drawn);
});
afterEach(() => vi.unstubAllEnvs());

/** The first bytes of each kind of file. */
const starts: Record<(typeof DASHBOARD_FORMATS)[number], string> = {
  csv: "\u00ef\u00bb\u00bf",
  xlsx: "PK",
  png: "\u0089PNG",
  svg: "<svg",
  pdf: "%PDF",
  pptx: "PK",
};
it.each(DASHBOARD_FORMATS)(
  "a drawn chart is a file in %s",
  async (format) => {
    const response = await get(format);
    expect(response.status).toBe(200);
    expect(response.headers.get("Content-Disposition")).toContain(`made-up.${format}`);
    const body = Buffer.from(await response.arrayBuffer()).toString("latin1");
    expect(body.startsWith(starts[format])).toBe(true);
    expect(body.length).toBeGreaterThan(100);
  },
  30_000,
);

it("holds the page's own drawing, what it shows, its notes and its source", async () => {
  const svg = await (await get("svg")).text();
  expect(svg).toContain(drawn.drawn.svg.replace(/^<svg[^>]*>/, "").replace(/<\/svg>$/, ""));
  for (const words of [drawn.about, drawn.notes[0], "Source: Made up", "&lt;by&gt;"])
    expect(svg).toContain(words);
  expect(svg).not.toContain("<by>");
});

it("writes a missing value in words in the rows", async () => {
  expect(await (await get("csv")).text()).toContain('"North Province","No figure"');
});

it("makes a drawing wider than the page smaller, and leaves a narrow one its size", async () => {
  const size = async (width: number) => {
    const { svg } = await dashboardSvg({ ...drawn, drawn: drawAnalytics(chart, width) });
    return Number(/<svg x="32"[^>]* width="([\d.]+)"/.exec(svg)![1]);
  };
  expect(await size(WIDE * 2)).toBe(WIDE);
  expect(await size(NARROW)).toBe(NARROW);
});

it("is absent while the switch is off", async () => {
  vi.stubEnv("BHW_VISUALS_DASHBOARDS", "off");
  expect((await get("svg")).status).toBe(404);
});
