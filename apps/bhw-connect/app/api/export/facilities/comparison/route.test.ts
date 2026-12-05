import { expect, it, vi } from "vitest";
import { parse } from "csv-parse/sync";
const mock = vi.hoisted(() => ({ read: vi.fn() }));
vi.mock("@/lib/db/nhfr-comparison", () => ({ readNhfrComparison: mock.read }));
import { GET } from "./route";
const facility = {
  facilityCode: "DOH00001",
  facilityName: "=Synthetic clinic",
  facilityType: "Clinic",
  ownershipMajor: "Government",
  ownershipSub: null,
  barangayName: null,
  barangayGeoCode: null,
  bedCapacity: 0,
  licensingStatus: null,
  email: "not-public@example.invalid",
};
it("downloads the chosen order with the same missing-value labels and source context as the screen", async () => {
  mock.read.mockResolvedValue({
    state: "available",
    area: "0102801",
    records: [
      { facility },
      {
        facility: {
          ...facility,
          facilityCode: "DOH00002",
          facilityName: 'Synthetic "hospital"',
          ownershipMajor: "Private",
          bedCapacity: 1234,
        },
      },
    ],
  });
  const response = await GET(
    new Request(
      "http://localhost/?snapshot=nhfr-2026-09&area=0102801&facility=DOH00001&facility=DOH00002",
    ),
  );
  expect(response.status).toBe(200);
  expect(mock.read).toHaveBeenCalledWith("nhfr-2026-09", "0102801", ["DOH00001", "DOH00002"]);
  expect(response.headers.get("Cache-Control")).toBe("no-store");
  const text = await response.text();
  expect(text).not.toContain("not-public");
  const rows = parse<Record<string, string>>(text, { bom: true, columns: true });
  expect(rows).toHaveLength(2);
  expect(rows[0]).toMatchObject({
    Facility: "'=Synthetic clinic",
    "Facility code": "DOH00001",
    "Recorded bed capacity": "Not recorded",
    "Barangay recorded in source": "Not stated",
    "Licensing label in this snapshot": "Licence status not stated",
    Snapshot: "September 2026",
    Retrieved: "2026-09-05",
  });
  expect(rows[1]).toMatchObject({
    Facility: 'Synthetic "hospital"',
    "Facility code": "DOH00002",
    Ownership: "Private",
    "Recorded bed capacity": "1234",
  });
  const header = parse(text, { bom: true })[0];
  expect(new Set(header).size).toBe(header.length);
});
it.each([
  ["invalid", 400],
  ["missing", 404],
  ["failed", 503],
])("refuses %s comparisons without producing a partial file", async (state, status) => {
  mock.read.mockResolvedValue({ state });
  const response = await GET(new Request("http://localhost/"));
  expect(response.status).toBe(status);
  expect(response.headers.get("Content-Disposition")).toBeNull();
  expect(await response.json()).toHaveProperty("error");
});
