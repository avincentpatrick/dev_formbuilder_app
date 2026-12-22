/**
 * The FHSIS and UUC for PHC pages with BHW_VISUALS_DASHBOARDS off are the pages as they were before the
 * exports, the deck, the chart and the map (docs/DASHBOARD_VISUALS.md). The fixtures were frozen on the
 * code before the change. Never refresh them for a change that belongs behind the switch.
 */
import "./dashboards-mocks";
import type { ReactNode } from "react";
import { prerender } from "react-dom/static";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import HealthServices from "@/app/health-services/page";
import UucPhcLanding from "@/app/uuc-phc/page";
import { AreaDashboard } from "@/components/health-services/area-dashboard";

async function html(node: ReactNode) {
  const { prelude } = await prerender(node);
  return (await new Response(prelude).text()).replace(/></g, ">\n<") + "\n";
}
const area = (geoCode: string, geoLevel: "region" | "citymun", geoName: string) => ({
  geo: { geoCode, geoLevel, geoName, incomeClass: null },
});

/** Unset, off, empty and anything that is not exactly "on" are all off. */
describe.each([undefined, "off", "", "true"])("with the switch at %s", (value) => {
  beforeEach(() => vi.stubEnv("BHW_VISUALS_DASHBOARDS", value));
  afterEach(() => vi.unstubAllEnvs());

  it.each([
    ["fhsis-national", () => <HealthServices searchParams={Promise.resolve({})} />],
    [
      "fhsis-national-morbidity",
      () => (
        <HealthServices searchParams={Promise.resolve({ program: "morbidity", compare: "anc4" })} />
      ),
    ],
    ["fhsis-region", () => <AreaDashboard {...area("01", "region", "Place A & B")} />],
    [
      "fhsis-citymun",
      () => <AreaDashboard {...area("0100101", "citymun", "Town")} program="maternal" />,
    ],
    ["uuc-2026", () => <UucPhcLanding searchParams={Promise.resolve({})} />],
    ["uuc-2025", () => <UucPhcLanding searchParams={Promise.resolve({ edition: "2025" })} />],
  ] as const)("%s is unchanged", async (name, page) => {
    await expect(await html(page())).toMatchFileSnapshot(`./__golden__/${name}.html`);
  });
});
