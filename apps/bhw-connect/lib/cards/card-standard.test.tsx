import { renderToStaticMarkup } from "react-dom/server";
import { parseHTML } from "linkedom";
import { describe, expect, it } from "vitest";
import { CardDetail } from "@/components/cards/card-detail";
import { CardTile } from "@/components/cards/card-tile";
import { CatalogResults } from "@/components/catalog/catalog-results";
import { CATALOG } from "@/lib/catalog/definitions";
import { summarizeCatalog } from "@/lib/catalog/summary";
import type { DatasetRead } from "@/lib/db/dataset";
import { cardCsv, cardSvg, cardTable } from "./export";
import { cellText, counted } from "./format";
import { drawShapes } from "./geometry";
import { cardExportPath } from "./links";
import { readCard, readCards } from "./read";
import { CARDS, datasetCount } from "./registry";
import type { CardDescriptor, CardFigure, CardReading, CardView } from "./types";

const card: CardDescriptor = {
  id: "liph",
  title: "Example card",
  category: "Example",
  release: "example-2025",
  about: "A made-up dataset, 2025.",
  question: "What does this example show?",
  levels: ["region", "province"],
  unsupported: "The source reports provinces only.",
  district: "The source does not report congressional districts.",
  methodology: [{ heading: "Source", body: ["A made-up source."] }],
  related: [{ id: "lhs-ml", prompt: "How mature is the system here?" }],
  searchLevels: ["region"],
};
const figure: CardFigure = {
  id: "shares",
  question: "How many places did it?",
  caption: "Made-up places · 2025",
  takeaway: "1 of 2 places did it.",
  columns: [
    { key: "value", label: "Value", unit: "%" },
    { key: "said", label: "Result", empty: "Not reported" },
  ],
  rows: [
    {
      id: "a",
      label: "=Alpha",
      group: "First",
      cells: { value: 50, said: "Met" },
      bar: { share: 50, target: 95 },
    },
    {
      id: "b",
      label: "Beta & co",
      group: "Second",
      cells: { value: null, said: null },
      note: "No form.",
    },
  ],
  notes: ["A made-up note."],
};
const reading: CardReading = {
  state: "available",
  reason: null,
  source: {
    slug: "example-2025",
    name: "Example 2025",
    sourceName: "Example office",
    license: null,
    asOfDate: "2025-12-31",
    lastUpdatedAt: null,
  },
  sentence: "1 of 2 places did it.",
  headlines: [],
  figures: [figure],
  map: null,
  hasMap: false,
  measures: { available: 1, total: 2 },
};
const view: CardView = { card, reading };
const region = { mode: "psgc", level: "region", code: "01" } as const;
const source = async (): Promise<DatasetRead> => ({
  state: "available",
  value: {
    datasetId: 7,
    slug: "example-2025",
    name: "Example 2025",
    sourceName: "Example office",
    license: null,
    asOfDate: "2025-12-31",
    lastUpdatedAt: "2026-01-01T00:00:00Z",
  },
});
const readers = { liph: async () => reading };

describe("reading a card", () => {
  it("does not exist for the public until its release is loaded", async () => {
    const missing = async (): Promise<DatasetRead> => ({ state: "unavailable" });
    expect(await readCard(card, region, true, { source: missing, readers })).toBeNull();
    expect(await readCards(region, null, [card], { source: missing, readers })).toEqual([]);
  });
  it("tells a failed read from a place the source does not report", async () => {
    const down = async (): Promise<DatasetRead> => ({ state: "failed" });
    expect((await readCard(card, region, true, { source: down, readers }))?.state).toBe("failed");
    const broken = { liph: () => Promise.reject(new Error("secret detail")) };
    const failed = await readCard(card, region, true, { source, readers: broken });
    expect(failed).toMatchObject({ state: "failed", figures: [] });
    expect(JSON.stringify(failed)).not.toContain("secret");
    const town = { mode: "psgc", level: "citymun", code: "0102801" } as const;
    expect(await readCard(card, town, true, { source, readers })).toMatchObject({
      state: "unsupported",
      reason: card.unsupported,
    });
    const district = { mode: "district", districtCode: "x" } as const;
    expect((await readCard(card, district, true, { source, readers }))?.reason).toBe(card.district);
  });
});

