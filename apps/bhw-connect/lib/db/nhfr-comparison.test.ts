import { beforeEach, expect, it, vi } from "vitest";
const mock = vi.hoisted(() => ({ read: vi.fn() }));
vi.mock("./nhfr-record", () => ({ readNhfrRecord: mock.read }));
import { readNhfrComparison } from "./nhfr-comparison";
const snapshot = "nhfr-2026-09";
const area = "0102801";
beforeEach(() => mock.read.mockReset());
it("bounds exact distinct selections before reading any records", async () => {
  for (const [s, a, c] of [
    [snapshot, area, []],
    [snapshot, area, ["a"]],
    [snapshot, area, ["a", "a"]],
    [snapshot, area, ["a", "b", "c", "d"]],
    [snapshot, area, ["a", "../b"]],
    [snapshot, [area], ["a", "b"]],
    ["nhfr-2025-09", area, ["a", "b"]],
  ]) {
    expect(await readNhfrComparison(s, a, c)).toEqual({ state: "invalid" });
  }
  expect(mock.read).not.toHaveBeenCalled();
});
it("preserves exact codes and chosen order for records from one snapshot and municipality", async () => {
  mock.read.mockImplementation(async (snapshot, code) => ({
    state: "available",
    value: { snapshot, citymunCode: area, facility: { facilityCode: code } },
  }));
  const result = await readNhfrComparison(snapshot, area, ["DOH000002", "DOH000001"]);
  expect(result).toMatchObject({
    state: "available",
    area,
    records: [
      { facility: { facilityCode: "DOH000002" } },
      { facility: { facilityCode: "DOH000001" } },
    ],
  });
  expect(mock.read.mock.calls).toEqual([
    [snapshot, "DOH000002"],
    [snapshot, "DOH000001"],
  ]);
});
it("never returns a partial comparison or substitutes another municipality", async () => {
  for (const [second, state] of [
    [{ state: "missing" }, "missing"],
    [{ state: "failed" }, "failed"],
    [{ state: "available", value: { citymunCode: "0102802" } }, "missing"],
  ]) {
    mock.read
      .mockResolvedValueOnce({ state: "available", value: { citymunCode: area } })
      .mockResolvedValueOnce(second);
    expect(await readNhfrComparison(snapshot, area, ["a", "b"])).toEqual({ state });
  }
});
