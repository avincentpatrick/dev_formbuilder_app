import { describe, expect, it } from "vitest";
import { DATASET_SLUGS } from "@/lib/db/dataset";
import { catalogJourneyHref } from "@/lib/catalog/journey";
import {
  facilityListHref,
  facilityRecordHref,
  facilityRecordReturn,
  readFacilityView,
  NHFR_RECORD_SNAPSHOT,
} from "./record-navigation";
const city = "0102801";
const view = {
  ...readFacilityView(null),
  types: ["Clinic", "Hospital"],
  ownership: "Government",
  selected: "0102801001",
  search: "North",
  order: "highest" as const,
  page: 2,
  listSort: "barangay" as const,
  listPage: 3,
  compare: ["DOH000001", "DOH000002"],
};
describe("snapshot record navigation", () => {
  it("keeps ordinary search URLs compact and retains validated map return context", () => {
    expect(
      facilityListHref(`/facilities/citymun/${city}`, "clinic north", readFacilityView(null)),
    ).toBe(`/facilities/citymun/${city}?facilitySearch=clinic+north#facility-list-search`);
    const area = catalogJourneyHref(
      { mode: "psgc", level: "citymun", code: city },
      "nhfr",
      "dataset=nhfr-2026-09&indicator=nhfr.facilities&level=region&code=01&selected=01028",
    );
    const href = facilityListHref(area, "clinic", view);
    expect(facilityRecordReturn(href, city)).toBe(href);
    const restored = new URL(
      facilityRecordReturn(href.replace("#facility-list-search", "&unrelated=discard#other"), city),
      "https://local.invalid",
    );
    expect(restored.searchParams.has("unrelated")).toBe(false);
    expect(restored.searchParams.has("mapState")).toBe(true);
  });
  it("pins the accepted snapshot and preserves exact padded codes", () => {
    expect(NHFR_RECORD_SNAPSHOT).toBe(DATASET_SLUGS.nhfr);
    expect(facilityRecordHref("DOH000001", "/facilities")).toContain("/nhfr-2026-09/DOH000001?");
  });
  it("round trips catalog and legacy filters without trusting unrelated parameters", () => {
    for (const area of [
      `/facilities/citymun/${city}`,
      `/catalog?mode=psgc&location=citymun%3A${city}&dataset=nhfr`,
    ]) {
      const href = facilityListHref(area, "clinic north", view);
      const restored = facilityRecordReturn(href, city);
      const url = new URL(restored, "https://local.invalid");
      expect(url.searchParams.get("facilitySearch")).toBe("clinic north");
      expect(readFacilityView(url.searchParams.get("facilityView"))).toEqual(view);
      expect(url.hash).toBe("#facility-list-search");
      expect(restored).toBe(href);
    }
  });
  it("rejects external, ambiguous, cross-area and malformed return destinations", () => {
    for (const raw of [
      "https://evil.invalid",
      "//evil.invalid",
      "/\\evil.invalid",
      "/catalog?mode=psgc&location=citymun:0102802&dataset=nhfr",
      "/catalog?mode=psgc&location=citymun:0102801&dataset=bhw",
      "/facilities/citymun/0102802",
      "/%2f%2fevil.invalid",
      ["/facilities", "/catalog"],
      "javascript:alert(1)",
    ]) {
      expect(facilityRecordReturn(raw, city)).toBe(
        `/facilities/citymun/${city}#facility-list-search`,
      );
    }
    expect(readFacilityView('{"listPage":-1}')).toEqual(readFacilityView(null));
    expect(readFacilityView('{"types":[1]}')).toEqual(readFacilityView(null));
    expect(readFacilityView("{")).toEqual(readFacilityView(null));
    expect(readFacilityView("x".repeat(24001))).toEqual(readFacilityView(null));
  });
});
