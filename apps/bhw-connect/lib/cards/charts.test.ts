import { describe, expect, it } from "vitest";
import { parseHTML } from "linkedom";
import { madeUpReading } from "@/components/cards/made-up-cards";
import { drawChart, NARROW, WIDE } from "./chart-svg";
import { cardChart, chartNotes, type CardChart } from "./charts";
import { CARDS } from "./registry";
import type { CardFigure, CardId } from "./types";
import { cardVisualsOn } from "./visuals";

type Kind<K extends CardChart["kind"]> = Extract<CardChart, { kind: K }>;
function chartOf<K extends CardChart["kind"]>(
  card: CardId,
  scope: "country" | "place",
  id: string,
  kind: K,
): { chart: Kind<K>; figure: CardFigure } {
  const { figures } = madeUpReading(card, scope);
  const figure = figures.find((f) => f.id === id)!;
  const chart = cardChart(card, figure, figures)!;
  expect(chart.kind).toBe(kind);
  return { chart: chart as Kind<K>, figure };
}
const every = CARDS.flatMap((card) =>
  (["country", "place"] as const).flatMap((scope) => {
    const { figures } = madeUpReading(card.id, scope);
    return figures.flatMap((figure) => {
      const chart = cardChart(card.id, figure, figures);
      return chart ? [{ name: `${card.id} ${scope} ${figure.id}`, chart, figure }] : [];
    });
  }),
);

it("only the word on turns the visuals on", () => {
  expect(["on", " ON "].map((v) => cardVisualsOn(v))).toEqual([true, true]);
  expect(["", "off", "true", "1", "only"].some((v) => cardVisualsOn(v))).toBe(false);
});

describe("local health system maturity", () => {
  it("draws every registered system once, in the order of the levels", () => {
    const { chart, figure } = chartOf("lhs-ml", "country", "levels", "stacked");
    expect(chart.rows).toHaveLength(1);
    expect(chart.rows[0].parts.map((p) => p.n)).toEqual(figure.rows.map((r) => r.cells.n));
  });
  it("counts the same systems by region, in source order, and tells no form from not stated", () => {
    const { chart, figure } = chartOf("lhs-ml", "country", "systems", "stacked");
    expect(chart.rows.map((r) => r.label)).toEqual(["Region A", "Region B"]);
    expect(chart.rows.flatMap((r) => r.parts).reduce((sum, p) => sum + p.n, 0)).toBe(
      figure.rows.length,
    );
    expect(new Set(chart.rows[0].parts.map((p) => p.fill)).size).toBe(6);
  });
  it("draws one region's systems at a place, where no other figure does", () => {
    expect(chartOf("lhs-ml", "place", "systems", "stacked").chart.rows).toHaveLength(1);
  });
  it("shows each step of each characteristic as a share of the systems with a form", () => {
    const { chart } = chartOf("lhs-ml", "country", "characteristics", "panels");
    expect(chart.panels).toEqual(["Preparatory", "Organizational", "Functional"]);
    expect(chart.rows[0].cells.map((c) => c.text)).toEqual(["6 of 6", "5 of 6", "1 of 6"]);
    expect(chart.rows[0].cells[2].share).toBeCloseTo(100 / 6);
  });
});

describe("LGU health scorecard", () => {
  it("splits each target into states that add up, and leaves out what has no verdict", () => {
    const { chart, figure } = chartOf("lgu-hsc", "country", "targets-province", "stacked");
    expect(chart.rows).toHaveLength(4);
    expect(chart.rows[0].parts.map((p) => p.n)).toEqual([6, 2, 1, 1]);
    expect(chart.about).toContain("One indicator with no verdict is in the table only.");
    expect(figure.rows).toHaveLength(5);
  });
  it("puts a reported percentage beside its target, with a shape for the verdict", () => {
    const { chart } = chartOf("lgu-hsc", "place", "results", "dots");
    expect(chart.rows.map((r) => [r.value, r.target, r.shape])).toEqual([
      [96.5, 95, "dot"],
      [12, 30, "diamond"],
      [15, undefined, "dot"],
      [133.2, 73.62, "dot"],
    ]);
  });
  it("says when a value is over 100% and never draws it outside the scale", () => {
    const { chart } = chartOf("lgu-hsc", "place", "results", "dots");
    expect(chart.about).toContain("over 100% and is not drawn to scale");
    const { svg } = drawChart(chart, WIDE);
    expect(svg).toContain("133.2%");
    for (const [, cx] of svg.matchAll(/cx="([\d.]+)"/g)) expect(Number(cx)).toBeLessThan(WIDE);
  });
  it("draws no chart that would line LGUs up by their targets", () => {
    for (const scope of ["country", "place"] as const) {
      const { figures } = madeUpReading("lgu-hsc", scope);
      const lists = figures.filter((f) => f.id.startsWith("lgus-") || f.id === "peers");
      expect(lists.length).toBeGreaterThan(0);
      for (const figure of lists) expect(cardChart("lgu-hsc", figure, figures)).toBeNull();
    }
  });
});