describe("drawing a card", () => {
  it("says what the data says first, and links in one pattern", () => {
    const { document } = parseHTML(
      renderToStaticMarkup(<CardTile view={view} selection={region} />),
    );
    const text = document.documentElement.textContent!;
    expect(text.indexOf("A made-up dataset")).toBeLessThan(text.indexOf("1 of 2 places did it"));
    expect(text).toContain("Open Example card →");
    expect(text).not.toContain("indicators available");
    expect(text).not.toContain("Not supplied by source metadata");
    expect(document.querySelector("a")?.getAttribute("href")).toContain("dataset=liph");
  });
  it("is counted with the first six and never replaces one", () => {
    const datasets: never[] = [];
    const catalog = { selection: region, datasets, overview: summarizeCatalog(datasets) };
    const html = renderToStaticMarkup(
      <CatalogResults catalog={catalog} locationName="Region I" cards={[view]} />,
    );
    expect(html).toContain("of 7 logical datasets");
    expect(html).not.toContain("No datasets to display");
    const closed = { card, reading: { ...reading, state: "unsupported" as const, reason: "Why." } };
    const omitted = renderToStaticMarkup(
      <CatalogResults catalog={catalog} locationName="Region I" cards={[closed]} />,
    );
    expect(omitted).toContain("No datasets to display");
    expect(omitted).toContain("Why.");
    expect(datasetCount(0)).toBe(CATALOG.length);
  });
  it("keeps a missing value apart from zero and offers only released neighbours", () => {
    const html = renderToStaticMarkup(
      <CardDetail view={view} others={[]} selection={region} locationName="Region I" />,
    );
    expect(html).toContain("Not reported");
    expect(html).not.toContain("How mature is the system here?");
    const linked = renderToStaticMarkup(
      <CardDetail
        view={view}
        others={[{ card: { ...card, id: "lhs-ml", title: "Other" }, reading }]}
        selection={region}
        locationName="Region I"
      />,
    );
    expect(linked).toContain("Open Other →");
  });
});

describe("taking a figure away", () => {
  it("exports the rows on the page, its notes and its source", () => {
    const input = { card, figure, reading, place: "Region I" };
    expect(cardTable(input)).toEqual([
      ["Group", "Item", "Value (%)", "Result", "Note"],
      ["First", "'=Alpha", 50, "Met", ""],
      ["Second", "Beta & co", "Not reported", "Not reported", "No form."],
    ]);
    const csv = cardCsv(input);
    expect(csv.startsWith("\uFEFF")).toBe(true);
    expect(csv).toContain("Source: Example office");
    expect(csv).toContain("A made-up note.");
    const { svg } = cardSvg(input);
    expect(svg).toContain("Beta &amp; co");
    expect(svg).toContain("Not reported");
    const { document } = parseHTML(svg);
    expect(document.querySelectorAll("text").length).toBeGreaterThan(8);
  });
  it("keeps the reader's scope in the address", () => {
    expect(cardExportPath(region, "liph", "shares", "csv")).toBe(
      "/api/export/card?mode=psgc&location=region%3A01&dataset=liph&figure=shares&format=csv",
    );
  });
});

it("writes numbers for a reader", () => {
  const column = { key: "v", label: "Value" };
  expect(cellText(0, column)).toBe("0");
  expect(cellText(null, column)).toBe("Not reported");
  expect(cellText(12.345, { ...column, unit: "%" })).toBe("12.3%");
  expect(counted(1, "city", "cities")).toBe("1 city");
  expect(counted(1200, "city", "cities")).toBe("1,200 cities");
});

it("draws boundaries north up and drops a shape with no code", () => {
  const square = (code: string | undefined, x: number) => ({
    properties: { geo_code: code },
    geometry: {
      type: "Polygon",
      coordinates: [
        [
          [x, 10],
          [x + 1, 10],
          [x + 1, 12],
          [x, 10],
        ],
      ],
    },
  });
  const drawing = drawShapes([square("01", 120), square(undefined, 130)]);
  expect(drawing.shapes.map((s) => s.code)).toEqual(["01"]);
  expect(drawing.shapes[0].d.startsWith(`M0.0 ${drawing.height - 1}`)).toBe(true);
  expect(drawShapes([]).height).toBe(0);
});

it("every registered card is written for a reader", () => {
  for (const registered of CARDS) {
    expect(registered.title).not.toBe(registered.id);
    expect(JSON.stringify(registered)).not.toMatch(/to be confirmed|TBC|TODO|\.xlsx|\.csv/i);
    for (const line of [registered.unsupported, registered.district, registered.about])
      expect(line.trim().endsWith(".")).toBe(true);
  }
});
