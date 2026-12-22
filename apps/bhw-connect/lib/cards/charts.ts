import { formatPct, percentageFormatter } from "@/lib/format";
import { TONE_COLORS } from "./format";
import { LHS_LEVELS } from "./lhs-ml";
import type { CardFigure, CardId, CardRow } from "./types";

/**
 * Which figures of the newer cards have a chart, and what it draws. A chart only repeats numbers the
 * figure's table already has. Each card's rules (docs/*_ANALYTICS_READABILITY.md) decide what is left
 * out: places are never ranked, no band is invented, years are never added, and there are no pesos.
 */
export type ChartMark = {
  label: string;
  fill: string;
  shape: "block" | "dot" | "diamond" | "tick";
};
type Row = { label: string; tip: string };
export type CardChart = {
  /** What one row, block or mark stands for, in one sentence. */
  about: string;
  legend: readonly ChartMark[];
} & (
  | {
      kind: "bars";
      max: number;
      rows: readonly (Row & { value: number; text: string; fill: string; reference?: number })[];
    }
  | { kind: "stacked"; rows: readonly (Row & { parts: readonly { n: number; fill: string }[] })[] }
  | {
      kind: "dots";
      rows: readonly (Row & {
        value: number;
        text: string;
        fill: string;
        shape: "dot" | "diamond";
        target?: number;
      })[];
    }
  | {
      kind: "panels";
      panels: readonly string[];
      rows: readonly (Row & { cells: readonly { share: number; text: string }[] })[];
    }
);

/** A second neutral, so two states that share a grey on the map stay apart when they touch. */
const PLAIN = "#ffffff";
const number = (row: CardRow, key: string) => {
  const value = row.cells[key];
  return typeof value === "number" ? value : 0;
};
/** The figure's notes without the one that explains its table's bars; `about` explains the chart. */
export const chartNotes = (figure: CardFigure) =>
  figure.notes.filter((note) => !note.startsWith("The bar shows"));
const shown = (n: number) => n.toLocaleString("en-PH");
const block = (label: string, fill: string): ChartMark => ({ label, fill, shape: "block" });
/** Rows by their heading, in the order the figure lists them. */
function grouped(figure: CardFigure): [string, CardRow[]][] {
  const groups = new Map<string, CardRow[]>();
  for (const row of figure.rows)
    if (row.group) groups.set(row.group, [...(groups.get(row.group) ?? []), row]);
  return [...groups];
}

const LEVELS = LHS_LEVELS.map((level) => ({
  label: level.label as string,
  fill: level.key === "no_form" ? PLAIN : TONE_COLORS[level.tone],
}));
function levelRow(label: string, counts: readonly number[]) {
  return {
    label,
    tip: `${label}: ${LEVELS.flatMap((level, i) => (counts[i] ? [`${level.label} ${shown(counts[i])}`] : [])).join(", ")}`,
    parts: LEVELS.map((level, i) => ({ n: counts[i], fill: level.fill })),
  };
}
const levelLegend = (rows: readonly { parts: readonly { n: number }[] }[]) =>
  LEVELS.filter((_, i) => rows.some((row) => row.parts[i].n)).map((l) => block(l.label, l.fill));

function levelsChart(figure: CardFigure): CardChart | null {
  const counts = figure.rows.map((row) => number(row, "n"));
  const total = counts.reduce((sum, n) => sum + n, 0);
  if (!total) return null;
  const rows = [levelRow(`All ${shown(total)} registered systems`, counts)];
  return {
    kind: "stacked",
    about: "The whole bar is every registered system. Each block is one level, with its number.",
    legend: levelLegend(rows),
    rows,
  };
}

