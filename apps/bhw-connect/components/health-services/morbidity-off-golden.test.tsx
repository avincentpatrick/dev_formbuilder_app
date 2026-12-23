/**
 * A disease's age and sex page with BHW_ANALYTICS_FHSIS off is the page as it was before it had a chart
 * (docs/ANALYTICS_VISUALS.md). Frozen before the chart was written, with all 50 groups of the source.
 * `pages-golden.test.tsx` holds the same page with groups missing. Never refresh these files for a change
 * that belongs behind the switch.
 */
import { MORBIDITY } from "./made-up-fhsis";
import { afterEach, expect, it, vi } from "vitest";
import Morbidity from "@/app/health-services/morbidity/[indicator]/[geoCode]/page";
import { goldenHtml } from "@/components/dashboards/golden-html";

afterEach(() => vi.unstubAllEnvs());

it.each([
  ["national", "PH"],
  ["region", "01"],
  ["region-none", "03"],
  ["province", "01028"],
  ["citymun", "0102801"],
])("the %s page is unchanged", async (name, geoCode) => {
  for (const older of ["off", "on"])
    // Unset, off, empty and anything that is not exactly "on" are all off.
    for (const value of [undefined, "off", "", "true", "1"]) {
      vi.stubEnv("BHW_VISUALS_DASHBOARDS", older);
      vi.stubEnv("BHW_ANALYTICS_FHSIS", value);
      const page = Morbidity({ params: Promise.resolve({ indicator: MORBIDITY, geoCode }) });
      await expect(await goldenHtml(await page)).toMatchFileSnapshot(
        `../dashboards/__golden__/analytics-off/fhsis-morbidity-${name}.html`,
      );
    }
});
