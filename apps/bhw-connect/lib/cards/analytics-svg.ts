import { sequentialRamp } from "@/lib/charts/palette";
import { escapeXml } from "@/lib/exports/render-png";
import {
  area,
  bar,
  BAR,
  CHAR,
  f,
  GAP,
  inkOn,
  LINE,
  mark,
  rect,
  tick,
  words,
  type Drawn,
} from "./chart-svg";
import type { ChartMark } from "./charts";
import { wrap } from "./export";

/**
 * Eight more kinds of chart for the dashboards (docs/ANALYTICS_VISUALS.md), in the drawing of
 * `chart-svg.ts`: made on the server, one drawing for the page and its files, a narrow layout for phones.
 *
 * The same rules hold in all of them. A missing value is hatched or said in words, never drawn at zero. A scale
 * always reaches every value on it, so nothing is cut off or moved to an edge. Colour never carries a
 * meaning alone. Rows keep the order they are given.
 */
export type AnalyticsMark = Omit<ChartMark, "shape"> & {
  shape: ChartMark["shape"] | "hatch" | "ring" | "line";
};
type Row = { label: string; tip: string };
type Value = number | null;
/** A larger area, or this one, on a scale. */
type PlaceMark = Pick<AnalyticsMark, "fill"> & {
  value: number;
  shape: "diamond" | "tick" | "ring";
};
/** Where a scale starts and ends at least. It grows to hold every value it is given. */
type Scale = { min: number; max: number; unit?: "%" | "" };
/** One shade: values from `from` up to the next bin's. */
export type HeatBin = { from: number; label: string; fill: string };

export type AnalyticsChart = {
  /** What one row, cell or mark stands for, in one sentence. */
  about: string;
  /** A heatmap adds its shades by itself. */
  legend: readonly AnalyticsMark[];
} & (
  | {
      kind: "heatmap";
      /** One unit for the whole picture. */
      bins: readonly HeatBin[];
      columns: readonly string[];
      /** What a cell without a value is called. */
      missing: string;
      rows: readonly { label: string; cells: readonly { value: Value; text: string }[] }[];
    }
  | {
      kind: "diverging";
      /** What the two sides are, written over them. */
      sides: readonly [left: string, right: string];
      fills: readonly [left: string, right: string];
      /** Both sides are sizes, never negative. The net, right less left, is a line on the same scale. */
      rows: readonly (Row & { left: number; right: number })[];
    }
  | {
      kind: "dumbbell";
      scale: Scale;
      fills: readonly [first: string, second: string];
      /**
       * `texts` are the two values as the page writes them, with the † of one over 100%. Without both values,
       * `note` says why in the row.
       */
      rows: readonly (Row & {
        first: Value;
        second: Value;
        texts?: readonly [first: string, second: string];
        note?: string;
      })[];
    }
  | {
      kind: "pyramid";
      sides: readonly [left: string, right: string];
      fills: readonly [left: string, right: string];
      missing: string;
      rows: readonly (Row & { left: Value; right: Value })[];
    }
  | {
      kind: "strip";
      scale: Scale;
      /** Many places on one line. `text` is the row's own number, at the end of it. */
      rows: readonly (Row & {
        values: readonly number[];
        marks: readonly PlaceMark[];
        text: string;
      })[];
    }
  | {
      kind: "bars";
      scale: Scale;
      /** `heading` starts a group of rows. A row without a value says why in its `text`. */
      rows: readonly (Row & {
        heading?: string;
        value: Value;
        text: string;
        fill: string;
        marks?: readonly PlaceMark[];
      })[];
    }
  | {
      kind: "stacked";
      /** `text` is the source's own total: the parts are never added up here. */
      rows: readonly (Row & {
        parts: readonly { value: number; fill: string | "hatch" }[];
        text: string;
      })[];
    }
  | {
      kind: "interval";
      scale: Scale;
      fill: string;
      /** `low` and `high` as published, however far they reach. */
      rows: readonly (Row & { value: Value; low: Value; high: Value; text: string })[];
    }
);

