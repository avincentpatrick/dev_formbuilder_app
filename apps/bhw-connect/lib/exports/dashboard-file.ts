import "server-only";
import type { Drawn } from "@/lib/cards/chart-svg";
import { wrap } from "@/lib/cards/export";
import type { BarDatum } from "@/lib/charts/bar-chart";
import { renderBarChartSvg } from "@/lib/charts/render-svg";
import type { DashboardFormat } from "./dashboard-links";
import { figureFile, type ExportPage } from "./figure-file";
import { escapeXml } from "./render-png";

/** Bars, drawn by the chart library as on the page. */
type BarFigure = {
  data: BarDatum[];
  xLabel: string;
  yLabel: string;
  valueSuffix?: string;
  /** Keep the order given; otherwise largest first, as the page draws it. */
  preserveOrder?: boolean;
  drawn?: never;
};
/** A chart the server drew for the page itself (`lib/cards/analytics-svg.ts`), at its wide size. */
type DrawnFigure = {
  drawn: Drawn;
  /** What one row, cell or mark stands for, as under the chart on the page. */
  about: string;
};
type Shared = {
  title: string;
  caption: string;
  /** Heading row first. A missing value is a sentence, never a zero. */
  table: (string | number)[][];
  notes: string[];
  source: string;
  filename: string;
};
export type DashboardBarFigure = BarFigure & Shared;
/** One figure of a dashboard page as a file: the page's own chart, and every row behind it. */
export type DashboardFigure = DashboardBarFigure | (DrawnFigure & Shared);

/** A cell a spreadsheet would run as a formula is written as text. */
const safe = (text: string) => (/^[=+\-@\t\r]/.test(text) ? `'${text}` : text);
const quoted = (text: string) => `"${safe(text).replaceAll('"', '""')}"`;
const footer = (figure: DashboardFigure) => [...figure.notes, `Source: ${figure.source}`];

export function dashboardCsv(figure: DashboardFigure): string {
  const lines = [
    quoted(figure.title),
    quoted(figure.caption),
    "",
    ...figure.table.map((row) =>
      row.map((cell) => (typeof cell === "number" ? String(cell) : quoted(cell))).join(","),
    ),
    "",
    ...footer(figure).map(quoted),
  ];
  return `\uFEFF${lines.join("\r\n")}\r\n`;
}

const WIDTH = 1000;
const MARGIN = 32;
export async function dashboardSvg(figure: DashboardFigure): Promise<ExportPage> {
  const width = WIDTH - MARGIN * 2;
  const parts: string[] = [];
  let y = 24;
  const block = (value: string, columns: number, size: number, weight: number, fill: string) => {
    for (const line of wrap(value, columns)) {
      y += size * 1.35;
      parts.push(
        `<text x="${MARGIN}" y="${y}" font-size="${size}" font-weight="${weight}" font-family="system-ui, sans-serif" fill="${fill}">${escapeXml(line)}</text>`,
      );
    }
  };
  block(figure.title, 58, 26, 600, "#1a1d1e");
  block(figure.caption, 110, 14, 400, "#57616a");
  y += 20;
  if (figure.drawn) {
    block(figure.about, 110, 14, 400, "#1a1d1e");
    y += 16;
    const { svg, width: wide, height: tall } = figure.drawn;
    // A drawing wider than the page is made smaller, never cut.
    const scale = Math.min(1, width / wide);
    parts.push(
      `<svg x="${MARGIN}" y="${y}" width="${wide * scale}" height="${tall * scale}" viewBox="0 0 ${wide} ${tall}" font-family="system-ui, sans-serif" color="#1a1d1e">${svg.replace(/^<svg[^>]*>/, "")}`,
    );
    y += tall * scale + 20;
  } else {
    const chart = await renderBarChartSvg(figure.data, {
      yLabel: figure.yLabel,
      valueSuffix: figure.valueSuffix,
      preserveOrder: figure.preserveOrder,
      width,
    });
    // The chart's text takes the colour around it; this page is white in either appearance. A long name may
    // reach into the margin, so the chart must not cut it off.
    parts.push(
      chart.svg.replace(/^<svg/, `<svg x="${MARGIN}" y="${y}" color="#1a1d1e" overflow="visible"`),
    );
    y += chart.height + 20;
    // Drawn here rather than by the chart, whose own title runs into the last number of a wide axis.
    parts.push(
      `<text x="${WIDTH - MARGIN}" y="${y}" text-anchor="end" font-size="13" font-weight="600" font-family="system-ui, sans-serif" fill="#1a1d1e">${escapeXml(figure.xLabel)}</text>`,
    );
  }
  y += 12;
  for (const line of footer(figure)) block(line, 130, 12, 400, "#57616a");
  const height = Math.ceil(y + 28);
  return {
    svg: `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${WIDTH} ${height}" width="${WIDTH}" height="${height}" role="img" aria-label="${escapeXml(figure.title)}"><rect width="${WIDTH}" height="${height}" fill="#ffffff"/>${parts.join("")}</svg>`,
    height,
  };
}

export async function dashboardFile(figure: DashboardFigure, format: DashboardFormat) {
  if (format === "csv") return { body: dashboardCsv(figure), mime: "text/csv; charset=utf-8" };
  if (format !== "xlsx")
    return figureFile(format, await dashboardSvg(figure), figure.title, figure.caption);
  const { default: ExcelJS } = await import("exceljs");
  const workbook = new ExcelJS.Workbook();
  const sheet = workbook.addWorksheet("Data");
  sheet.addRow([figure.title]).font = { bold: true, size: 14 };
  sheet.addRow([figure.caption]);
  sheet.addRow([]);
  figure.table.forEach((row, i) => {
    const added = sheet.addRow(row.map((cell) => (typeof cell === "number" ? cell : safe(cell))));
    if (i === 0) added.font = { bold: true };
  });
  sheet.columns.forEach((column, i) => (column.width = i === 0 ? 44 : 24));
  const about = workbook.addWorksheet("About this data");
  for (const line of footer(figure)) about.addRow([line]);
  about.getColumn(1).width = 110;
  return {
    body: new Uint8Array(await workbook.xlsx.writeBuffer()),
    mime: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
  };
}
