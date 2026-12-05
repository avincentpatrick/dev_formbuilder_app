import { expect, test } from "@playwright/test";
import { parse } from "csv-parse/sync";
for (const catalog of [false, true])
  for (const width of [390, 1440]) {
    test(`comparison survives filters/search/return (${catalog ? "catalog" : "legacy"}, ${width}px)`, async ({
      page,
    }) => {
      await page.setViewportSize({ width, height: 900 });
      await page.goto(
        catalog
          ? "catalog?mode=psgc&location=citymun%3A0102801&dataset=nhfr"
          : "facilities/citymun/0102801",
      );
      const explorer = page.getByTestId("barangay-explorer");
      const tray = explorer.getByRole("region", {
        name: "Selected facilities for comparison",
        exact: true,
      });
      const choices = explorer
        .getByRole("checkbox", { name: /^Compare / })
        .filter({ visible: true });
      await expect(choices).toHaveCount(3);
      for (let i = 0; i < 3; i++) await choices.nth(i).check();
      await expect(tray).toContainText("3 of 3 selected");
      await expect(tray).toContainText("Remove one to choose another");
      await explorer.getByLabel("Ownership", { exact: true }).selectOption("Private");
      await expect(tray.getByRole("button", { name: /^Remove / })).toHaveCount(3);
      await explorer.getByLabel("Search facilities by name, type or barangay").fill("zz-no-match");
      await explorer.getByRole("button", { name: "Search list", exact: true }).click();
      await expect(page).toHaveURL(/facilitySearch=zz-no-match/);
      await expect(explorer.getByRole("region", { name: "Facilities", exact: true })).toContainText(
        "0 matching facilities",
      );
      await expect(tray).toContainText("3 of 3 selected");
      await tray.getByRole("link", { name: "Compare selected facilities", exact: true }).click();
      const comparison = page.getByTestId("facility-comparison");
      await expect(comparison.getByRole("heading", { level: 1 })).toHaveText(
        "Compare facility records",
      );
      await expect(comparison).toContainText("September 2026 snapshot · 3 facilities");
      await expect(comparison).toContainText("Not recorded");
      await page.reload();
      const link = comparison.getByRole("link", { name: "Download comparison (CSV)", exact: true });
      const response = await page.request.get((await link.getAttribute("href"))!);
      expect(response.status()).toBe(200);
      const rows = parse<Record<string, string>>(await response.text(), {
        bom: true,
        columns: true,
      });
      expect(rows).toHaveLength(3);
      expect(new Set(rows.map((r) => r["Facility code"])).size).toBe(3);
      expect(rows.every((r) => r.Snapshot === "September 2026")).toBe(true);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(
        true,
      );
      await comparison.getByRole("link", { name: "Back to facility list" }).click();
      await expect(tray).toContainText("3 of 3 selected");
      await expect(explorer.getByLabel("Ownership", { exact: true })).toHaveValue("Private");
      await expect(explorer.getByLabel("Search facilities by name, type or barangay")).toHaveValue(
        "zz-no-match",
      );
      await explorer
        .getByRole("button", { name: "Reset map and list filters", exact: true })
        .click();
      await expect(explorer.getByLabel("Search facilities by name, type or barangay")).toHaveValue(
        "",
      );
      await expect(tray).toContainText("3 of 3 selected");
      await tray
        .getByRole("button", { name: /^Remove / })
        .first()
        .click();
      await expect(tray).toContainText("2 of 3 selected");
      await tray.getByRole("button", { name: "Clear comparison", exact: true }).click();
      await expect(tray).toContainText("0 of 3 selected");
      await expect(
        tray.getByRole("link", { name: "Compare selected facilities", exact: true }),
      ).toHaveCount(0);
    });
  }
test("invalid and missing comparisons never offer a partial download", async ({ page }) => {
  for (const query of [
    "facility=a&facility=a",
    "facility=a&facility=b&facility=c&facility=d",
    "facility=NO-SUCH-A&facility=NO-SUCH-B",
  ]) {
    await page.goto(
      `facilities/compare/nhfr-2026-09?area=0102801&${query}&returnTo=https%3A%2F%2Fevil.invalid`,
    );
    await expect(page.getByRole("heading", { name: "Comparison unavailable" })).toBeVisible();
    await expect(page.getByRole("link", { name: "Download comparison (CSV)" })).toHaveCount(0);
    await expect(page.getByRole("link", { name: "Back to facility list" })).toHaveAttribute(
      "href",
      /\/facilities\/citymun\/0102801#facility-list-search$/,
    );
  }
});
