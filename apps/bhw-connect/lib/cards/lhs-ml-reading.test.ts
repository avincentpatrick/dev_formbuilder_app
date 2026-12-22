import { describe, expect, it } from "vitest";
import { lhsAreaReading, lhsPlaceReading, type LhsStep, type LhsSystem } from "./lhs-ml-reading";

/** Made-up systems. */
let next = 0;
const system = (over: Partial<LhsSystem>): LhsSystem => ({
  id: ++next,
  system_name: `System ${next}`,
  system_type: "province",
  geo_code: `0102${next}`,
  node_code: null,
  region_code: "01",
  form_status: "level",
  maturity_level: "preparatory",
  boundary_note: null,
  ...over,
});
const steps = (change: Partial<Record<number, Partial<LhsStep>>> = {}): LhsStep[] =>
  Array.from({ length: 10 }, (_, i) => ({
    characteristic_no: i + 1,
    preparatory: true,
    organizational: true,
    functional: true,
    ...change[i + 1],
  }));
const regions = new Map([["01", "Region One"]]);

describe("an area", () => {
  const systems = [
    system({ maturity_level: "functional" }),
    system({ node_code: "01399", system_type: "city" }),
    system({ form_status: "no_form", maturity_level: null }),
    system({ form_status: "not_stated", maturity_level: null }),
    system({ geo_code: null, boundary_note: "Recorded before it was divided." }),
  ];
  const reading = lhsAreaReading({
    systems,
    steps: [
      {
        characteristic_no: 5,
        n_systems: 4,
        n_preparatory: 4,
        n_organizational: 2,
        n_functional: 1,
      },
      {
        characteristic_no: 1,
        n_systems: 4,
        n_preparatory: 4,
        n_organizational: 4,
        n_functional: 3,
      },
    ],
    regions,
    shapes: ["provinces/01.json"],
    national: false,
  });
  it("counts systems and never calls a missing form the lowest level", () => {
    expect(reading.sentence).toBe(
      "1 of the 4 systems in this region with a 2025 form is at the Functional level, the highest.",
    );
    const levels = reading.figures.find((f) => f.id === "levels")!;
    expect(levels.rows.map((r) => r.cells.n)).toEqual([1, 0, 2, 0, 1, 1]);
    expect(reading.headlines.at(-1)?.value).toBe("4 of 5");
    expect(JSON.stringify(reading)).not.toMatch(/average|ranked \d/i);
  });
  it("keeps source order and names the weakest characteristic", () => {
    const figure = reading.figures.find((f) => f.id === "characteristics")!;
    expect(figure.rows.map((r) => r.id)).toEqual(["1", "5"]);
    expect(figure.takeaway).toContain("Information system");
    expect(figure.takeaway).toContain("1 of 4");
  });
  it("draws a city on its own area and leaves a divided record off the map, with the reason", () => {
    expect(reading.map!.places).toHaveLength(4);
    expect(reading.map!.places.some((p) => p.shape === "01399")).toBe(true);
    expect(reading.map!.notes.join(" ")).toContain("Recorded before it was divided.");
  });
  it("reads only the card when it is not opened", () => {
    const card = lhsAreaReading({ systems, shapes: [], national: true });
    expect(card).toMatchObject({ figures: [], map: null, hasMap: true });
    expect(card.sentence).toContain("in the country");
  });
});

describe("a place", () => {
  const read = (over: Partial<LhsSystem>, list = steps()) => {
    const one = system(over);
    return lhsPlaceReading({
      system: one,
      steps: list,
      peers: [one, system({}), system({ maturity_level: "functional" })],
      regions,
      shapes: [],
    });
  };
  it("says what holds the level back", () => {
    const reading = read(
      {},
      steps({ 3: { organizational: false, functional: false }, 5: { organizational: false } }),
    );
    expect(reading.figures[0].takeaway).toBe(
      "2 of 10 characteristics still need the Organizational step before the system can reach the Organizational level.",
    );
    // A later step without an earlier one is shown as the source has it.
    expect(reading.figures[0].rows[4].cells).toEqual({
      preparatory: "Achieved",
      organizational: "Not yet",
      functional: "Achieved",
    });
    expect(reading.headlines).toContainEqual({
      label: "Other systems in the region at the same level",
      value: "1 of 2",
    });
  });
  it("keeps no form, no stated level and an unfinished first level apart", () => {
    const none = read({ form_status: "no_form", maturity_level: null }, []);
    expect(none.state).toBe("partial");
    expect(none.sentence).toContain("no maturity form for 2025");
    const silent = read({ form_status: "not_stated", maturity_level: null });
    expect(silent.sentence).toContain("states no maturity level");
    expect(silent.headlines.some((h) => h.label === "Level")).toBe(false);
    expect(
      read({ maturity_level: "ongoing" }, steps({ 1: { preparatory: false } })).sentence,
    ).toContain("had not yet completed");
  });
  it("marks this place in the region's list", () => {
    const rows = read({ system_name: "Here" }).figures.find((f) => f.id === "systems")!.rows;
    expect(rows.filter((r) => r.label.endsWith("(this place)")).map((r) => r.label)).toEqual([
      "Here (this place)",
    ]);
  });
});
