import { escapeXml } from "@/lib/exports/render-png";
import type { CardChart, ChartMark } from "./charts";
import { wrap } from "./export";

/**
 * One drawing for the page and for every picture export, made on the server: no chart library reaches
 * the reader's browser. Text uses `currentColor`, so it follows the page's theme.
 */
export type Drawn = { svg: string; width: number; height: number };
export const WIDE = 936;
export const NARROW = 340;

export const FONT = 13;
export const LINE = 16;
/** Wide enough for the export font, which is broader than the screen's. */
export const CHAR = 7.8;
export const BAR = 18;
export const GAP = 2;
const INK = "#1a1d1e";
export const f = (n: number) => String(Math.round(n * 10) / 10);

export const words = (
  value: string,
  x: number,
  y: number,
  { anchor = "start", fill = "currentColor", weight = 400 } = {},
) =>
  `<text x="${f(x)}" y="${f(y)}" font-size="${FONT}" text-anchor="${anchor}" fill="${fill}" font-weight="${weight}">${escapeXml(value)}</text>`;
export const rect = (
  x: number,
  y: number,
  width: number,
  height: number,
  fill: string,
  extra = "",
) =>
  `<rect x="${f(x)}" y="${f(y)}" width="${f(Math.max(0, width))}" height="${f(height)}" fill="${fill}"${extra}/>`;
/** White needs an edge to be seen; it is drawn inside the block so sizes stay true. */
export const area = (x: number, y: number, width: number, height: number, fill: string) =>
  fill === "#ffffff"
    ? rect(x + 0.5, y + 0.5, width - 1, height - 1, fill, ` stroke="#57616a" stroke-width="1"`)
    : rect(x, y, width, height, fill);
/** Square at the baseline and rounded at the data end. */
export function bar(x: number, y: number, width: number, height: number, fill: string) {
  const r = Math.min(4, width);
  return width <= 0
    ? ""
    : `<path d="M${f(x)} ${f(y)}h${f(width - r)}q${f(r)} 0 ${f(r)} ${f(r)}v${f(height - 2 * r)}q0 ${f(r)} ${f(-r)} ${f(r)}h${f(r - width)}z" fill="${fill}"/>`;
}
export const tick = (x: number, y: number, height: number) =>
  rect(x - 1.5, y - 4, 3, height + 8, "currentColor");
export function mark(shape: ChartMark["shape"], x: number, y: number, fill: string) {
  if (shape === "dot") return `<circle cx="${f(x)}" cy="${f(y)}" r="6" fill="${fill}"/>`;
  if (shape === "diamond")
    return `<path d="M${f(x)} ${f(y - 7.5)}l7.5 7.5l-7.5 7.5l-7.5 -7.5z" fill="${fill}"/>`;
  if (shape === "tick") return rect(x - 1.5, y - 8, 3, 16, fill);
  return area(x - 7, y - 7, 14, 14, fill);
}
/** Dark words on light blocks, white words on dark ones. */
export function inkOn(fill: string) {
  const [r, g, b] = [1, 3, 5].map((i) => {
    const c = parseInt(fill.slice(i, i + 2), 16) / 255;
    return c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
  });
  return 0.2126 * r + 0.7152 * g + 0.0722 * b > 0.19 ? INK : "#ffffff";
}

