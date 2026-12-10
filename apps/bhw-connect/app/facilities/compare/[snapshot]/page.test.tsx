import { renderToStaticMarkup } from "react-dom/server";
import { expect, it, vi } from "vitest";
const mock = vi.hoisted(() => ({ read: vi.fn() }));
vi.mock("@/lib/db/nhfr-comparison", () => ({ readNhfrComparison: mock.read }));
vi.mock("@/lib/db/geo", () => ({ getGeoByCode: async () => ({ geoName: "Synthetic town" }) }));
import Page from "./page";
const props = {
  params: Promise.resolve({ snapshot: "nhfr-2026-09" }),
  searchParams: Promise.resolve({
    area: "0102801",
    facility: ["a", "b"],
    returnTo: "https://evil.invalid",
  }),
};
it("renders safe source-labelled comparison values and an internal return destination", async () => {
  const facility = {
    facilityCode: "a",
    facilityName: "<script>synthetic</script>",
    facilityType: "Clinic",
    ownershipMajor: "Government",
    ownershipSub: null,
    barangayName: null,
    barangayGeoCode: null,
    bedCapacity: 0,
    licensingStatus: null,
  };
  mock.read.mockResolvedValue({
    state: "available",
    area: "0102801",
    records: [
      { facility },
      { facility: { ...facility, facilityCode: "b", facilityName: "Synthetic hospital" } },
    ],
  });
  const html = renderToStaticMarkup(await Page(props));
  expect(html).toContain("&lt;script&gt;synthetic&lt;/script&gt;");
  expect(html).not.toContain("evil.invalid");
  expect(html).toContain("Not recorded");
  expect(html).toContain("Licence status not stated");
  expect(html).toContain("does not rank facilities");
  expect(html).toContain("Download comparison (CSV)");
  expect(html).toContain("September 2026 snapshot");
});
it("distinguishes invalid/missing selections from retryable read failures", async () => {
  for (const state of ["invalid", "missing"]) {
    mock.read.mockResolvedValue({ state });
    const html = renderToStaticMarkup(await Page(props));
    expect(html).toContain("Comparison unavailable");
    expect(html).not.toContain("Download comparison (CSV)");
  }
  mock.read.mockResolvedValue({ state: "failed" });
  await expect(Page(props)).rejects.toThrow("Facility comparison read unavailable");
});
