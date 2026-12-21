import { describe, expect, it } from "vitest";
import {
  hscAreaReading,
  hscMap,
  hscPlaceReading,
  hscTally,
  hscValue,
  hscVerdict,
  type HscCount,
  type HscIndicator,
  type HscLgu,
  type HscResult,
} from "./lgu-hsc-reading";

/** Made-up indicators and results. */
const indicator = (id: number, over: Partial<HscIndicator> = {}): HscIndicator => ({
  id,
  indicator_no: 600 + id,
  label: `Indicator ${id}`,
  category: "Group",
  unit: "percent",
  target_value: 90,
  value_only_reason: null,
  supplied_by: "LGU",
  ...over,
});
const result = (
  indicator_id: number,
  result_value: number | null,
  result_status: HscResult["result_status"] = result_value === null ? "not_reported" : "reported",
): HscResult => ({ indicator_id, result_value, result_status });
const lgu = (geo_code: string, results: HscResult[], over: Partial<HscLgu> = {}): HscLgu => ({
  id: Number(geo_code),
  geo_code,
  node_code: null,
  name: `Place ${geo_code}`,
  lgu_type: "province",
  region_code: "01",
  province_code: null,
  results,
  ...over,
});
const indicators = [
  indicator(1),
  indicator(2, { unit: "yes_no", target_value: 100 }),
  indicator(3, {
    unit: "per_100k",
    target_value: null,
    value_only_reason: "The target is in another unit.",
  }),
  indicator(4),
  indicator(5),
];
const here = lgu("01001", [
  result(1, 90),
  result(2, 0),
  result(3, 450.26),
  result(4, null),
  result(5, null, "not_applicable"),
]);

describe("one result", () => {
  it("says yes and no as words and keeps each unit", () => {
    expect(hscValue(100, "yes_no")).toBe("Yes");
    expect(hscValue(0, "yes_no")).toBe("No");
    expect(hscValue(450.26, "per_100k")).toBe("450.3 per 100,000 people");
    expect(hscValue(null, "percent", "not_reported")).toBe("Not reported");
    expect(hscValue(null, "percent", "not_applicable")).toBe("Not applicable");
  });
  it("meets a target at exactly the target, and gives no verdict without one", () => {
    expect(hscVerdict(indicators[0], result(1, 90)).key).toBe("met");
    expect(hscVerdict(indicators[0], result(1, 89.99)).key).toBe("not_met");
    expect(hscVerdict(indicators[2], result(3, 450)).label).toBe("No verdict");
    expect(hscVerdict(indicators[0], result(1, null)).key).toBe("not_reported");
  });
  it("counts only reported indicators with a target", () => {
    expect(hscTally(indicators, here.results)).toEqual({ met: 1, rated: 2, notReported: 1 });
  });
});

describe("a place", () => {
  const read = (place: HscLgu) =>
    hscPlaceReading({
      lgu: place,
      indicators,
      peers: [place, lgu("01002", [result(1, 95)])],
      peersText: "in the same region",
      shapes: ["provinces/01.json"],
      mapLgus: [place],
      hasMap: true,
    });
  it("states the count without calling it a score", () => {
    const reading = read(here);
    expect(reading.sentence).toBe(
      "Place 01001 met 1 of the 2 national targets it reported on in 2024.",
    );
    expect(reading.figures[0].takeaway).toBe("1 reported target was not met: “Indicator 2”.");
    expect(reading.figures[0].notes.join(" ")).toContain("The target is in another unit.");
    expect(reading.figures.find((f) => f.id === "peers")!.notes[0]).toContain(
      "not an official score",
    );
  });
  it("keeps a percentage over 100 as reported, with a warning", () => {
    const [row] = read(lgu("01003", [result(1, 133.2)])).figures[0].rows;
    expect(row.cells).toMatchObject({ result: "133.2%", value: 133.2, verdict: "Target met" });
    expect(row.note).toContain("Over 100%");
  });
  it("does not read nothing reported as a missed target", () => {
    const reading = read(lgu("01004", [result(1, null)]));
    expect(reading.state).toBe("partial");
    expect(reading.sentence).toContain("reported no indicator");
    expect(reading.figures[0].rows[0].cells.verdict).toBe("Not reported");
  });
});

describe("an area", () => {
  const count = (
    no: number,
    lgu_type: HscCount["lgu_type"],
    met: number | null,
    reported: number,
  ) => ({
    indicator_no: 600 + no,
    lgu_type,
    n_lgus: 4,
    n_reported: reported,
    n_not_reported: 4 - reported,
    n_not_applicable: 0,
    n_met: met,
  });
  const counts = [
    count(1, "province", 1, 2),
    count(2, "province", 1, 4),
    count(3, "province", null, 4),
    count(1, "municipality", 0, 4),
  ];
  const reading = hscAreaReading({
    indicators,
    counts,
    lgus: [here],
    shapes: [],
    national: false,
    sga: false,
  });
  it("compares one LGU type at a time, among those that reported", () => {
    expect(reading.sentence).toBe(
      "“Indicator 2” was the target met least often by provinces in this region: 1 of the 4 that reported it.",
    );
    expect(reading.figures.map((f) => f.id)).toEqual([
      "targets-province",
      "targets-municipality",
      "lgus-province",
    ]);
    const row = reading.figures[0].rows.find((r) => r.id === "603")!;
    expect(row.bar).toBeUndefined();
    expect(row.cells.met).toBeNull();
  });
});

describe("the map", () => {
  it("shows one line of the scorecard once, even when each LGU type has its own number", () => {
    const shared = [indicator(1, { label: "Plan" }), indicator(2, { label: "Plan" })];
    const map = hscMap(
      [
        lgu("01001", [result(1, 95)]),
        lgu("0100200", [result(2, 10)], { lgu_type: "city", node_code: "01399" }),
      ],
      shared,
      [],
    );
    expect(map.layers).toHaveLength(1);
    expect(map.layers[0].takeaway).toBe(
      "Target of 90% met by 1 of 1 province and 0 of 1 independent city that reported.",
    );
    expect(map.layers[0].results["0100200"]).toEqual({
      group: "not_met",
      text: "Target not met (10%)",
    });
    expect(map.places.find((p) => p.code === "0100200")!.shape).toBe("01399");
  });
});
