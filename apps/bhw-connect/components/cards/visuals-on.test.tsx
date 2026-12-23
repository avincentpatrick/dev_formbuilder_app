/** The same three cards with BHW_VISUALS_CARDS on. The off position is visuals-off-golden.test.tsx. */
import { parseHTML } from "linkedom";
import { renderToStaticMarkup } from "react-dom/server";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { GET } from "@/app/api/export/card/route";
import MapPage from "@/app/map/page";
import { CatalogContent } from "@/components/catalog/catalog-content";
import { cardExportPath } from "@/lib/cards/links";
import { CARDS } from "@/lib/cards/registry";
import type { CardId } from "@/lib/cards/types";
import type { CatalogSelection } from "@/lib/catalog/types";
import { madeUpReading } from "./made-up-cards";

const ALL = { mode: "all" } as const;
vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: () => undefined }),
  useSearchParams: () => new URLSearchParams(),
}));
vi.mock("@/components/catalog/location-controls", () => ({ LocationControls: () => null }));
vi.mock("@/lib/catalog/geography", async (original) => ({
  ...(await original<object>()),
  getCatalogGeography: async () => ({
    state: "available",
    current: null,
    ancestors: [],
    children: [],
  }),
}));
vi.mock("@/lib/cards/read", () => ({
  releasedCards: async () => CARDS,
  readCard: async (card: { id: CardId }) => madeUpReading(card.id, "country"),
  readCards: async () =>
    CARDS.map((card) => ({ card, reading: madeUpReading(card.id, "country") })),
}));
beforeEach(() => vi.stubEnv("BHW_VISUALS_CARDS", "on"));
afterEach(() => vi.unstubAllEnvs());

const page = async (id: CardId, selection: CatalogSelection = ALL) =>
  parseHTML(
    `<!doctype html><html><body>${renderToStaticMarkup(await CatalogContent({ request: { selection, dataset: null, card: id } }))}</body></html>`,
  ).document;

it.each(CARDS.map((card) => card.id))(
  "%s: each chart keeps its exact values in a table a screen reader meets",
  async (id) => {
    const document = await page(id);
    const charts = document.querySelectorAll("[data-testid=card-chart]");
    expect(charts.length).toBeGreaterThan(0);
    for (const chart of charts) {
      expect(chart.getAttribute("aria-hidden")).toBe("true");
      const figure = chart.closest("section")!;
      expect(figure.querySelector("table")).not.toBeNull();
      expect(figure.querySelector("table")!.closest("[aria-hidden]")).toBeNull();
      expect([...figure.querySelectorAll("[role=group] button")].map((b) => b.textContent)).toEqual(
        ["Chart", "Table"],
      );
    }
    const text = document.body.textContent!;
    expect(text).toContain("Present all figures");
    expect(text).toContain("Open full map →");
    for (const figure of madeUpReading(id, "country").figures) {
      expect(text).toContain(figure.question);
      expect(text).toContain(figure.takeaway);
    }
  },
);

it("a picture of the chart view holds the page's drawing, and a data file holds every row", async () => {
  const path = (format: "svg" | "csv", view?: "chart") =>
    `http://localhost${cardExportPath(ALL, "liph", "payers", format, view)}`;
  const read = async (address: string) => (await GET(new Request(address))).text();
  const document = await page("liph");
  const drawn = document.querySelector(
    "[data-testid=card-figure-payers] [data-testid=card-chart]",
  )!;
  const tips = [...drawn.querySelector("svg")!.querySelectorAll("title")].map((t) => t.textContent);
  const picture = await read(path("svg", "chart"));
  for (const tip of tips) expect(picture).toContain(tip);
  expect(picture).toContain("Source: Example office");
  expect(picture).not.toBe(await read(path("svg")));
  expect(await read(path("csv", "chart"))).toBe(await read(path("csv")));
});

it("the full map page opens a card's map, and lists the cards beside the other maps", async () => {
  const at = async (params: Record<string, string>) =>
    renderToStaticMarkup(await MapPage({ searchParams: Promise.resolve(params) }));
  const list = await at({});
  for (const card of CARDS) expect(list).toContain(`${card.title} map`);
  const map = await at({ mode: "all", dataset: "lhs-ml" });
  expect(map).toContain("Where is each level found?");
  expect(map).not.toContain("Open full map");
  expect(map).toContain("← Local health system maturity dataset");
});
