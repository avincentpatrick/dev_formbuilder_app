import { describe, expect, it } from "vitest";
import { liphAreaReading, liphPlaceReading, type LiphCount, type LiphPlan } from "./liph-reading";

/** Made-up plans and counts. */
const count = (
  plan_year: number,
  breakdown: LiphCount["breakdown"],
  category_no: number,
  n_items: number,
  label = `${breakdown} ${category_no}`,
): LiphCount => ({ plan_year, breakdown, category_no, label, n_items });
const year = (y: number, payers: [number, number][]): LiphCount[] => {
  const all = payers.reduce((sum, [, n]) => sum + n, 0);
  return [
    count(y, "all", 0, all, "All items"),
    ...payers.map(([no, n]) => count(y, "payer", no, n)),
    count(y, "program", 2, all),
    count(y, "expense", 3, all),
  ];
};
const plan = (geo_code: string, years: Record<number, number>): LiphPlan => ({
  id: Number(geo_code),
  plan_name: `Place ${geo_code}`,
  geo_code,
  node_code: null,
  region_code: "01",
  years: Object.entries(years).map(([y, n_items]) => ({ plan_year: Number(y), n_items })),
});
const regions = new Map([["01", "Region A"]]);
const shapes = ["provinces/01.json"];
const country = year(2026, [
  [1, 50],
  [3, 30],
  [7, 20],
]);

describe("a place", () => {
  const here = plan("01001", { 2026: 40 });
  const read = (counts: LiphCount[], own = here) =>
    liphPlaceReading({
      plan: own,
      counts,
      country: [...country, ...year(2027, [[1, 10]])],
      peers: [own, plan("01002", {})],
      regions,
      shapes,
    });
  it("says who pays most often, beside the country", () => {
    const reading = read(
      year(2026, [
        [1, 30],
        [7, 10],
      ]),
    );
    expect(reading.sentence).toBe(
      "Place 01001 lists 40 items for 2026. The payer named most often is “payer 1”, for 75% of items for 2026.",
    );
    const payers = reading.figures.find((f) => f.id === "payers")!;
    expect(payers.rows.map((r) => r.cells)).toEqual([
      { n: 30, share: 75, country: 50 },
      { n: 0, share: 0, country: 30 },
      { n: 10, share: 25, country: 20 },
    ]);
  });
  it("does not call unfunded items a payer", () => {
    const reading = read(
      year(2026, [
        [1, 10],
        [7, 30],
      ]),
    );
    expect(reading.sentence).toContain("has no funding source yet: 75% of items");
    expect(reading.sentence).not.toContain("payer named most often");
  });
  it("starts at the first year with items and names the missing ones", () => {
    const reading = read(year(2027, [[1, 10]]), plan("01001", { 2027: 10 }));
    expect(reading.headlines[0]).toEqual({ label: "Items planned for 2027", value: "10" });
    const years = reading.figures.find((f) => f.id === "years")!;
    expect(years.takeaway).toBe("The source has no items here for 2026 and 2028.");
    expect(years.rows[0].cells.n).toBe("No items");
    expect(years.rows[0].bar).toBeUndefined();
  });
  it("reads no items as incomplete, never as no plan or zero", () => {
    const reading = read([], plan("01001", {}));
    expect(reading.state).toBe("partial");
    expect(reading.reason).toContain("does not mean that the place has no plan");
    expect(reading.headlines).toEqual([]);
    expect(reading.figures.map((f) => f.id)).toEqual(["plans"]);
  });
});

describe("an area", () => {
  const plans = [
    plan("01001", { 2026: 60, 2027: 5 }),
    plan("01002", { 2026: 40 }),
    plan("01003", {}),
  ];
  const reading = liphAreaReading({
    plans,
    counts: [...country, ...year(2027, [[1, 5]])],
    regions,
    shapes,
    national: true,
  });
  it("counts plans with items against all plans", () => {
    expect(reading.sentence).toContain("2 of the 3 plans in the country have items for 2026.");
    expect(reading.headlines[0].value).toBe("2 of 3");
    expect(reading.figures.map((f) => f.id)).toEqual([
      "payers",
      "programs",
      "expenses",
      "years",
      "plans",
    ]);
    expect(reading.figures.at(-1)!.rows[2].cells).toEqual({
      y2026: null,
      y2027: null,
      y2028: null,
    });
  });
  it("maps whether there are items, one year at a time, and never how many", () => {
    const map = reading.map!;
    expect(map.layers.map((l) => l.takeaway)).toEqual([
      "2 of 3 plans have items for 2026.",
      "1 of 3 plans has items for 2027.",
      "0 of 3 plans have items for 2028.",
    ]);
    expect(map.layers[0].results["01003"]).toEqual({ group: "none" });
  });
  it("gives no peso amount anywhere and says why", () => {
    const text = JSON.stringify(reading);
    expect(text).not.toMatch(/₱|PHP|million|billion/i);
    for (const id of ["payers", "programs", "expenses"])
      expect(reading.figures.find((f) => f.id === id)!.notes.join(" ")).toContain("held back");
  });
  it("stays readable when no plan has items", () => {
    const empty = liphAreaReading({
      plans: [plan("01003", {})],
      counts: [],
      regions,
      shapes,
      national: false,
    });
    expect(empty.state).toBe("partial");
    expect(empty.figures.map((f) => f.id)).toEqual(["plans"]);
  });
});