export function drawChart(chart: CardChart, width: number): Drawn {
  const narrow = width < 600;
  const parts: string[] = [];
  let y = 0;
  // Legend, wrapped to the width.
  let x = 0;
  for (const item of chart.legend) {
    const size = 26 + item.label.length * CHAR;
    if (x > 0 && x + size > width) {
      x = 0;
      y += 22;
    }
    parts.push(mark(item.shape, x + 8, y + 10, item.fill), words(item.label, x + 22, y + 14.5));
    x += size + 10;
  }
  if (chart.legend.length) y += 34;

  // Row names stand beside the marks where there is room, and above them on a phone.
  const longest = Math.max(...chart.rows.map((row) => row.label.length));
  const gutter = narrow ? 0 : Math.min(300, longest * CHAR + 14);
  const chars = Math.floor((narrow ? width : gutter - 14) / CHAR);
  const left = gutter;

  const valueSpace = (texts: readonly string[]) =>
    Math.max(0, ...texts.map((t) => t.length)) * CHAR + 10;
  const totals =
    chart.kind === "stacked"
      ? chart.rows.map((row) => row.parts.reduce((sum, part) => sum + part.n, 0))
      : [];
  const uneven = new Set(totals).size > 1;
  const right =
    chart.kind === "bars" || chart.kind === "dots"
      ? valueSpace(chart.rows.map((row) => row.text))
      : chart.kind === "stacked" && uneven
        ? valueSpace(totals.map((n) => n.toLocaleString("en-PH")))
        : 0;
  const plot = width - left - right;

  // Column headings and scales.
  const column = chart.kind === "panels" ? (width - left) / chart.panels.length : 0;
  if (chart.kind === "panels") {
    chart.panels.forEach((label, i) =>
      parts.push(words(label, left + i * column, y + 13, { weight: 600 })),
    );
    y += 28;
  }
  const edge = chart.kind === "dots" ? 9 : 0;
  const at = (value: number) => left + edge + (Math.min(100, value) / 100) * (plot - 2 * edge);
  if (chart.kind === "dots") {
    for (const [value, anchor] of [
      [0, "start"],
      [50, "middle"],
      [100, "end"],
    ] as const)
      parts.push(words(`${value}%`, at(value), y + 13, { anchor }));
    y += 26;
  }

  const body: string[] = [];
  const first = y;
  chart.rows.forEach((row, index) => {
    const lines = wrap(row.label, chars);
    const top = y;
    const names = lines.length * LINE;
    const height = narrow ? names + 4 + BAR : Math.max(names, BAR);
    const markTop = narrow ? top + names + 4 : top + (height - BAR) / 2;
    const middle = markTop + BAR / 2;
    const nameTop = narrow ? top : top + (height - names) / 2;
    const row_: string[] = [
      `<title>${escapeXml(row.tip)}</title>`,
      // The whole row answers to the pointer, not only its marks.
      rect(0, top - 5, width, height + 10, "none", ` pointer-events="all"`),
      ...lines.map((line, i) => words(line, 0, nameTop + i * LINE + 12.5)),
    ];
    if (chart.kind === "bars") {
      const item = chart.rows[index];
      const scale = (value: number) => (chart.max ? (value / chart.max) * plot : 0);
      row_.push(bar(left, markTop, scale(item.value), BAR, item.fill));
      if (item.reference !== undefined) row_.push(tick(left + scale(item.reference), markTop, BAR));
      const end = Math.max(scale(item.value), scale(item.reference ?? 0) + 2);
      row_.push(words(item.text, left + end + 7, middle + 4.5));
    } else if (chart.kind === "stacked") {
      const most = Math.max(...totals);
      let from = left;
      for (const part of chart.rows[index].parts) {
        if (!part.n) continue;
        const size = (part.n / most) * plot;
        row_.push(area(from, markTop, Math.max(1, size - GAP), BAR, part.fill));
        const label = part.n.toLocaleString("en-PH");
        if (size - GAP >= label.length * CHAR + 6)
          row_.push(
            words(label, from + (size - GAP) / 2, middle + 4.5, {
              anchor: "middle",
              fill: inkOn(part.fill),
            }),
          );
        from += size;
      }
      if (uneven) row_.push(words(totals[index].toLocaleString("en-PH"), from + 6, middle + 4.5));
    } else if (chart.kind === "dots") {
      const item = chart.rows[index];
      const over = item.value > 100;
      row_.push(rect(at(0), middle - 0.5, at(100) - at(0), 1, "currentColor", ` opacity="0.3"`));
      if (item.target !== undefined) row_.push(tick(at(item.target), markTop, BAR));
      row_.push(
        over
          ? `<path d="M${f(at(100) - 6)} ${f(middle - 7)}l14 7l-14 7z" fill="${item.fill}"/>`
          : mark(item.shape, at(item.value), middle, item.fill),
        words(item.text, width - right + 8, middle + 4.5),
      );
    } else {
      const cells = chart.rows[index].cells;
      const space = valueSpace(chart.rows.flatMap((r) => r.cells.map((cell) => cell.text)));
      cells.forEach((cell, i) => {
        const size = (cell.share / 100) * (column - space - 6);
        const start = left + i * column;
        row_.push(
          bar(start, markTop, size, BAR, "#237f7c"),
          words(cell.text, start + size + (size ? 6 : 0), middle + 4.5),
        );
      });
    }
    body.push(`<g>${row_.join("")}</g>`);
    y = top + height + (narrow ? 14 : 10);
  });
  // A hairline where the scale starts.
  if (chart.kind === "bars")
    body.push(rect(left - 1, first, 1, y - first - 8, "currentColor", ` opacity="0.3"`));
  const height = Math.ceil(y);
  return {
    svg: `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${width} ${height}" width="100%" font-family="system-ui, sans-serif">${parts.join("")}${body.join("")}</svg>`,
    width,
    height,
  };
}