/** Five equal shades of a percentage, and one for what is over 100%. */
export const PERCENT_BINS: readonly HeatBin[] = [
  { from: 0, label: "Under 20%", fill: sequentialRamp[0] },
  { from: 20, label: "20% to under 40%", fill: sequentialRamp[1] },
  { from: 40, label: "40% to under 60%", fill: sequentialRamp[2] },
  { from: 60, label: "60% to under 80%", fill: sequentialRamp[3] },
  { from: 80, label: "80% to 100%", fill: sequentialRamp[4] },
  { from: 100.000001, label: "Over 100%", fill: sequentialRamp[6] },
];
/** From this many places a strip draws columns: single dots would only cover each other. */
export const STRIP_COLUMNS_FROM = 120;

type Kind<K extends AnalyticsChart["kind"]> = Extract<AnalyticsChart, { kind: K }>;

/** One place among many, and hatching: a grey that shows on white and on the dark page. */
export const PLACE_GREY = "#7d888f";
const known = (value: Value | undefined): value is number =>
  typeof value === "number" && Number.isFinite(value);
const count = (n: number) => n.toLocaleString("en-PH", { maximumFractionDigits: 2 });
const space = (texts: readonly string[]) =>
  Math.max(0, ...texts.map((text) => text.length)) * CHAR + 10;
const line = (x1: number, y1: number, x2: number, y2: number, width: number, extra = "") =>
  `<path d="M${f(x1)} ${f(y1)}L${f(x2)} ${f(y2)}" stroke="currentColor" stroke-width="${width}" fill="none"${extra}/>`;
/** The last bin a value reaches. */
const binOf = (bins: readonly HeatBin[], value: number) =>
  bins.findLast((bin) => value >= bin.from) ?? bins[0];
/** Words that must stay on one line; the whole of them is in the row's tip and in the table. */
const clip = (text: string, room: number) => {
  const chars = Math.max(2, Math.floor(room / CHAR));
  return text.length <= chars ? text : `${text.slice(0, chars - 1).trimEnd()}…`;
};
/** A bar that grows to the left of its base line. */
const flipped = (right: number, y: number, width: number, fill: string) => {
  if (width <= 0) return "";
  const long = Math.max(2, width);
  const r = Math.min(4, long);
  return `<path fill="${fill}" d="M${f(right)} ${f(y)}h${f(r - long)}a${f(r)} ${f(r)} 0 0 0 ${f(-r)} ${f(r)}v${f(BAR - 2 * r)}a${f(r)} ${f(r)} 0 0 0 ${f(r)} ${f(r)}h${f(long - r)}z"/>`;
};
const ring = (x: number, y: number, fill: string) =>
  `<circle cx="${f(x)}" cy="${f(y)}" r="6" fill="none" stroke="${fill}" stroke-width="2.5"/>`;

/**
 * Hatching drawn line by line. A pattern would need an id, and the page holds the wide and the narrow
 * drawing at once: the one on screen could point at a pattern inside the one that is hidden, and lose it.
 */
function hatch(x: number, y: number, width: number, height: number) {
  const parts: string[] = [];
  for (let at = 7; at < width + height; at += 7) {
    const [x1, y1] = at <= height ? [0, at] : [at - height, height];
    const [x2, y2] = at <= width ? [at, 0] : [width, at - width];
    parts.push(`M${f(x + x1)} ${f(y + y1)}L${f(x + x2)} ${f(y + y2)}`);
  }
  return `<path d="${parts.join("")}" stroke="${PLACE_GREY}" stroke-width="1" opacity="0.8" fill="none"/>${rect(x + 0.5, y + 0.5, width - 1, height - 1, "none", ` stroke="${PLACE_GREY}" stroke-width="1" opacity="0.6"`)}`;
}
function legendMark(item: AnalyticsMark, x: number, y: number) {
  if (item.shape === "hatch") return hatch(x - 7, y - 7, 14, 14);
  if (item.shape === "ring") return ring(x, y, item.fill);
  if (item.shape === "line") return line(x - 8, y, x + 8, y, 2, ` opacity="0.6"`);
  return mark(item.shape, x, y, item.fill);
}

