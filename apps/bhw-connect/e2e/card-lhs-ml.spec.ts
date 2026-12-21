import { expect, test } from "@playwright/test";
import { expectAccessible, expectNoSidewaysScroll } from "./helpers/cards";

// The seeded database holds made-up results for real places (supabase/seed-cards.sql).
const at = (location: string) =>
  `catalog?${new URLSearchParams({ mode: "psgc", location, dataset: "lhs-ml" })}`;

for (const width of [390, 1440]) {
  test(`maturity card opens its detail and map at ${width}px`, async ({ page }) => {
    await page.setViewportSize({ width, height: 844 });
    await page.goto("./");
    const card = page.locator("article").filter({ hasText: "Local health system maturity" });
    await expect(card).toContainText(
      /systems in the country with a 2025 form (is|are) at the Functional level/,
    );
    await card.getByRole("link", { name: "Open Local health system maturity →" }).click();
    const detail = page.getByTestId("card-detail");
    await expect(detail.getByRole("heading", { level: 2 })).toHaveText(
      "How mature is the local health system here?",
    );
    const map = page.getByTestId("card-map");
    await expect(map.locator("svg path").first()).toBeAttached();
    await expect(map).toContainText("Maguindanao", { ignoreCase: true });
    await expectNoSidewaysScroll(page);
    await expectAccessible(page, "[data-testid=card-detail]");
  });
}

test("a place keeps its scope through reload, presentation and export", async ({
  page,
  request,
}) => {
  await page.goto(at("province:01028"));
  const figure = page.getByTestId("card-figure-steps");
  await expect(figure.getByRole("row")).toHaveCount(17); // a header, six groups and ten characteristics
  await page.reload();
  await expect(page).toHaveURL(/location=province%3A01028/);
  await figure.getByRole("button", { name: "Present" }).click();
  await expect(page.getByRole("dialog")).toContainText(
    "Which characteristics hold the level back?",
  );
  await page.keyboard.press("Escape");
  await expect(page.getByRole("dialog")).toHaveCount(0);
  await figure.getByText("Export", { exact: true }).click();
  for (const [format, type] of [
    ["CSV", "text/csv"],
    ["XLSX", "spreadsheetml"],
    ["PNG", "image/png"],
  ]) {
    const href = await figure.getByRole("link", { name: format, exact: true }).getAttribute("href");
    const response = await request.get(new URL(href!, page.url()).href);
    expect(response.status()).toBe(200);
    expect(response.headers()["content-type"]).toContain(type);
  }
});

test("says why a place has no level", async ({ page }) => {
  for (const [location, reason] of [
    ["citymun:0102801", "Cities and municipalities inside a province have no maturity level"],
    ["barangay:0102801001", "A barangay has no level of its own"],
    ["province:19087", "before it was divided into two provinces"],
  ]) {
    await page.goto(at(location));
    await expect(page.getByTestId("card-detail").getByRole("status")).toContainText(reason);
    await expect(page.getByTestId("card-map")).toHaveCount(0);
  }
});

test("an independent city is found by either of its codes", async ({ page }) => {
  for (const location of ["citymun:1380100", "province:13801"]) {
    await page.goto(at(location));
    await expect(page.getByTestId("card-figure-systems")).toContainText("CALOOCAN (this place)");
  }
});
