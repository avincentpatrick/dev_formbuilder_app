import { expect, test } from "@playwright/test";
import { expectAccessible, expectNoSidewaysScroll } from "./helpers/cards";

// The seeded database holds made-up results for real places (supabase/seed-cards.sql).
const at = (location: string) =>
  `catalog?${new URLSearchParams({ mode: "psgc", location, dataset: "lgu-hsc" })}`;

for (const width of [390, 1440]) {
  test(`scorecard opens its detail and changes the map layer at ${width}px`, async ({ page }) => {
    await page.setViewportSize({ width, height: 844 });
    await page.goto("./");
    const card = page.locator("article").filter({ hasText: "LGU Health Scorecard" });
    await expect(card).toContainText("with a scorecard");
    await card.getByRole("link", { name: "Open LGU Health Scorecard →" }).click();
    const map = page.getByTestId("card-map");
    await expect(map.locator("svg path").first()).toBeAttached();
    const layer = map.getByLabel("Show on the map");
    await layer.selectOption({ label: "Fully immunized children" });
    await expect(map).toContainText("Target of 95% met by");
    await expectNoSidewaysScroll(page);
    await expectAccessible(page, "[data-testid=card-detail]");
  });
}

test("a province shows its own results, its municipalities and its peers", async ({
  page,
  request,
}) => {
  await page.goto(at("province:01028"));
  const results = page.getByTestId("card-figure-results");
  await expect(results).toContainText("Fully immunized children");
  await expect(page.getByTestId("card-figure-targets-municipality")).toBeVisible();
  await expect(page.getByTestId("card-figure-peers")).toContainText("(this place)");
  await results.getByText("Export", { exact: true }).click();
  const href = await results.getByRole("link", { name: "CSV", exact: true }).getAttribute("href");
  const csv = await (await request.get(new URL(href!, page.url()).href)).text();
  expect(csv).toContain("Value as a number");
});

test("keeps a missing scorecard apart from an unsupported place", async ({ page }) => {
  for (const [location, reason] of [
    ["citymun:0102803", "The source has no 2024 scorecard for this place."],
    ["barangay:0102801001", "A barangay has no scorecard of its own"],
  ]) {
    await page.goto(at(location));
    await expect(page.getByTestId("card-detail").getByRole("status")).toContainText(reason);
    await expect(page.getByTestId("card-map")).toHaveCount(0);
  }
});