function legendParts(legend: readonly AnalyticsMark[], width: number) {
  const parts: string[] = [];
  let [x, y] = [0, 0];
  for (const item of legend) {
    const lines = wrap(item.label, Math.floor((width - 26) / CHAR));
    const size = 26 + Math.max(...lines.map((text) => text.length)) * CHAR;
    if (x > 0 && (x + size > width || lines.length > 1)) {
      x = 0;
      y += 22;
    }
    parts.push(
      legendMark(item, x + 8, y + 10),
      ...lines.map((text, i) => words(text, x + 22, y + 14.5 + i * LINE)),
    );
    y += (lines.length - 1) * LINE;
    x += size + 10;
  }
  return { parts, height: legend.length ? y + 34 : 0 };
}
const drawing = (parts: readonly string[], width: number, y: number): Drawn => {
  const height = Math.max(1, Math.ceil(y));
  return {
    svg: `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${width} ${height}" width="100%" font-family="system-ui, sans-serif">${parts.join("")}</svg>`,
    width,
    height,
  };
};
/** One legend for several small charts that share their marks. */
export function drawLegend(legend: readonly AnalyticsMark[], width: number): Drawn {
  const { parts, height } = legendParts(legend, width);
  return drawing(parts, width, height - 10);
}

/** Round numbers that cover the scale and every value on it, about four steps apart. */
export function axisFor(scale: Scale, values: readonly number[]) {
  const low = Math.min(scale.min, ...values);
  const high = Math.max(scale.max, ...values);
  const rough = (high - low || 1) / 4;
  const power = 10 ** Math.floor(Math.log10(rough));
  const step = [1, 2, 2.5, 5, 10].map((n) => n * power).find((n) => n >= rough * 0.999)!;
  const from = Math.floor(low / step + 1e-9);
  const to = Math.max(from + 1, Math.ceil(high / step - 1e-9));
  // Counted in whole steps, so 0.1 added three times never becomes 0.30000000000000004.
  const ticks = Array.from({ length: to - from + 1 }, (_, i) =>
    Number(((from + i) * step).toPrecision(12)),
  );
  return { min: ticks[0], max: ticks.at(-1)!, ticks };
}