function systemsChart(figure: CardFigure, figures: readonly CardFigure[]): CardChart | null {
  const groups = grouped(figure);
  // One region alone already has this bar in the figure about levels.
  if (!groups.length || (groups.length === 1 && figures.some((f) => f.id === "levels")))
    return null;
  const rows = groups.map(([label, systems]) =>
    levelRow(
      label,
      LEVELS.map((level) => systems.filter((row) => row.cells.level === level.label).length),
    ),
  );
  return {
    kind: "stacked",
    about:
      groups.length === 1
        ? "Each block is the number of systems in this region at one level."
        : "Each row is a region, in the order of the source and not by result. Each block is a number of systems.",
    legend: levelLegend(rows),
    rows,
  };
}

function characteristicsChart(figure: CardFigure): CardChart {
  const steps = figure.columns.filter((column) => column.key !== "systems");
  return {
    kind: "panels",
    about: "Each bar is the share of systems with a form that achieved the step.",
    legend: [],
    panels: steps.map((step) => step.label),
    rows: figure.rows.map((row) => {
      const all = number(row, "systems");
      return {
        label: row.label,
        tip: `${row.label}: ${steps.map((s) => `${s.label} ${shown(number(row, s.key))} of ${shown(all)}`).join(", ")}`,
        cells: steps.map((step) => ({
          share: all ? (number(row, step.key) / all) * 100 : 0,
          text: `${shown(number(row, step.key))} of ${shown(all)}`,
        })),
      };
    }),
  };
}

function targetsChart(figure: CardFigure): CardChart | null {
  const rated = figure.rows.filter((row) => typeof row.cells.met === "number");
  if (!rated.length) return null;
  const rest = figure.rows.length - rated.length;
  return {
    kind: "stacked",
    about: `Each row is one target, in the order of the scorecard. Each block is a number of LGUs.${rest ? ` ${rest === 1 ? "One indicator" : `${rest} indicators`} with no verdict ${rest === 1 ? "is" : "are"} in the table only.` : ""}`,
    legend: [
      block("Target met", TONE_COLORS.good),
      block("Target not met", TONE_COLORS.low),
      block("Not reported", TONE_COLORS.none),
      block("Not applicable", PLAIN),
    ],
    rows: rated.map((row) => {
      const met = number(row, "met");
      const parts = [met, number(row, "reported") - met, number(row, "missing"), number(row, "na")];
      return {
        label: row.label,
        tip: `${row.label}: target met ${shown(parts[0])}, not met ${shown(parts[1])}, not reported ${shown(parts[2])}, not applicable ${shown(parts[3])}`,
        parts: parts.map((n, i) => ({
          n,
          fill: [TONE_COLORS.good, TONE_COLORS.low, TONE_COLORS.none, PLAIN][i],
        })),
      };
    }),
  };
}

function resultsChart(figure: CardFigure): CardChart | null {
  const rows = figure.rows.filter((row) => row.bar && typeof row.cells.value === "number");
  if (!rows.length) return null;
  const has = (verdict: string) => rows.some((row) => row.cells.verdict === verdict);
  const over = rows.some((row) => number(row, "value") > 100);
  return {
    kind: "dots",
    about: `Each mark is a reported percentage, and each upright line is its national target. Every other indicator is in the table.${over ? " A mark at the right edge with an arrow is over 100% and is not drawn to scale." : ""}`,
    legend: [
      ...(has("Target met")
        ? [{ label: "Target met", fill: TONE_COLORS.good, shape: "dot" as const }]
        : []),
      ...(has("Target not met")
        ? [{ label: "Target not met", fill: TONE_COLORS.low, shape: "diamond" as const }]
        : []),
      ...(has("No verdict")
        ? [{ label: "No verdict", fill: TONE_COLORS.fair, shape: "dot" as const }]
        : []),
      ...(rows.some((row) => row.bar?.target !== undefined)
        ? [{ label: "National target", fill: "currentColor", shape: "tick" as const }]
        : []),
    ],
    rows: rows.map((row) => ({
      label: row.label,
      tip: `${row.label}: ${row.cells.result}. National target: ${row.cells.target}. ${row.cells.verdict}`,
      value: number(row, "value"),
      text: String(row.cells.result),
      fill: TONE_COLORS[row.tone ?? "fair"],
      shape: row.cells.verdict === "Target not met" ? "diamond" : "dot",
      target: row.bar?.target,
    })),
  };
}