describe("investment plan", () => {
  it("orders categories by share, beside the country, and keeps unfunded apart", () => {
    const { chart } = chartOf("liph", "place", "payers", "bars");
    expect(chart.rows.map((r) => [r.label, r.value, r.reference])).toEqual([
      ["Central office example", 45, 45],
      ["Province example", 35, 35],
      ["No funding source yet", 20, 20],
    ]);
    expect(chart.rows[2].fill).not.toBe(chart.rows[0].fill);
    for (const id of ["programs", "expenses"]) chartOf("liph", "country", id, "bars");
  });
  it("keeps years in order, never adds them, and says no items in words", () => {
    const { chart } = chartOf("liph", "place", "years", "bars");
    expect(chart.rows.map((r) => [r.label, r.text])).toEqual([
      ["2026", "100"],
      ["2027", "60"],
      ["2028", "No items"],
    ]);
  });
  it("counts plans with items by region and year, not items", () => {
    const { chart } = chartOf("liph", "country", "plans", "panels");
    expect(chart.panels).toEqual(["2026", "2027", "2028"]);
    expect(chart.rows.map((r) => r.cells.map((c) => c.text))).toEqual([
      ["1 of 2", "1 of 2", "0 of 2"],
      ["1 of 1", "1 of 1", "1 of 1"],
    ]);
  });
});

describe("every chart", () => {
  it.each(every)("$name is written for a reader and fits both widths", ({ chart, figure }) => {
    // A key, a code or a peso sign never reaches a label.
    const labels = [
      chart.about,
      ...chart.legend.map((l) => l.label),
      ...chart.rows.flatMap((r) => [r.label, r.tip]),
    ];
    const keys = figure.columns.map((c) => c.key).concat(figure.rows.map((r) => r.id));
    for (const label of labels) {
      expect(keys.filter((key) => !/^\d{4}$/.test(key))).not.toContain(label);
      expect(label).not.toMatch(/₱|\bundefined\b|\bNaN\b|\b[Aa]verage|\b[Rr]ank/);
    }
    expect(chartNotes(figure).join(" ")).not.toMatch(/\bbar\b/i);
    for (const width of [WIDE, NARROW]) {
      const { svg, height } = drawChart(chart, width);
      expect(svg).not.toMatch(/NaN|undefined|Infinity/);
      const { document } = parseHTML(svg);
      expect(document.querySelectorAll("title")).toHaveLength(chart.rows.length);
      for (const text of document.querySelectorAll("text")) {
        const [x, y] = ["x", "y"].map((a) => Number(text.getAttribute(a)));
        const long = text.textContent!.length * 7;
        const anchor = text.getAttribute("text-anchor");
        const from = anchor === "end" ? x - long : anchor === "middle" ? x - long / 2 : x;
        expect(from).toBeGreaterThanOrEqual(-1);
        expect(from + long).toBeLessThanOrEqual(width + 1);
        expect(y).toBeLessThanOrEqual(height);
      }
    }
  });
  it("escapes what a source could have written", () => {
    const { chart } = chartOf("liph", "country", "payers", "bars");
    const rows = chart.rows.map((r) => ({ ...r, label: "<script>x</script>", tip: `"<b>` }));
    const { svg } = drawChart({ ...chart, rows }, WIDE);
    expect(svg).not.toMatch(/<script|<b>/);
  });
});