export function drawAnalytics(chart: AnalyticsChart, width: number): Drawn {
  const narrow = width < 600;
  const parts: string[] = [];
  let y = 0;

  const legend: AnalyticsMark[] = [...chart.legend];
  if (chart.kind === "heatmap") {
    const cells = chart.rows.flatMap((row) => row.cells);
    // Every shade that is on the picture, in order; and the hatching only where it is used.
    for (const bin of chart.bins)
      if (cells.some((cell) => known(cell.value) && binOf(chart.bins, cell.value) === bin))
        legend.push({ label: bin.label, fill: bin.fill, shape: "block" });
    if (cells.some((cell) => !known(cell.value)))
      legend.push({ label: chart.missing, fill: PLACE_GREY, shape: "hatch" });
  }
  const key = legendParts(legend, width);
  parts.push(...key.parts);
  y = key.height;

  // Row names stand beside the marks where there is room, and above them on a phone.
  const longest = Math.max(0, ...chart.rows.map((row) => row.label.length));
  // A heatmap needs the width for its columns, so there a long name takes more lines.
  const beside = Math.min(chart.kind === "heatmap" ? 160 : 300, longest * CHAR + 14);
  const gutter = narrow ? 0 : beside;
  const chars = Math.max(1, Math.floor((narrow ? width : gutter - 14) / CHAR));

  /** Hairlines through one row's marks, never through its words. */
  type Grid = (at: (value: number) => number, values: readonly number[]) => string;
  /** One row: its name, then whatever `draw` puts at the height it is given. */
  const row = (
    item: { label: string; tip?: string },
    draw: (top: number, middle: number, grid: Grid) => string,
    tall = BAR,
  ) => {
    const lines = item.label ? wrap(item.label, chars) : [];
    const names = lines.length * LINE;
    const height = narrow ? names + 4 + tall : Math.max(names, tall);
    const top = narrow ? y + names + 4 : y + (height - tall) / 2;
    const nameTop = narrow ? y : y + (height - names) / 2;
    parts.push(
      `<g>${item.tip === undefined ? "" : `<title>${escapeXml(item.tip)}</title>`}`,
      // The whole row answers to the pointer, not only its marks.
      rect(0, y - 4, width, height + 8, "none", ` pointer-events="all"`),
      ...lines.map((text, i) => words(text, 0, nameTop + i * LINE + 12.5)),
      draw(top, top + tall / 2, (at, values) => {
        const [from, to] = narrow ? [top - 2, top + tall + 2] : [y - 5, y + height + 5];
        return values
          .map((v) => rect(at(v) - 0.5, from, 1, to - from, "currentColor", ` opacity="0.15"`))
          .join("");
      }),
      "</g>",
    );
    y += height + (narrow ? 14 : 10);
  };
  /** The numbers over a scale; `body` draws the rows, and gets the places of the hairlines. */
  const onAxis = (
    scale: Scale,
    values: readonly number[],
    left: number,
    right: number,
    body: (at: (value: number) => number, lines: readonly number[]) => void,
  ) => {
    const axis = axisFor(scale, values);
    const at = (value: number) =>
      left + ((value - axis.min) / (axis.max - axis.min)) * (right - left);
    const labels = axis.ticks.map((value) => `${count(value)}${scale.unit ?? ""}`);
    // Every number where they fit side by side; otherwise only the two ends.
    const fits = ((right - left) / (labels.length - 1)) * 0.95 > space(labels) - 4;
    const shown = axis.ticks.flatMap((value, i) =>
      fits || i === 0 || i === labels.length - 1 ? [{ value, label: labels[i] }] : [],
    );
    for (const { value, label } of shown) {
      const half = (label.length * CHAR) / 2;
      parts.push(
        words(label, Math.min(width - half, Math.max(half, at(value))), y + 13, {
          anchor: "middle",
        }),
      );
    }
    y += 26;
    body(
      at,
      shown.map(({ value }) => value),
    );
  };

  if (chart.kind === "heatmap") heatmap(chart);
  else if (chart.kind === "diverging") diverging(chart);
  else if (chart.kind === "dumbbell") dumbbell(chart);
  else if (chart.kind === "pyramid") pyramid(chart);
  else if (chart.kind === "strip") strip(chart);
  else if (chart.kind === "bars") bars(chart);
  else if (chart.kind === "stacked") stacked(chart);
  else interval(chart);

  function heatmap({ bins, columns, rows, missing }: Kind<"heatmap">) {
    // A cell holds its longest number, and a heading its longest word.
    const texts = rows.flatMap((item) => item.cells.map((cell) => cell.text));
    const cell = Math.max(space(texts), space(columns.flatMap((name) => name.split(/\s+/))), 44);
    const fit = Math.max(1, Math.floor((width - gutter) / cell));
    // Columns that do not fit go under the first ones, evenly, with the names of the rows again.
    const blocks = Math.max(1, Math.ceil(columns.length / fit));
    const each = Math.ceil(columns.length / blocks);
    const size = (width - gutter) / each;
    const tall = 24;
    for (let from = 0; from < columns.length; from += each) {
      if (from) y += 14;
      const heads = columns
        .slice(from, from + each)
        .map((name) => wrap(name, Math.max(1, Math.floor((size - 6) / CHAR))));
      const most = Math.max(...heads.map((lines) => lines.length));
      heads.forEach((lines, i) =>
        lines.forEach((text, n) =>
          parts.push(
            words(text, gutter + i * size + size / 2, y + 13 + (most - lines.length + n) * LINE, {
              anchor: "middle",
              weight: 600,
            }),
          ),
        ),
      );
      y += most * LINE + 8;
      for (const item of rows) {
        row(
          item,
          (top, middle) =>
            item.cells
              .slice(from, from + each)
              .map(({ value, text }, i) => {
                const start = gutter + i * size;
                const tip = `${item.label}, ${columns[from + i]}: ${known(value) ? text : missing}`;
                const fill = known(value) ? binOf(bins, value).fill : null;
                return `<g><title>${escapeXml(tip)}</title>${
                  fill === null
                    ? hatch(start, top, size - GAP, tall)
                    : area(start, top, size - GAP, tall, fill) +
                      words(text, start + (size - GAP) / 2, middle + 4.5, {
                        anchor: "middle",
                        fill: inkOn(fill),
                      })
                }</g>`;
              })
              .join(""),
          tall,
        );
        // Rows of one picture sit close, so it reads as one field.
        y -= narrow ? 4 : 8;
      }
      y += 8;
    }
  }

  function diverging({ sides, fills, rows }: Kind<"diverging">) {
    const texts = rows.flatMap((item) => [count(item.left), count(item.right)]);
    const room = space(texts);
    const middleX = gutter + (width - gutter) / 2;
    const half = (width - gutter) / 2 - room;
    const max = Math.max(1, ...rows.flatMap((item) => [item.left, item.right]));
    const long = (value: number) => (value / max) * half;
    sideNames(sides, middleX, 8, (width - gutter) / 2);
    const top = y;
    for (const item of rows)
      row(item, (at, middle) =>
        [
          flipped(middleX - 1, at, long(item.left), fills[0]),
          bar(middleX + 1, at, long(item.right), BAR, fills[1]),
          words(count(item.left), middleX - long(item.left) - 7, middle + 4.5, { anchor: "end" }),
          words(count(item.right), middleX + long(item.right) + 7, middle + 4.5),
          tick(middleX + long(item.right - item.left), at, BAR),
        ].join(""),
      );
    if (rows.length) parts.push(baseline(middleX, top));
  }

  function dumbbell({ scale, fills, rows }: Kind<"dumbbell">) {
    const whole = rows.filter((item) => known(item.first) && known(item.second));
    const values = whole.flatMap((item) => [item.first!, item.second!]);
    const text = (value: number) => `${count(value)}${scale.unit ?? ""}`;
    const textsOf = (item: (typeof rows)[number]) =>
      item.texts ?? ([text(item.first!), text(item.second!)] as const);
    const room = space(whole.flatMap(textsOf)) + 6;
    onAxis(scale, values, gutter + room, width - room, (at, lines) => {
      for (const item of rows)
        row(item, (top, middle, grid) => {
          const { first, second } = item;
          if (!known(first) || !known(second))
            return words(clip(item.note ?? "Not available", width - gutter), gutter, middle + 4.5);
          const [a, b] = [at(first), at(second)];
          const [one, two] = textsOf(item);
          const [left, right] = first <= second ? [one, two] : [two, one];
          return [
            grid(at, lines),
            line(a, middle, b, middle, 2, ` opacity="0.45"`),
            mark("diamond", b, middle, fills[1]),
            mark("dot", a, middle, fills[0]),
            words(left, Math.min(a, b) - 13, middle + 4.5, { anchor: "end" }),
            words(right, Math.max(a, b) + 13, middle + 4.5),
          ].join("");
        });
    });
  }

  function pyramid({ sides, fills, missing, rows }: Kind<"pyramid">) {
    // The groups stand in the middle, where both sides are read from.
    const names = Math.min(width * 0.36, longest * CHAR + 16);
    const all = rows.flatMap((item) => [item.left, item.right]);
    const text = (value: Value) => (known(value) ? count(value) : missing);
    const room = space(all.filter(known).map(count));
    const half = (width - names) / 2 - room;
    const max = Math.max(1, ...all.filter(known));
    const long = (value: Value) => (known(value) ? (value / max) * half : 0);
    const [leftX, rightX] = [(width - names) / 2, (width + names) / 2];
    sideNames(sides, width / 2, names / 2, (width - names) / 2);
    for (const item of rows) {
      const lines = wrap(item.label, Math.max(1, Math.floor((names - 8) / CHAR)));
      const height = Math.max(BAR, lines.length * LINE);
      const at = y + (height - BAR) / 2;
      const middle = y + height / 2;
      const gap = (value: Value) => (known(value) ? 7 : 2);
      const end = (value: Value) => clip(text(value), half + room - 2);
      parts.push(
        `<g><title>${escapeXml(item.tip)}</title>`,
        rect(0, y - 2, width, height + 4, "none", ` pointer-events="all"`),
        ...lines.map((name, i) =>
          words(name, width / 2, middle - (lines.length * LINE) / 2 + i * LINE + 12.5, {
            anchor: "middle",
          }),
        ),
        flipped(leftX, at, long(item.left), fills[0]),
        bar(rightX, at, long(item.right), BAR, fills[1]),
        words(end(item.left), leftX - long(item.left) - gap(item.left), middle + 4.5, {
          anchor: "end",
        }),
        words(end(item.right), rightX + long(item.right) + gap(item.right), middle + 4.5),
        "</g>",
      );
      y += height + 4;
    }
    y += 4;
  }

  function strip({ scale, rows }: Kind<"strip">) {
    const right = width - space(rows.map((item) => item.text)) - 6;
    const numbers = rows.flatMap((item) => [
      ...item.values.filter(known),
      ...item.marks.map((m) => m.value).filter(known),
    ]);
    onAxis(scale, numbers, gutter + 9, right, (at, lines) => {
      for (const item of rows) {
        const values = item.values.filter(known);
        const columns = values.length >= STRIP_COLUMNS_FROM;
        row(
          item,
          (top, middle, grid) => {
            const crowd = new Map<number, number>();
            // Places closer than a mark is wide share one spot, so 1,700 of them stay a small drawing.
            const wide = columns ? 4 : 1;
            for (const value of values) {
              const spot = Math.round(at(value) / wide) * wide;
              crowd.set(spot, (crowd.get(spot) ?? 0) + 1);
            }
            const most = Math.max(1, ...crowd.values());
            return [
              grid(at, lines),
              line(gutter + 9, middle, right, middle, 1, ` opacity="0.3"`),
              ...[...crowd].map(([spot, n]) => {
                if (!columns)
                  return `<circle cx="${f(spot)}" cy="${f(middle)}" r="4.5" fill="${PLACE_GREY}" opacity="${f(Math.min(0.9, 0.5 + 0.15 * n))}"/>`;
                const size = Math.max(2, (n / most) * 26);
                return rect(spot - 1.5, middle - size / 2, 3, size, PLACE_GREY);
              }),
              ...placeMarks(item.marks, at, middle),
              words(item.text, right + 14, middle + 4.5),
            ].join("");
          },
          26,
        );
      }
    });
  }

  function bars({ scale, rows }: Kind<"bars">) {
    const right = width - space(rows.flatMap((r) => (known(r.value) ? [r.text] : []))) - 8;
    const marksOf = (item: (typeof rows)[number]) =>
      (item.marks ?? []).filter((m) => known(m.value));
    const numbers = rows.flatMap((item) => [item.value, ...marksOf(item).map((m) => m.value)]);
    onAxis(scale, numbers.filter(known), gutter, right, (at, lines) => {
      for (const item of rows) {
        if (item.heading) {
          parts.push(words(item.heading, 0, y + 13, { weight: 600 }));
          y += LINE + 8;
        }
        row(item, (top, middle, grid) => {
          const { value } = item;
          if (!known(value)) return words(clip(item.text, width - gutter), gutter, middle + 4.5);
          const marks = marksOf(item);
          const end = Math.max(at(value), ...marks.map((m) => at(m.value) + 6));
          return [
            grid(at, lines),
            bar(at(0), top, at(value) - at(0), BAR, item.fill),
            ...placeMarks(marks, at, middle),
            words(item.text, end + 7, middle + 4.5),
          ].join("");
        });
      }
    });
  }

  function stacked({ rows }: Kind<"stacked">) {
    const sizes = rows.map((item) => item.parts.reduce((all, part) => all + part.value, 0));
    const most = Math.max(1, ...sizes);
    const plot = width - gutter - space(rows.map((item) => item.text)) - 8;
    for (const item of rows)
      row(item, (top, middle) => {
        const drawn: string[] = [];
        let from = gutter;
        for (const { value, fill } of item.parts) {
          if (value <= 0) continue;
          const size = (value / most) * plot;
          const block = Math.max(2, size - GAP);
          const text = count(value);
          if (fill === "hatch") drawn.push(hatch(from, top, block, BAR));
          else {
            drawn.push(area(from, top, block, BAR, fill));
            if (block >= text.length * CHAR + 6)
              drawn.push(
                words(text, from + block / 2, middle + 4.5, {
                  anchor: "middle",
                  fill: inkOn(fill),
                }),
              );
          }
          from += Math.max(size, block + GAP);
        }
        return drawn.join("") + words(item.text, from + (from > gutter ? 6 : 0), middle + 4.5);
      });
  }

  function placeMarks(
    marks: readonly PlaceMark[],
    at: (value: number) => number,
    middle: number,
  ): string[] {
    return marks
      .filter((m) => known(m.value))
      .map((m) =>
        m.shape === "ring"
          ? ring(at(m.value), middle, m.fill)
          : m.shape === "tick"
            ? rect(at(m.value) - 1.5, middle - 13, 3, 26, m.fill)
            : mark("diamond", at(m.value), middle, m.fill),
      );
  }

  function interval({ scale, fill, rows }: Kind<"interval">) {
    const right = width - space(rows.map((item) => item.text)) - 8;
    const numbers = rows.flatMap((item) => [item.value, item.low, item.high]).filter(known);
    onAxis(scale, numbers, gutter + 9, right, (at, lines) => {
      for (const item of rows)
        row(item, (top, middle, grid) => {
          const { value, low, high } = item;
          const range =
            known(value) && known(low) && known(high)
              ? line(at(low), middle, at(high), middle, 2, ` opacity="0.7"`) +
                [low, high]
                  .map((end) => rect(at(end) - 1, middle - 6, 2, 12, "currentColor"))
                  .join("")
              : "";
          return [
            grid(at, lines),
            range,
            known(value) ? mark("dot", at(value), middle, fill) : "",
            words(item.text, right + 16, middle + 4.5),
          ].join("");
        });
    });
  }

  /** The names of two sides, over them and away from the middle. */
  function sideNames(sides: readonly [string, string], centre: number, gap: number, room: number) {
    const lines = sides.map((side) => wrap(side, Math.max(1, Math.floor((room - gap) / CHAR))));
    lines.forEach((side, i) =>
      side.forEach((text, n) =>
        parts.push(
          words(text, i ? centre + gap : centre - gap, y + 13 + n * LINE, {
            anchor: i ? "start" : "end",
            weight: 600,
          }),
        ),
      ),
    );
    y += Math.max(...lines.map((side) => side.length)) * LINE + 12;
  }
  /** A hairline where both sides start. */
  function baseline(at: number, top: number) {
    return rect(at - 0.5, top - 4, 1, y - top, "currentColor", ` opacity="0.3"`);
  }

  return drawing(parts, width, y);
}
