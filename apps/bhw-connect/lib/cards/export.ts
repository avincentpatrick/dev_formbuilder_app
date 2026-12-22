import { escapeXml } from "@/lib/exports/render-png";
import { cellText, TONE_COLORS } from "./format";
import type { Drawn } from "./chart-svg";
import type { CardDescriptor, CardFigure, CardReading } from "./types";
import { sourceDate } from "@/components/catalog/presentation";

export type CardExport = {
  card: CardDescriptor;
  figure: CardFigure;
  reading: CardReading;
  place: string;
};

export function sourceLines({ card, reading }: Pick<CardExport, "card" | "reading">): string[] {
  const source = reading.source;
  return [
    `Source: ${source?.sourceName ?? source?.name ?? card.title}`,
    `Release: ${source?.name ?? card.release}. Source date: ${sourceDate(source?.asOfDate ?? null)}.`,
    ...(source?.license?.trim() ? [`Terms: ${source.license.trim()}`] : []),
  ];
}

/** A cell a spreadsheet would run as a formula is written as text. */
const safe = (text: string) => (/^[=+\-@\t\r]/.test(text) ? `'${text}` : text);
const quoted = (text: string) => `"${text.replaceAll('"', '""')}"`;

export function cardTable({ figure }: Pick<CardExport, "figure">): (string | number)[][] {
  const grouped = figure.rows.some((row) => row.group);
  const noted = figure.rows.some((row) => row.note);
  return [
    [
      ...(grouped ? ["Group"] : []),
      "Item",
      ...figure.columns.map((c) => (c.unit ? `${c.label} (${c.unit})` : c.label)),
      ...(noted ? ["Note"] : []),
    ],
    ...figure.rows.map((row) => [
      ...(grouped ? [safe(row.group ?? "")] : []),
      safe(row.label),
      ...figure.columns.map((column) => {
        const value = row.cells[column.key];
        return typeof value === "number" ? value : safe(cellText(value, column));
      }),
      ...(noted ? [safe(row.note ?? "")] : []),
    ]),
  ];
}

export function cardCsv(input: CardExport): string {
  const { figure, place, card } = input;
  const heading = [figure.question, `${card.title}: ${place}`, figure.caption, figure.takeaway];
  const lines = [
    ...heading.map((line) => quoted(safe(line))),
    "",
    ...cardTable(input).map((row) =>
      row.map((cell) => (typeof cell === "number" ? String(cell) : quoted(cell))).join(","),
    ),
    "",
    ...[...figure.notes, ...sourceLines(input)].map((line) => quoted(safe(line))),
  ];
  return `\uFEFF${lines.join("\r\n")}\r\n`;
}

/** Break on words; a single long word is left whole rather than cut. */
export function wrap(text: string, width: number): string[] {
  const lines: string[] = [];
  for (const word of text.split(/\s+/)) {
    const last = lines.at(-1);
    if (last !== undefined && `${last} ${word}`.length <= width)
      lines[lines.length - 1] = `${last} ${word}`;
    else lines.push(word);
  }
  return lines;
}

const WIDTH = 1000;
/**
 * The whole figure as one drawing: question, sentence, every row, notes and source. With a chart, the
 * chart of the page stands in for the rows, which stay complete in the CSV and XLSX files.
 */
export function cardSvg(
  input: CardExport,
  chart?: { drawn: Drawn; about: string; notes: readonly string[] } | null,
): { svg: string; height: number } {
  const { card, figure, place } = input;
  const columns = figure.columns.filter((column) => !column.exportOnly);
  const parts: string[] = [];
  let y = 24;
  const text = (line: string, x: number, size: number, weight = 400, fill = "#1a1d1e") => {
    parts.push(
      `<text x="${x}" y="${y}" font-size="${size}" font-weight="${weight}" font-family="system-ui, sans-serif" fill="${fill}">${escapeXml(line)}</text>`,
    );
  };
  const block = (value: string, width: number, size: number, weight = 400, fill?: string) => {
    for (const line of wrap(value, width)) {
      y += size * 1.35;
      text(line, 32, size, weight, fill);
    }
  };
  block(figure.question, 54, 28, 600);
  // A place's own caption starts with its name; beside a chart it is not said twice.
  const where = chart && figure.caption.startsWith(place) ? "" : `${place} · `;
  block(`${card.title} · ${where}${figure.caption}`, 110, 14, 400, "#57616a");
  y += 8;
  block(figure.takeaway, 88, 18, 600);
  y += 12;
  if (chart) {
    const { svg, width, height } = chart.drawn;
    block(chart.about, 118, 13, 400, "#57616a");
    y += 16;
    parts.push(
      `<svg x="32" y="${y}" width="${width}" height="${height}" viewBox="0 0 ${width} ${height}" color="#1a1d1e">${svg.replace(/^<svg[^>]*>/, "")}`,
    );
    y += height;
  }
  let group: string | undefined;
  for (const row of chart ? [] : figure.rows) {
    if (row.group && row.group !== group) {
      group = row.group;
      y += 8;
      block(group, 80, 16, 600);
    }
    const value = columns
      .map((column) =>
        columns.length === 1
          ? cellText(row.cells[column.key], column)
          : `${column.label}: ${cellText(row.cells[column.key], column)}`,
      )
      .join(" · ");
    y += 10;
    block(row.label, 100, 15, 600);
    block(row.note ? `${value}. ${row.note}` : value, 118, 13, 400, "#57616a");
    if (row.bar) {
      const full = WIDTH - 64;
      const share = Math.min(100, Math.max(0, row.bar.share));
      y += 8;
      parts.push(
        `<rect x="32" y="${y}" width="${full}" height="12" fill="#eef0f1"/>`,
        `<rect x="32" y="${y}" width="${(full * share) / 100}" height="12" fill="${TONE_COLORS[row.tone ?? "good"]}"/>`,
      );
      if (row.bar.target !== undefined)
        parts.push(
          `<rect x="${32 + (full * Math.min(100, Math.max(0, row.bar.target))) / 100 - 1.5}" y="${y - 4}" width="3" height="20" fill="#1a1d1e"/>`,
        );
      y += 16;
    }
  }
  y += 14;
  for (const line of [...(chart?.notes ?? figure.notes), ...sourceLines(input)])
    block(line, 130, 12, 400, "#57616a");
  const height = Math.ceil(y + 28);
  return {
    svg: `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${WIDTH} ${height}" width="${WIDTH}" height="${height}" role="img" aria-label="${escapeXml(figure.question)}"><rect width="${WIDTH}" height="${height}" fill="#ffffff"/>${parts.join("")}</svg>`,
    height,
  };
}
