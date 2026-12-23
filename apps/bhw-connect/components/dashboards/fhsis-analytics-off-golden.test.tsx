/**
 * The Health services area pages with BHW_ANALYTICS_FHSIS off are the pages as they were before the new
 * layout (docs/ANALYTICS_VISUALS.md), whether BHW_VISUALS_DASHBOARDS is off or on. The files were frozen
 * before the layout was written; the country page is held by the two golden tests beside this one. Never
 * refresh them for a change that belongs behind the switch.
 */
import "./dashboards-mocks";
import { afterEach, describe, expect, it, vi } from "vitest";
import HealthServicesArea from "@/app/health-services/[geoLevel]/[geoCode]/page";
import type { GeoLevel } from "@/lib/filters/schema";
import { goldenHtml } from "./golden-html";

vi.mock("@/lib/db/geo", async (original) => {
  const place = (geoCode: string, geoLevel: GeoLevel, geoName: string) => ({
    geoCode,
    geoLevel,
    geoName,
    incomeClass: null,
  });
  const region = place("01", "region", "REGION I (PLACE A & B)");
  const province = place("01028", "province", "Province <C>");
  const town = place("0102801", "citymun", "Town");
  return {
    ...(await original<object>()),
    getGeoByCode: async (code: string) =>
      [region, province, town].find((geo) => geo.geoCode === code) ?? null,
    getGeoAncestors: async (_: string, level: GeoLevel) => ({
      region,
      province: level === "region" ? null : province,
      citymun: level === "citymun" ? town : null,
    }),
  };
});
afterEach(() => vi.unstubAllEnvs());

const PAGES = [
  ["region", "01", {}],
  ["province", "01028", { program: "maternal", compare: "anc4" }],
  ["citymun", "0102801", { indicators: "all" }],
] as const;

describe.each([
  ["off", undefined],
  ["on", "on"],
])("with the files and deck %s", (older, visuals) => {
  it.each(PAGES)("the %s page is unchanged", async (geoLevel, geoCode, query) => {
    vi.stubEnv("BHW_VISUALS_DASHBOARDS", visuals);
    // Unset, off, empty and anything that is not exactly "on" are all off.
    for (const value of [undefined, "off", "", "true", "1"]) {
      vi.stubEnv("BHW_ANALYTICS_FHSIS", value);
      const page = HealthServicesArea({
        params: Promise.resolve({ geoLevel, geoCode }),
        searchParams: Promise.resolve(query),
      });
      await expect(await goldenHtml(await page)).toMatchFileSnapshot(
        `./__golden__/analytics-off/fhsis-${geoLevel}-visuals-${older}.html`,
      );
    }
  });
});
