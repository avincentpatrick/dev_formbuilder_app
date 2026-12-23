/**
 * The pages the analytics charts will be added to, frozen before the first of them
 * (docs/ANALYTICS_VISUALS.md). Every chart comes behind a switch that is off by default, so with no switch
 * on, and with only the older ones on, these pages stay as they are here. Never refresh a file for a change
 * that belongs behind a switch; do refresh it for a change meant for every reader.
 */
import "./pages-mocks";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import BhwPage from "@/app/bhw/page";
import BhwMeasure from "@/app/bhw/measure/page";
import DataQuality from "@/app/data-quality/page";
import Districts from "@/app/districts/page";
import District from "@/app/districts/[districtCode]/page";
import Facilities from "@/app/facilities/page";
import FacilitiesArea from "@/app/facilities/[geoLevel]/[geoCode]/page";
import Morbidity from "@/app/health-services/morbidity/[indicator]/[geoCode]/page";
import UucArea from "@/app/uuc-phc/[geoLevel]/[geoCode]/page";
import UucCoverage from "@/app/uuc-phc/bhw-coverage/page";
import UucCoverageArea from "@/app/uuc-phc/bhw-coverage/[geoLevel]/[geoCode]/page";
import UucChanges from "@/app/uuc-phc/changes/page";
import UucCriteria from "@/app/uuc-phc/criteria/page";
import UucCriteriaArea from "@/app/uuc-phc/criteria/[geoLevel]/[geoCode]/page";
import UucQuality from "@/app/uuc-phc/data-quality/page";
import UucIndicators from "@/app/uuc-phc/indicators/page";
import UucIndicatorsArea from "@/app/uuc-phc/indicators/[geoLevel]/[geoCode]/page";
import { goldenHtml } from "./golden-html";
import { MORBIDITY_KEY } from "./made-up-pages";

const now = Promise.resolve({});
const y2025 = Promise.resolve({ edition: "2025" });
const region = Promise.resolve({ geoLevel: "region", geoCode: "01" });
const province = Promise.resolve({ geoLevel: "province", geoCode: "01028" });
const town = Promise.resolve({ geoLevel: "citymun", geoCode: "0102801" });

const PAGES = [
  ["uuc-area-region", () => <UucArea params={region} searchParams={now} />],
  ["uuc-area-region-2025", () => <UucArea params={region} searchParams={y2025} />],
  ["uuc-area-province", () => <UucArea params={province} searchParams={now} />],
  ["uuc-area-citymun", () => <UucArea params={town} searchParams={now} />],
  ["uuc-changes", () => <UucChanges searchParams={now} />],
  ["uuc-changes-earliest", () => <UucChanges searchParams={y2025} />],
  ["uuc-criteria", () => <UucCriteria searchParams={now} />],
  ["uuc-criteria-region", () => <UucCriteriaArea params={region} searchParams={now} />],
  ["uuc-coverage", () => <UucCoverage searchParams={now} />],
  ["uuc-coverage-region", () => <UucCoverageArea params={region} searchParams={now} />],
  ["uuc-indicators", () => <UucIndicators searchParams={now} />],
  ["uuc-indicators-province", () => <UucIndicatorsArea params={province} searchParams={now} />],
  ["uuc-quality", () => <UucQuality searchParams={now} />],
  ["uuc-quality-2025", () => <UucQuality searchParams={y2025} />],
  [
    "fhsis-morbidity",
    () => <Morbidity params={Promise.resolve({ indicator: MORBIDITY_KEY, geoCode: "PH" })} />,
  ],
  [
    "fhsis-morbidity-none",
    () => <Morbidity params={Promise.resolve({ indicator: MORBIDITY_KEY, geoCode: "0102801" })} />,
  ],
  ["data-quality", () => <DataQuality />],
  ["districts", () => <Districts />],
  ["district", () => <District params={Promise.resolve({ districtCode: "D-01" })} />],
  ["bhw", () => <BhwPage searchParams={now} />],
  ["bhw-region", () => <BhwPage searchParams={Promise.resolve({ location: "region:01" })} />],
  [
    "bhw-measure",
    () => (
      <BhwMeasure
        searchParams={Promise.resolve({
          location: "region:01",
          indicator: "bhw.profile-accreditation",
        })}
      />
    ),
  ],
  ["facilities", () => <Facilities />],
  ["facilities-region", () => <FacilitiesArea params={region} searchParams={now} />],
  ["facilities-citymun", () => <FacilitiesArea params={town} searchParams={now} />],
] as const;

const OLD = ["BHW_VISUALS_CARDS", "BHW_VISUALS_DASHBOARDS"];
const NEW = ["BHW_ANALYTICS_FHSIS", "BHW_ANALYTICS_PAGES"];

describe.each([
  ["nothing set", undefined, undefined],
  ["everything off", "off", "off"],
  ["only the older switches on", "on", "true"],
])("with %s", (_, older, newer) => {
  beforeEach(() => {
    vi.stubEnv("TZ", "UTC");
    for (const name of OLD) vi.stubEnv(name, older);
    for (const name of NEW) vi.stubEnv(name, newer);
  });
  afterEach(() => vi.unstubAllEnvs());

  it.each(PAGES)("%s is unchanged", async (name, page) => {
    await expect(await goldenHtml(page())).toMatchFileSnapshot(`./__golden__/pages/${name}.html`);
  });
});
