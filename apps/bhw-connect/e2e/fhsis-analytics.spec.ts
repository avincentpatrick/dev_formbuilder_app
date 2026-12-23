import { expect, test } from "@playwright/test";
import { expectAccessible, expectNoSidewaysScroll } from "./helpers/cards";

// Runs only against the server that has BHW_ANALYTICS_FHSIS on (playwright.config.ts). The seeded database
// holds made-up country and region figures (supabase/seed-cards.sql).
for (const width of [390, 1440]) {
  test(`Health services is charts at ${width}px`, async ({ page }) => {
    await page.setViewportSize({ width, height: 844 });
    await page.goto("health-services");
    await expect(page.getByTestId(/^headline-/)).toHaveCount(8);
    const scorecard = page.getByRole("region", { name: "Program scorecard", exact: true }).first();
    await expect(scorecard.locator("svg:visible").first()).toBeVisible();
    await expect(scorecard.getByText("This is not a ranking.")).toBeVisible();
    await expect(page.getByTestId("about-figures")).not.toHaveAttribute("open");
    await expectNoSidewaysScroll(page);
    await expectAccessible(page, "[data-testid=fhsis-analytics]");
  });
}

test("a headline leads to its row, and an i to its caution", async ({ page }) => {
  await page.goto("health-services");
  await page.getByRole("link", { name: "TB treatment success" }).first().click();
  await expect(page).toHaveURL(/program=tb.*#indicator-tb_tsr_dstb$/);
  await expect(page.locator("#indicator-tb_tsr_dstb")).toBeInViewport();
  await page.getByRole("link", { name: "About these figures: workforce" }).click();
  await expect(page.locator("#about-workforce")).toBeInViewport();
});

test("the scorecard's file follows the comparison the reader chose", async ({ page, request }) => {
  await page.goto("health-services?compare=anc4");
  const files = page.getByRole("list", { name: "Download Program scorecard" });
  for (const [format, type] of [
    ["CSV", "text/csv"],
    ["PNG", "image/png"],
    ["PPTX", "presentation"],
  ]) {
    const href = await files.getByRole("link", { name: format, exact: true }).getAttribute("href");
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
  await expect(
    slide.getByRole("heading", { name: "Health services delivered" }).first(),
  ).toBeVisible();
  await page.keyboard.press("ArrowRight");
  await expect(slide.getByRole("heading")).toContainText("Program scorecard");
  await expect(slide.locator("svg:visible").first()).toBeVisible();
  await page.keyboard.press("Escape");
  await expect(slide).toHaveCount(0);
});
