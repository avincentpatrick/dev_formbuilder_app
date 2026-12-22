/**
 * The three newer cards with BHW_VISUALS_CARDS off are the cards as they were before the charts
 * (docs/CARD_VISUALS.md). The fixtures were frozen on the code before the change: turning the switch
 * off must give back exactly this page, this map page and these exports.
 * Never refresh them for a change that belongs behind the switch.
 */
import { renderToStaticMarkup } from "react-dom/server";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { GET } from "@/app/api/export/card/route";
import MapPage from "@/app/map/page";
import { CatalogContent } from "@/components/catalog/catalog-content";
import { cardExportPath } from "@/lib/cards/links";
import { CARDS } from "@/lib/cards/registry";
import type { CardId } from "@/lib/cards/types";
import type { CatalogSelection } from "@/lib/catalog/types";
import { madeUpReading } from "./made-up-cards";

const COUNTRY = { mode: "all" } as const;
const PLACE = { mode: "psgc", level: "province", code: "01001" } as const;
const scopeOf = (selection: CatalogSelection) => (selection.mode === "all" ? "country" : "place");

vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: () => undefined }),
  useSearchParams: () => new URLSearchParams(),
}));
vi.mock("@/components/catalog/location-controls", () => ({ LocationControls: () => null }));
vi.mock("@/lib/catalog/geography", async (original) => ({
  ...(await original<object>()),
  getCatalogGeography: async (selection: CatalogSelection) => ({
    state: "available",
    current:
      selection.mode === "all" ? null : { level: "province", code: "01001", name: "Place 1" },
    ancestors: [],
    children: [],
  }),
}));
vi.mock("@/lib/cards/read", () => ({
  readCard: async (card: { id: CardId }, selection: CatalogSelection) =>
    madeUpReading(card.id, scopeOf(selection)),
  readCards: async (selection: CatalogSelection) =>
    CARDS.map((card) => ({ card, reading: madeUpReading(card.id, scopeOf(selection)) })),
}));

const readable = (html: string) => html.replace(/></g, ">\n<") + "\n";
const golden = (name: string) => `./__golden__/${name}`;

/** Unset, off, empty and anything that is not exactly "on" are all off. */
describe.each([undefined, "off", "", "true"])("with the switch at %s", (value) => {
  beforeEach(() => {
    vi.stubEnv("TZ", "UTC");
    vi.stubEnv("BHW_VISUALS_CARDS", value);
  });
  afterEach(() => vi.unstubAllEnvs());

  const cases = CARDS.flatMap((card) =>
    ([COUNTRY, PLACE] as const).map(
      (selection) => [card.id, scopeOf(selection), selection] as const,
    ),
  );
  it.each(cases)("%s, %s: the page is unchanged", async (id, scope, selection) => {
    const page = await CatalogContent({ request: { selection, dataset: null, card: id } });
    await expect(readable(renderToStaticMarkup(page))).toMatchFileSnapshot(
      golden(`${id}-${scope}.html`),
    );
  });

  it.each(cases)("%s, %s: the exports are unchanged", async (id, scope, selection) => {
    const files: string[] = [];
    for (const figure of madeUpReading(id, scope).figures)
      for (const format of ["csv", "svg"] as const) {
        // `view=chart` is what a link shared while the switch was on would carry.
        const path = `${cardExportPath(selection, id, figure.id, format)}&view=chart`;
        const response = await GET(new Request(`http://localhost${path}`));
        expect(response.status).toBe(200);
        // Spelled out, so a checkout that converts line endings cannot change what is compared.
        const text = (await response.text()).replaceAll("\r\n", "\\r\\n\n");
        files.push(`${figure.id}.${format}`, text);
      }
    await expect(readable(files.join("\n"))).toMatchFileSnapshot(golden(`${id}-${scope}.exports`));
  });

  it("the map page is unchanged, and a card's address there opens nothing new", async () => {
    const pages: string[] = [];
    for (const params of [{}, { dataset: "lhs-ml", mode: "all" }])
      pages.push(renderToStaticMarkup(await MapPage({ searchParams: Promise.resolve(params) })));
    expect(pages[1]).toBe(pages[0]);
    await expect(readable(pages[0])).toMatchFileSnapshot(golden("map-page.html"));
  });
});
