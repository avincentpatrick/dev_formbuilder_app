import { expect, test } from "@playwright/test";
import { expectAccessible, expectNoSidewaysScroll } from "./helpers/cards";

// Runs only against the server that has BHW_VISUALS_CARDS on (playwright.config.ts). The other card
// specs run in both positions. The seeded database holds made-up results for real places.
const at = (dataset: string, location: string) =>
  `catalog?${new URLSearchParams({ mode: "psgc", location, dataset })}`;

for (const [dataset, figure] of [
  ["lhs-ml", "systems"],
  ["lgu-hsc", "targets-province"],
  ["liph", "payers"],
])
  for (const width of [390, 1440])
    test(`${dataset} draws its charts and gives the table at ${width}px`, async ({ page }) => {
      await page.setViewportSize({ width, height: 844 });
      await page.goto(`catalog?mode=all&dataset=${dataset}`);
      const card = page.getByTestId(`card-figure-${figure}`);
      await expect(card.getByTestId("card-chart").locator("svg:visible")).toHaveCount(1);
      await expectNoSidewaysScroll(page);
      await expectAccessible(page, "[data-testid=card-detail]");
      await card.getByRole("button", { name: "Table", exact: true }).click();
      await expect(card.getByTestId("card-chart")).toHaveCount(0);
      await expect(card.getByRole("button", { name: "Table", exact: true })).toHaveAttribute(
        "aria-pressed",
        "true",
      );
      await expectNoSidewaysScroll(page);
    });

test("a scorecard's results stand beside their targets", async ({ page }) => {
  await page.goto(at("lgu-hsc", "province:01028"));
  const results = page.getByTestId("card-figure-results");
  await expect(results.getByTestId("card-chart")).toContainText("National target");
  await expect(results.getByTestId("card-chart")).toContainText("Fully immunized children");
});

test("the whole card is presented from the keyboard", async ({ page }) => {
  await page.goto(at("liph", "province:01028"));
  await page.getByRole("button", { name: "Present all figures" }).click();
  const deck = page.getByRole("dialog");
  await expect(deck).toContainText(/1 of \d/);
  await expectAccessible(page, "dialog[open]");
  await page.keyboard.press("ArrowRight");
  await expect(deck.getByRole("heading")).toHaveText("Who is expected to pay?");
  await deck.getByRole("button", { name: "Previous" }).click();
  await page.keyboard.press("ArrowLeft");
  await expect(deck.getByRole("status")).toHaveText(/^1 of/);
  await page.keyboard.press("Escape");
  await expect(page.getByRole("dialog")).toHaveCount(0);
});

test("a picture follows the view that is open", async ({ page, request }) => {
  await page.goto(at("liph", "province:01028"));
  const payers = page.getByTestId("card-figure-payers");
  await payers.getByText("Export", { exact: true }).click();
  const link = payers.getByRole("link", { name: "PNG", exact: true });
  await expect(link).toHaveAttribute("href", /view=chart/);
  for (const format of ["PNG", "PPTX"]) {
    const href = await payers.getByRole("link", { name: format, exact: true }).getAttribute("href");
    expect((await request.get(new URL(href!, page.url()).href)).status()).toBe(200);
  }
  await payers.getByRole("button", { name: "Table", exact: true }).click();
  await expect(link).not.toHaveAttribute("href", /view=/);
});

test("the full map keeps the place and leads back to it", async ({ page }) => {
  await page.goto(at("lhs-ml", "region:01"));
  await page.getByRole("link", { name: "Open full map →" }).click();
  await expect(page).toHaveURL(/\/map\?.*location=region%3A01/);
  await expect(page.getByTestId("card-map").locator("svg path").first()).toBeAttached();
  await expectNoSidewaysScroll(page);
  await expectAccessible(page, "[data-testid=card-map]");
  await page.getByRole("link", { name: "← Local health system maturity dataset" }).click();
  await expect(page).toHaveURL(/\/catalog\?.*location=region%3A01/);
});

test("the map page offers the three cards", async ({ page }) => {
  await page.goto("map");
  await page.getByLabel("Map dataset").selectOption({ label: "LGU Health Scorecard" });
  await expect(page.getByRole("heading", { level: 1 })).toHaveText("LGU Health Scorecard map");
});
