import { beforeEach, expect, it, vi } from "vitest";
import { renderToStaticMarkup } from "react-dom/server";
const mocks = vi.hoisted(() => ({ read: vi.fn(), geo: vi.fn() }));
vi.mock("@/lib/db/nhfr-record", () => ({ readNhfrRecord: mocks.read }));
vi.mock("@/lib/db/geo", () => ({ getGeoByCode: mocks.geo }));
vi.mock("next/navigation", () => ({
  notFound: () => {
    throw Error("NOT_FOUND");
  },
}));
import Page from "./page";
const props = {
  params: Promise.resolve({ snapshot: "nhfr-2026-09", facilityCode: "DOH000001" }),
  searchParams: Promise.resolve({ returnTo: "https://evil.invalid" }),
};
beforeEach(() => {
  mocks.geo.mockResolvedValue({ geoName: "Synthetic municipality" });
  mocks.read.mockResolvedValue({
    state: "available",
    value: {
      snapshot: "nhfr-2026-09",
      citymunCode: "0102801",
      facility: {
        facilityCode: "DOH000001",
        facilityName: "Synthetic <station>",
        facilityType: "Clinic",
        ownershipMajor: "Government",
        ownershipSub: null,
        barangayName: null,
        barangayGeoCode: null,
        bedCapacity: 0,
        licensingStatus: null,
      },
    },
  });
});
it("shows the snapshot, safe source fields and careful missing-value labels", async () => {
  const html = renderToStaticMarkup(await Page(props));
  for (const text of [
    "September 2026",
    "DOH000001",
    "Synthetic &lt;station&gt;",
    "Not stated",
    "Not recorded",
    "Licence status not stated",
    "not current compliance",
    "5 September 2026",
  ])
    expect(html).toContain(text);
  expect(html).not.toContain("evil.invalid");
  expect(html).toContain("/facilities/citymun/0102801#facility-list-search");
});
it("missing records get not-found while failed reads remain retryable errors", async () => {
  mocks.read.mockResolvedValueOnce({ state: "missing" });
  await expect(Page(props)).rejects.toThrow("NOT_FOUND");
  mocks.read.mockResolvedValueOnce({ state: "failed" });
  await expect(Page(props)).rejects.toThrow("Facility record read unavailable");
});
