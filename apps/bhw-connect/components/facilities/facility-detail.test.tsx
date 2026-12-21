import { expect, it } from "vitest";
import { renderToStaticMarkup } from "react-dom/server";
import { parseHTML } from "linkedom";
import { readFacilityView } from "@/lib/facilities/record-navigation";
import { FacilityList } from "./facility-list";
import { TypeBreakdown } from "./type-breakdown";
import { searchFacilities, facilitySearchQuery } from "@/lib/facilities/search";
import type { NhfrFacility } from "@/lib/db/nhfr";
const row: NhfrFacility = {
  facilityCode: "synthetic-2",
  facilityName: "Station 2 with a very long complete name",
  facilityType: "Clinic",
  ownershipMajor: "Government",
  ownershipSub: null,
  barangayName: "North",
  barangayGeoCode: null,
  bedCapacity: 0,
  licensingStatus: null,
};
const rows = [
  { ...row, facilityCode: "synthetic-10", facilityName: "Station 10", barangayName: null },
  row,
];
it("record links preserve a later list page while a new search starts at page one", () => {
  const many = Array.from({ length: 30 }, (_, i) => ({
    ...row,
    facilityCode: `synthetic-${i}`,
    facilityName: `Station ${i}`,
  }));
  const { document } = parseHTML(
    renderToStaticMarkup(
      <FacilityList
        facilities={many}
        expectedCount={30}
        areaHref="/facilities/citymun/0102801"
        view={{ ...readFacilityView(null), listPage: 1, listSort: "type" }}
      />,
    ),
  );
  const href = document.querySelector('a[href*="/facilities/records/"]')!.getAttribute("href")!;
  const back = new URL(
    new URL(href, "https://local.invalid").searchParams.get("returnTo")!,
    "https://local.invalid",
  );
  expect(readFacilityView(back.searchParams.get("facilityView"))).toMatchObject({
    listPage: 1,
    listSort: "type",
  });
  expect(document.querySelector('nav[aria-label="Facility list pages"]')?.textContent).toContain(
    "Page 2 of 2",
  );
  const formView = document.querySelector('input[name="facilityView"]')!.getAttribute("value");
  expect(readFacilityView(formView)).toMatchObject({ listPage: 0, listSort: "type" });
});
it("keeps off-page comparison choices in navigation and disables a fourth choice", () => {
  const many = Array.from({ length: 30 }, (_, i) => ({
    ...row,
    facilityCode: `synthetic-${i}`,
    facilityName: `Station ${i}`,
  }));
  const selected = many.slice(0, 3);
  const view = {
    ...readFacilityView(null),
    listPage: 1,
    compare: selected.map((f) => f.facilityCode),
  };
  const { document } = parseHTML(
    renderToStaticMarkup(
      <FacilityList
        facilities={many}
        expectedCount={30}
        areaHref="/facilities/citymun/0102801"
        view={view}
        comparison={{ area: "0102801", selected, onChange: () => {} }}
      />,
    ),
  );
  const tray = document.querySelector('section[aria-label="Selected facilities for comparison"]')!;
  expect(tray.textContent).toContain("3 of 3 selected");
  expect(tray.querySelectorAll("li")).toHaveLength(3);
  const href = tray.querySelector("a")!.getAttribute("href")!;
  const url = new URL(href, "https://local.invalid");
  expect(url.searchParams.getAll("facility")).toEqual(view.compare);
  expect(
    readFacilityView(
      new URL(url.searchParams.get("returnTo")!, "https://local.invalid").searchParams.get(
        "facilityView",
      ),
    ),
  ).toMatchObject({ listPage: 1, compare: view.compare });
  expect(
    readFacilityView(document.querySelector('input[name="facilityView"]')!.getAttribute("value")),
  ).toMatchObject({ listPage: 0, compare: view.compare });
  const controls = document.querySelectorAll('input[type="checkbox"]');
  expect(controls.length).toBeGreaterThan(0);
  expect(Array.from(controls).every((el) => el.hasAttribute("disabled"))).toBe(true);
});
it("does not offer malformed source codes as comparison choices", () => {
  const { document } = parseHTML(
    renderToStaticMarkup(
      <FacilityList
        facilities={[{ ...row, facilityCode: "unsupported code" }]}
        expectedCount={1}
        areaHref="/facilities/citymun/0102801"
        view={readFacilityView(null)}
        comparison={{ area: "0102801", selected: [], onChange: () => {} }}
      />,
    ),
  );
  const controls = document.querySelectorAll('input[type="checkbox"]');
  expect(controls.length).toBeGreaterThan(0);
  expect(Array.from(controls).every((el) => el.hasAttribute("disabled"))).toBe(true);
  expect(document.querySelector("section")!.textContent).toContain(
    "Comparison unavailable for this code",
  );
});
function list(facilities: NhfrFacility[] | null, expectedCount = 2, query = "") {
  return renderToStaticMarkup(
    <FacilityList
      facilities={facilities}
      expectedCount={expectedCount}
      query={query}
      areaHref="/facilities/citymun/0102801"
    />,
  );
}
it("distinguishes unavailable, true zero, partial and no-match lists", () => {
  expect(list(null)).toContain("could not be loaded");
  expect(list([])).toContain("not a reported zero");
  expect(list([], 0)).toContain("No health facilities are on the DOH registry");
  expect(list([row])).toContain("Incomplete list");
  expect(list(rows, 2, "impossible")).toContain("No facilities match this search");
  expect(list(rows, 2, "impossible")).not.toContain("No health facilities are on");
});
it("searches name/type/barangay without mutating or truncating the source list", () => {
  expect(searchFacilities(rows, "CLINIC north")).toEqual([row]);
  expect(searchFacilities(rows, "station").map((r) => r.facilityCode)).toEqual([
    "synthetic-2",
    "synthetic-10",
  ]);
  expect(rows[0].facilityCode).toBe("synthetic-10");
  const html = list(rows, 2, "north");
  expect(html).toContain(row.facilityName);
  expect(html).toContain("1 matching facility of 2 loaded");
  expect(html).toContain("Area totals, map and map downloads stay unchanged");
  expect(html).toContain("Matching-facility downloads follow this search");
  expect(html).toContain('name="facilitySearch"');
  expect(html).toContain("Licence status not stated");
  expect(facilitySearchQuery(["a", "b"])).toBe("");
  expect(facilitySearchQuery("x".repeat(300))).toHaveLength(200);
});
it("refuses to turn failed or incomplete type reads into zero", () => {
  const render = (items: Parameters<typeof TypeBreakdown>[0]["items"], count: number) =>
    renderToStaticMarkup(<TypeBreakdown items={items} expectedCount={count} />);
  expect(render(null, 0)).toContain("could not be loaded");
  expect(render([], 3)).toContain("not a reported zero");
  expect(render([], 0)).toContain("No health facilities are on");
  expect(
    render([{ facilityType: "Clinic", nFacilities: 1, nGovernment: 1, nPrivate: 0 }], 3),
  ).toContain("Incomplete type detail");
});
