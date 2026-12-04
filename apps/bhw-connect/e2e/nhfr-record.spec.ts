import { expect, test } from "@playwright/test";
for (const catalog of [false, true])
  for (const width of [390, 1440]) {
    test(`snapshot record restores list filters (${catalog ? "catalog" : "legacy"}, ${width}px)`, async ({
      page,
    }) => {
      await page.setViewportSize({ width, height: 900 });
      await page.goto(
        catalog
          ? "catalog?mode=psgc&location=citymun%3A0102801&dataset=nhfr"
          : "facilities/citymun/0102801",
      );
      const card = page.getByTestId("barangay-explorer");
      await card
        .locator("summary")
        .filter({ hasText: /^Facility types:/ })
        .click();
      await card.getByRole("checkbox", { name: "Clinic", exact: true }).check();
      await card.getByLabel("Ownership", { exact: true }).selectOption("Government");
      await card
        .getByRole("region", { name: "Exact barangay figures", exact: true })
        .locator("tbody button")
        .first()
        .click();
      await card.getByLabel("Order barangays", { exact: true }).selectOption("highest");
      await card.getByLabel("Search facilities by name, type or barangay").fill("clinic north");
      await card.getByRole("button", { name: "Search list", exact: true }).click();
      await expect(page).toHaveURL(/facilitySearch=clinic\+north/);
      await expect(card.getByLabel("Ownership", { exact: true })).toHaveValue("Government");
      await card.getByLabel("Sort facilities", { exact: true }).selectOption("barangay");
      const link = card
        .getByRole("link", {
          name: "Synthetic Station 2 with a long complete facility name",
          exact: true,
        })
        .filter({ visible: true });
      await link.click();
      const record = page.getByTestId("facility-snapshot-record");
      await expect(record.getByRole("heading", { level: 1 })).toHaveText(
        "Synthetic Station 2 with a long complete facility name",
      );
      await expect(record).toContainText("SYNTHETIC-NHFR-SEARCH-2");
      await expect(record).toContainText("September 2026");
      await expect(record).toContainText("Licence status not stated");
      await page.reload();
      await record.getByRole("link", { name: "Back to facility list" }).click();
      await expect(card.getByLabel("Ownership", { exact: true })).toHaveValue("Government");
      await expect(card.getByRole("button", { name: "Clear barangay", exact: true })).toBeVisible();
      await expect(card.getByLabel("Order barangays", { exact: true })).toHaveValue("highest");
      await expect(card.getByLabel("Sort facilities", { exact: true })).toHaveValue("barangay");
      await expect(card.getByLabel("Search facilities by name, type or barangay")).toHaveValue(
        "clinic north",
      );
      await expect(card.getByRole("region", { name: "Facilities", exact: true })).toContainText(
        "1 matching facility of 1 loaded",
      );
      await card
        .locator("summary")
        .filter({ hasText: /^Facility types:/ })
        .click();
      await expect(card.getByRole("checkbox", { name: "Clinic", exact: true })).toBeChecked();
      if (catalog) expect(new URL(page.url()).searchParams.get("dataset")).toBe("nhfr");
      await page.reload();
      await expect(card.getByLabel("Ownership", { exact: true })).toHaveValue("Government");
      await card.getByRole("button", { name: "Reset map and list filters", exact: true }).click();
      await expect(card.getByRole("region", { name: "Facilities", exact: true })).toContainText(
        "3 matching facilities of 3 loaded",
      );
      expect(new URL(page.url()).searchParams.has("facilityView")).toBe(false);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(
        true,
      );
    });
  }
test("direct record links keep missing barangays honest and reject other snapshots", async ({
  page,
}) => {
  await page.goto(
    "facilities/records/nhfr-2026-09/SYNTHETIC-NHFR-SEARCH-10?returnTo=https%3A%2F%2Fevil.invalid",
  );
  const record = page.getByTestId("facility-snapshot-record");
  await expect(record).toContainText("Synthetic Station 10");
  await expect(record).toContainText("Not stated");
  await expect(record.getByRole("link", { name: "Back to facility list" })).toHaveAttribute(
    "href",
    /\/facilities\/citymun\/0102801#facility-list-search$/,
  );
  for (const path of [
    "facilities/records/nhfr-2025-09/SYNTHETIC-NHFR-SEARCH-10",
    "facilities/records/nhfr-2026-09/NO-SUCH-FACILITY",
  ]) {
    await page.goto(path);
    await expect(
      page.getByRole("heading", { name: "Facility record not found in this snapshot" }),
    ).toBeVisible();
    await expect(page.getByTestId("facility-snapshot-record")).toHaveCount(0);
  }
});
