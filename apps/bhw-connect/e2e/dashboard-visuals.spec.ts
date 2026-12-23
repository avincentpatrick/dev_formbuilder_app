import { expect, test } from "@playwright/test";
import { expectAccessible, expectNoSidewaysScroll } from "./helpers/cards";

// Runs only against the server that has BHW_VISUALS_DASHBOARDS on (playwright.config.ts). The seeded
// database holds made-up country and region figures (supabase/seed-cards.sql).
const FILES = 'a[href*="/api/export/dashboard?"]';

for (const width of [390, 1440]) {
  test(`UUC for PHC shows its chart and map at ${width}px`, async ({ page }) => {
    await page.setViewportSize({ width, height: 844 });
    await page.goto("uuc-phc");
    const chart = page.getByRole("region", { name: "Share of each region's barangays" });
    await expect(chart.locator("svg").first()).toBeVisible();
    await expect(chart.locator(FILES)).toHaveCount(6);
    await expect(page.getByRole("article", { name: "UUC for PHC 2025 map" })).toBeVisible();
    await expectNoSidewaysScroll(page);
    await expectAccessible(page, "section[aria-labelledby=regions-chart-heading]");
    await expectAccessible(page, "section[aria-labelledby=list-map-heading]");
  });

  test(`Health services gives files under its charts at ${width}px`, async ({ page }) => {
    await page.setViewportSize({ width, height: 844 });
    await page.goto("health-services");
    const areas = page.getByRole("list", { name: /^Download .* by area$/ });
    await expect(areas.getByRole("link")).toHaveCount(6);
    await expect(page.getByText("No value reported: BANGSAMORO")).toBeVisible();
    await expectNoSidewaysScroll(page);
    await expectAccessible(page, "section[aria-labelledby=areas-heading]");
    await expectAccessible(page, "section[aria-labelledby=workforce-heading]");
  });
}

test("a file holds the indicator the reader compared", async ({ page, request }) => {
  await page.goto("health-services/region/01?compare=anc4");
  await page.goto("health-services?compare=anc4");
  const areas = page.getByRole("list", { name: /^Download .* by area$/ });
  for (const [format, type] of [
    ["CSV", "text/csv"],
    ["PNG", "image/png"],
    ["PPTX", "presentation"],
  ]) {
    const href = await areas.getByRole("link", { name: format, exact: true }).getAttribute("href");
    expect(href).toContain("indicator=anc4");
    const file = await request.get(new URL(href!, page.url()).href);
    expect(file.status()).toBe(200);
    expect(file.headers()["content-type"]).toContain(type);
  }
});

test("Health services is presented from the keyboard", async ({ page }) => {
  await page.goto("health-services");
  await page.getByRole("button", { name: "▶ Present" }).click();
  const slide = page.locator("[data-slide-active]");
  await page.keyboard.press("ArrowRight");
  await expect(slide.getByRole("heading", { name: "Health services delivered" })).toHaveCount(2);
  await page.keyboard.press("ArrowRight");
  await expect(slide.getByRole("heading")).toContainText("by area");
  await expect(slide.locator("svg").first()).toBeVisible();
  await page.keyboard.press("Escape");
  await expect(slide).toHaveCount(0);
});
