import { expect, test } from "@playwright/test";
import { expectAccessible, expectNoSidewaysScroll } from "./helpers/cards";

// The seeded database holds made-up results for real places (supabase/seed-cards.sql).
const at = (location: string) =>
  `catalog?${new URLSearchParams({ mode: "psgc", location, dataset: "liph" })}`;

for (const width of [390, 1440]) {
  test(`investment plan opens its detail and changes the map year at ${width}px`, async ({
    page,
  }) => {
    await page.setViewportSize({ width, height: 844 });
    await page.goto("./");
    const card = page.locator("article").filter({ hasText: "Local Investment Plan for Health" });
    await expect(card).toContainText(/plans in the country have items for 2026/);
    await card.getByRole("link", { name: "Open Local Investment Plan for Health →" }).click();
    const detail = page.getByTestId("card-detail");
    await expect(detail).toContainText("Why no peso amounts are shown");
    const map = page.getByTestId("card-map");
    await expect(map.locator("svg path").first()).toBeAttached();
    await map.getByLabel("Show on the map").selectOption({ label: "2028" });
    await expect(map).toContainText("items for 2028");
    await expectNoSidewaysScroll(page);
    await expectAccessible(page, "[data-testid=card-detail]");
  });
}

test("a province shows who pays beside the country, and exports it without pesos", async ({
  page,
  request,
}) => {
  await page.goto(at("province:01028"));
  const payers = page.getByTestId("card-figure-payers");
  await expect(payers).toContainText("No funding source yet");
  await expect(payers).toContainText("Share in the whole country");
  await expect(page.getByTestId("card-figure-plans")).toContainText("(this place)");
  await payers.getByText("Export", { exact: true }).click();
  const href = await payers.getByRole("link", { name: "CSV", exact: true }).getAttribute("href");
  const csv = await (await request.get(new URL(href!, page.url()).href)).text();
  expect(csv).toContain("DOH Central Office");
  expect(csv).toContain("Peso amounts are held back");
  expect(csv).not.toContain("₱");
});

test("keeps no items, a later start and an unsupported place apart", async ({ page }) => {
  await page.goto(at("province:01029"));
  await expect(page.getByTestId("card-detail")).toContainText("has no planned items in the source");
  await page.goto(at("province:01033"));
  await expect(page.getByTestId("card-figure-payers")).toContainText("planned for 2027");
  for (const [location, reason] of [
    ["citymun:0102801", "plan inside the investment plan of their province or city"],
    ["barangay:0102801001", "A barangay has no plan of its own"],
  ]) {
    await page.goto(at(location));
    await expect(page.getByTestId("card-detail").getByRole("status")).toContainText(reason);
    await expect(page.getByTestId("card-map")).toHaveCount(0);
  }
});