function sharesChart(figure: CardFigure): CardChart {
  const country = figure.columns.some((column) => column.key === "country");
  const format = percentageFormatter(figure.rows.map((row) => number(row, "share")));
  // Payers, programs and expenses may be put in order of size. Places never are.
  const rows = [...figure.rows].sort((a, b) => number(b, "share") - number(a, "share"));
  return {
    kind: "bars",
    about: `Shares of the number of items, largest first. They say nothing about cost.`,
    legend: country
      ? [
          block("This place", TONE_COLORS.good),
          { label: "The whole country", fill: "currentColor", shape: "tick" },
        ]
      : [],
    max: Math.max(...rows.flatMap((row) => [number(row, "share"), number(row, "country")])),
    rows: rows.map((row) => ({
      label: row.label,
      tip: `${row.label}: ${shown(number(row, "n"))} items, ${format(number(row, "share"))}${country ? `. The whole country: ${formatPct(number(row, "country"))}` : ""}`,
      value: number(row, "share"),
      text: format(number(row, "share")),
      fill: TONE_COLORS[row.tone ?? "good"],
      reference: country ? number(row, "country") : undefined,
    })),
  };
}

function yearsChart(figure: CardFigure): CardChart {
  return {
    kind: "bars",
    about: "Each bar is one year’s items. An item that continues is in each year’s bar.",
    legend: [],
    max: Math.max(...figure.rows.map((row) => number(row, "n"))),
    rows: figure.rows.map((row) => {
      const text = typeof row.cells.n === "number" ? shown(row.cells.n) : String(row.cells.n);
      return {
        label: row.label,
        tip: `${row.label}: ${text}${typeof row.cells.n === "number" ? " items" : ""}`,
        value: number(row, "n"),
        text,
        fill: TONE_COLORS.good,
      };
    }),
  };
}

function plansChart(figure: CardFigure): CardChart | null {
  const groups = grouped(figure);
  if (groups.length < 2) return null;
  return {
    kind: "panels",
    about:
      "Each bar is the share of a region’s plans that have items for the year. Regions are in the order of the source.",
    legend: [],
    panels: figure.columns.map((column) => column.label.replace("Items for ", "")),
    rows: groups.map(([label, plans]) => {
      const cells = figure.columns.map((column) => {
        const some = plans.filter((row) => number(row, column.key) > 0).length;
        return {
          share: (some / plans.length) * 100,
          text: `${some} of ${plans.length}`,
        };
      });
      return {
        label,
        tip: `${label}, plans with items: ${figure.columns.map((c, i) => `${c.label.replace("Items for ", "")}: ${cells[i].text}`).join(", ")}`,
        cells,
      };
    }),
  };
}

/** Null when a figure is only a list, or a chart of it would rank places or say nothing new. */
export function cardChart(
  card: CardId,
  figure: CardFigure,
  figures: readonly CardFigure[],
): CardChart | null {
  if (card === "lhs-ml") {
    if (figure.id === "levels") return levelsChart(figure);
    if (figure.id === "systems") return systemsChart(figure, figures);
    if (figure.id === "characteristics") return characteristicsChart(figure);
  }
  if (card === "lgu-hsc") {
    if (figure.id.startsWith("targets-")) return targetsChart(figure);
    if (figure.id === "results") return resultsChart(figure);
  }
  if (card === "liph") {
    if (["payers", "programs", "expenses"].includes(figure.id)) return sharesChart(figure);
    if (figure.id === "years") return yearsChart(figure);
    if (figure.id === "plans") return plansChart(figure);
  }
  return null;
}
