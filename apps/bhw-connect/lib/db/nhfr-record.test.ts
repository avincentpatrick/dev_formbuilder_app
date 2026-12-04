import { beforeEach, expect, it, vi } from "vitest";
const mock = vi.hoisted(() => ({ client: vi.fn() }));
vi.mock("./supabase", () => ({ createSupabaseServerClient: mock.client }));
import { readNhfrRecord } from "./nhfr-record";
const row = {
  facility_code: "DOH000001",
  facility_name: "Synthetic station",
  facility_type: "Clinic",
  ownership_major: "Government",
  ownership_sub: null,
  geo_code: "0102801",
  barangay_geo_code: null,
  source_barangay_name: null,
  bed_capacity: 0,
  licensing_status: null,
  email: "must-not-publish@example.invalid",
};
function query(data: unknown, error: unknown = null) {
  return {
    select: vi.fn().mockReturnThis(),
    eq: vi.fn().mockReturnThis(),
    maybeSingle: vi.fn().mockResolvedValue({ data, error }),
  };
}
beforeEach(() => vi.clearAllMocks());
it("reads only the exact published snapshot and full code using a public projection", async () => {
  const ds = query({ dataset_id: 42 });
  const q = query(row);
  const from = vi.fn().mockReturnValueOnce(ds).mockReturnValueOnce(q);
  mock.client.mockReturnValue({ from });
  const result = await readNhfrRecord("nhfr-2026-09", "DOH000001");
  expect(ds.eq.mock.calls).toEqual([
    ["slug", "nhfr-2026-09"],
    ["status", "published"],
  ]);
  expect(q.eq.mock.calls).toEqual([
    ["dataset_id", 42],
    ["facility_code", "DOH000001"],
  ]);
  expect(q.select.mock.calls[0][0]).toBe(
    "facility_code, facility_name, facility_type, ownership_major, ownership_sub, geo_code, barangay_geo_code, source_barangay_name, bed_capacity, licensing_status",
  );
  expect(result.state).toBe("available");
  expect(JSON.stringify(result)).not.toContain("must-not-publish");
});
it("never falls back to another snapshot or name", async () => {
  for (const [snapshot, code] of [
    ["nhfr-2025-09", "DOH000001"],
    ["nhfr-2026-09", ""],
    ["nhfr-2026-09", "../DOH000001"],
  ])
    expect(await readNhfrRecord(snapshot, code)).toEqual({ state: "missing" });
  expect(mock.client).not.toHaveBeenCalled();
});
it("distinguishes absent, unpublished, duplicate, failed and inconsistent reads", async () => {
  for (const [ds, q, expected] of [
    [query(null), query(row), "missing"],
    [query(null, { message: "failure" }), query(row), "failed"],
    [query({ dataset_id: 42 }), query(null), "missing"],
    [query({ dataset_id: 42 }), query(null, { message: "duplicate rows" }), "failed"],
    [query({ dataset_id: 42 }), query({ ...row, facility_code: "OTHER" }), "failed"],
  ] as const) {
    mock.client.mockReturnValue({ from: vi.fn().mockReturnValueOnce(ds).mockReturnValueOnce(q) });
    expect(await readNhfrRecord("nhfr-2026-09", "DOH000001")).toEqual({ state: expected });
  }
  mock.client.mockImplementationOnce(() => {
    throw Error("offline");
  });
  expect(await readNhfrRecord("nhfr-2026-09", "DOH000001")).toEqual({ state: "failed" });
});
