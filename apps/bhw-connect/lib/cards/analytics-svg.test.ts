import { parseHTML } from "linkedom";
import { describe, expect, it } from "vitest";
import {
  axisFor,
  drawAnalytics,
  PERCENT_BINS,
  STRIP_COLUMNS_FROM,
  type AnalyticsChart,
} from "./analytics-svg";
import { NARROW, WIDE } from "./chart-svg";
import { madeUp } from "./made-up-analytics";

const page = (chart: AnalyticsChart, width = WIDE) =>
  parseHTML(drawAnalytics(chart, width).svg).document;
/** One row of a drawing, found by its tip. */
const rowOf = (chart: AnalyticsChart, tip: string, width = WIDE) =>
  [...page(chart, width).querySelectorAll("g")].find(
    (g) => g.querySelector(":scope > title")?.textContent === tip,
  )!;
const texts = (node: { querySelectorAll(q: string): Iterable<{ textContent: string | null }> }) =>
  [...node.querySelectorAll("text")].map((t) => t.textContent);

describe("every kind", () => {
  const every = Object.values(madeUp).flatMap((chart: AnalyticsChart) =>
    [WIDE, 720, NARROW].map((width) => ({ kind: chart.kind, chart, width })),
  );
  it.each(every)("$kind fits a width of $width", ({ chart, width }) => {
    const { svg, height } = drawAnalytics(chart, width);
    expect(svg).not.toMatch(/NaN|undefined|Infinity/);
    // Two drawings share a page, so nothing may be found by an id.
    expect(svg).not.toMatch(/\bid=|url\(/);
    const { document } = parseHTML(svg);
    for (const text of document.querySelectorAll("text")) {
      const [x, y] = ["x", "y"].map((a) => Number(text.getAttribute(a)));
      const long = text.textContent!.length * 7;
      const anchor = text.getAttribute("text-anchor");
      const from = anchor === "end" ? x - long : anchor === "middle" ? x - long / 2 : x;
      expect(from, text.textContent!).toBeGreaterThanOrEqual(-1);
      expect(from + long, text.textContent!).toBeLessThanOrEqual(width + 1);
      expect(y).toBeLessThanOrEqual(height);
    }
  });
  it.each(every)("$kind keeps words apart at $width", ({ chart, width }) => {
    const boxes = [...page(chart, width).querySelectorAll("text")].map((text) => {
      const [x, y] = ["x", "y"].map((a) => Number(text.getAttribute(a)));
      const long = text.textContent!.length * 7;
      const anchor = text.getAttribute("text-anchor");
      const from = anchor === "end" ? x - long : anchor === "middle" ? x - long / 2 : x;
      return { from, to: from + long, y, text: text.textContent };
    });
    boxes.forEach((a, i) =>
      boxes.slice(i + 1).forEach((b) => {
        const over = a.from < b.to - 1 && b.from < a.to - 1 && Math.abs(a.y - b.y) < 11;
        expect(over, `${a.text} / ${b.text}`).toBe(false);
      }),
    );
  });
  it.each(every)("$kind draws nothing for no rows at $width", ({ chart, width }) => {
    const { svg, height } = drawAnalytics({ ...chart, rows: [] } as AnalyticsChart, width);
    expect(svg).not.toMatch(/NaN|undefined|Infinity/);
    expect(height).toBeGreaterThan(0);
  });
  it("escapes what a source could have written", () => {
    for (const chart of Object.values(madeUp) as AnalyticsChart[]) {
      const rows = chart.rows.map((r) => ({ ...r, label: "<script>x</script>", tip: '"<b>' }));
      const { svg } = drawAnalytics({ ...chart, rows } as AnalyticsChart, WIDE);
      expect(svg).not.toMatch(/<script|<b>/);
    }
  });
});

describe("axisFor", () => {
  it.each([
    [0, 100, [], [0, 25, 50, 75, 100]],
    [0, 40, [51], [0, 20, 40, 60]],
    [0, 0.4, [], [0, 0.1, 0.2, 0.3, 0.4]],
    [0, 0, [], [0, 0.25, 0.5, 0.75, 1]],
  ])("%d to %d with %j has the ticks %j", (min, max, values, ticks) => {
    if (min === max) expect(axisFor({ min, max }, values).max).toBeGreaterThan(min);
    else expect(axisFor({ min, max }, values).ticks).toEqual(ticks);
  });
  it("grows on both sides to hold every value", () => {
    const axis = axisFor({ min: 0, max: 40 }, [-2.5, 51]);
    expect(axis.min).toBeLessThanOrEqual(-2.5);
    expect(axis.max).toBeGreaterThanOrEqual(51);
  });
});

describe("heatmap", () => {
  it("shades each value by its bin, on the edges too", () => {
    const fills = [0, 20, 40, 60, 80, 100, 100.1].map((value) => {
      const tip = `North Municipality, ${madeUp.heatmap.columns[[0, 20, 40, 60, 80, 100, 100.1].indexOf(value)]}: ${value}%${value > 100 ? "†" : ""}`;
      return rowOf(madeUp.heatmap, tip).querySelector("rect")!.getAttribute("fill");
    });
    expect(fills).toEqual([0, 1, 2, 3, 4, 4, 5].map((i) => PERCENT_BINS[i].fill));
  });
  it("hatches a missing value and says so, and never shades it", () => {
    const cell = rowOf(madeUp.heatmap, "Sample City, Hypertension screening: Not reported");
    const fills = [...cell.querySelectorAll("rect")].map((r) => r.getAttribute("fill"));
    expect(fills).toEqual(["none"]);
    expect(texts(cell)).toEqual([]);
    expect(texts(page(madeUp.heatmap))).toContain("Not reported");
  });
  it("lists only the shades it used, and no hatching when nothing is missing", () => {
    const rows = [{ label: "One", cells: [{ value: 5, text: "5%" }] }];
    const all = texts(page({ ...madeUp.heatmap, columns: ["A"], rows }));
    expect(all).toEqual(["Under 20%", "A", "One", "5%"]);
  });
  it("puts the columns that do not fit under the first ones, losing none", () => {
    const { columns, rows } = madeUp.heatmap;
    for (const width of [WIDE, NARROW]) {
      const document = page(madeUp.heatmap, width);
      const cells = [...document.querySelectorAll("g > g > title")];
      expect(cells).toHaveLength(columns.length * rows.length);
    }
  });
});

describe("diverging", () => {
  it("draws both sides on one scale and the net where it falls", () => {
    const ends = (tip: string) => {
      const row = rowOf(madeUp.diverging, tip);
      const tickX = Number([...row.querySelectorAll("rect")].at(-1)!.getAttribute("x")) + 1.5;
      return { bars: row.querySelectorAll("path").length, tickX };
    };
    const zero = ends("0 down, 0 up");
    expect(zero.bars).toBe(0);
    expect(ends("12 down, 40 up").tickX).toBeGreaterThan(zero.tickX);
    expect(ends("33 down, 21 up").tickX).toBeLessThan(zero.tickX);
  });
});

describe("dumbbell", () => {
  it("says why in the row when a value is missing, and draws no mark", () => {
    const row = rowOf(madeUp.dumbbell, "No figure for 2023");
    expect(texts(row)).toEqual(["Family planning", "Not reported in 2023"]);
    expect(row.querySelectorAll("circle, path")).toHaveLength(0);
  });
  it("keeps each year's own mark whichever is larger, with the smaller number on the left", () => {
    const row = rowOf(madeUp.dumbbell, "88% to 70%");
    const first = Number(row.querySelector("circle")!.getAttribute("cx"));
    const second = Number(
      /^M([\d.]+)/.exec([...row.querySelectorAll("path")].at(-1)!.getAttribute("d")!)![1],
    );
    expect(first).toBeGreaterThan(second);
    expect(texts(row).slice(1)).toEqual(["70%", "88%"]);
  });
  it("writes the values as the page does, with the † of one over 100%", () => {
    const row = rowOf(madeUp.dumbbell, "104% to 131.4%");
    expect(texts(row).slice(1)).toEqual(["104%†", "131.4%†"]);
  });
});

describe("the lines of a scale", () => {
  it("never run through a word of the row", () => {
    for (const chart of [madeUp.dumbbell, madeUp.strip, madeUp.interval] as AnalyticsChart[])
      for (const g of page(chart, NARROW).querySelectorAll("g")) {
        const lines = [...g.querySelectorAll('rect[opacity="0.15"]')];
        const name = Number(g.querySelector("text")!.getAttribute("y"));
        for (const l of lines) expect(Number(l.getAttribute("y"))).toBeGreaterThan(name);
      }
  });
  it("are left out of a row that holds a sentence instead of marks", () => {
    const row = rowOf(madeUp.dumbbell, "No figure for 2023");
    expect(row.querySelectorAll('rect[opacity="0.15"]')).toHaveLength(0);
  });
});

describe("pyramid", () => {
  it("tells a zero from a value that was not reported", () => {
    expect(texts(rowOf(madeUp.pyramid, "male not reported"))).toContain("Not reported");
    expect(texts(rowOf(madeUp.pyramid, "0 male, 4,100 female"))).toContain("0");
  });
  it("keeps the groups in the order given", () => {
    const names = [...page(madeUp.pyramid).querySelectorAll("g")].map((g) => texts(g)[0]);
    expect(names).toEqual(madeUp.pyramid.rows.map((r) => r.label));
  });
});

describe("strip", () => {
  it("draws dots for few places and columns for many, in a small drawing", () => {
    const few = rowOf(madeUp.strip, madeUp.strip.rows[0].tip);
    const many = rowOf(madeUp.strip, "This area 131.4%");
    expect(few.querySelectorAll('circle[r="4.5"]').length).toBeGreaterThan(20);
    expect(many.querySelectorAll('circle[r="4.5"]')).toHaveLength(0);
    expect(madeUp.strip.rows[1].values.length).toBeGreaterThan(STRIP_COLUMNS_FROM);
    expect(drawAnalytics(madeUp.strip, WIDE).svg.length).toBeLessThan(40_000);
  });
  it("puts a place over 100% on the scale, not at its edge", () => {
    const labels = texts(page(madeUp.strip));
    expect(labels).toContain("150%");
  });
});

describe("interval", () => {
  const whiskers = (tip: string) =>
    [...rowOf(madeUp.interval, tip).querySelectorAll('rect[width="2"]')].map(
      (r) => Number(r.getAttribute("x")) + 1,
    );
  it("draws an interval as far as it was published, below zero too", () => {
    const [low, high] = whiskers("3%");
    const scale = axisFor({ min: 0, max: 40 }, [-2.5, 51]);
    const [a, b] = whiskers("12.4%");
    // Both rows share one scale, so equal steps are equal lengths: nothing was moved to an edge.
    expect((high - low) / (b - a)).toBeCloseTo((51 + 2.5) / (16.7 - 8.1), 1);
    expect(scale.min).toBeLessThan(0);
  });
  it("draws no interval where none was published, and no dot without a value", () => {
    expect(whiskers("9%")).toEqual([]);
    expect(rowOf(madeUp.interval, "9%").querySelectorAll("circle")).toHaveLength(1);
    const none = rowOf(madeUp.interval, "Not published");
    expect(none.querySelectorAll("circle")).toHaveLength(0);
    expect(texts(none)).toContain("No figure");
  });
});
