/**
 * The Health services pages and the UUC for PHC overview with BHW_VISUALS_DASHBOARDS on and the analytics
 * switches (docs/ANALYTICS_VISUALS.md) off: what the server shows once the first is turned on. The analytics
 * layout comes behind its own switch, so turning that off must give back exactly this.
 */
import "./dashboards-mocks";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import HealthServices from "@/app/health-services/page";
import UucPhcLanding from "@/app/uuc-phc/page";
import { AreaDashboard } from "@/components/health-services/area-dashboard";
import { goldenHtml } from "./golden-html";

beforeEach(() => vi.stubEnv("BHW_VISUALS_DASHBOARDS", "on"));
afterEach(() => vi.unstubAllEnvs());
const geo = (geoCode: string, geoLevel: "region" | "citymun", geoName: string) => ({
  geoCode,
  geoLevel,
  geoName,
  incomeClass: null,
});

it.each([
  ["fhsis-national", () => <HealthServices searchParams={Promise.resolve({})} />],
  [
    "fhsis-national-morbidity",
    () => (
      <HealthServices searchParams={Promise.resolve({ program: "morbidity", compare: "anc4" })} />
    ),
  ],
  ["fhsis-region", () => <AreaDashboard geo={geo("01", "region", "Place A & B")} />],
  [
    "fhsis-citymun",
    () => <AreaDashboard geo={geo("0100101", "citymun", "Town")} program="maternal" />,
  ],
  ["uuc-2026", () => <UucPhcLanding searchParams={Promise.resolve({})} />],
] as const)("%s is unchanged by the analytics switches", async (name, page) => {
  for (const value of [undefined, "off", "true"]) {
    vi.stubEnv("BHW_ANALYTICS_FHSIS", value);
    vi.stubEnv("BHW_ANALYTICS_PAGES", value);
    await expect(await goldenHtml(page())).toMatchFileSnapshot(
      `./__golden__/visuals-on/${name}.html`,
    );
  }
});
