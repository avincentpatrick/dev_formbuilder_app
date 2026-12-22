import { NextResponse } from "next/server";
import { drawChart, WIDE } from "@/lib/cards/chart-svg";
import { cardChart, chartNotes } from "@/lib/cards/charts";
import { cardCsv, cardSvg, cardTable, sourceLines } from "@/lib/cards/export";
import { CARD_EXPORT_FORMATS, type CardExportFormat } from "@/lib/cards/links";
import { readCard } from "@/lib/cards/read";
import { getCard } from "@/lib/cards/registry";
import { cardVisualsOn } from "@/lib/cards/visuals";
import { getCatalogGeography } from "@/lib/catalog/geography";
import { parseCatalogParams } from "@/lib/catalog/navigation";
import { figureFile } from "@/lib/exports/figure-file";

export const runtime = "nodejs";
const refuse = (status: number, error: string) => NextResponse.json({ error }, { status });

/** Every figure of every standard card, in every format, read again from the scope in the address. */
export async function GET(request: Request) {
  const params = new URL(request.url).searchParams;
  const format = params.get("format") as CardExportFormat | null;
  const parsed = parseCatalogParams({
    mode: params.get("mode") ?? undefined,
    location: params.get("location") ?? undefined,
    dataset: params.get("dataset") ?? undefined,
  });
  const card = getCard(parsed?.card);
  if (!parsed || !card || !format || !CARD_EXPORT_FORMATS.includes(format))
    return refuse(400, "Invalid export parameters");
  if (parsed.selection.mode === "district") return refuse(400, "Invalid export parameters");
  const [reading, geography] = await Promise.all([
    readCard(card, parsed.selection),
    getCatalogGeography(parsed.selection),
  ]);
  if (reading?.state === "failed" || geography.state === "failed")
    return refuse(503, "The figures could not be loaded. Please try again.");
  const figure = reading?.figures.find((f) => f.id === params.get("figure"));
  if (!reading || !figure || geography.state !== "available")
    return refuse(404, "Figure not found");
  const place = geography.current?.name ?? "All reporting places";
  const input = { card, figure, reading, place };
  const name = `${card.id}-${figure.id}-${geography.current?.code ?? "all"}`.toLowerCase();
  const send = (body: BodyInit, mime: string) =>
    new NextResponse(body, {
      headers: {
        "Content-Type": mime,
        "Content-Disposition": `attachment; filename="${name}.${format}"`,
        "Cache-Control": "no-store",
      },
    });
  if (format === "csv") return send(cardCsv(input), "text/csv; charset=utf-8");
  if (format === "xlsx") {
    const { default: ExcelJS } = await import("exceljs");
    const workbook = new ExcelJS.Workbook();
    const sheet = workbook.addWorksheet("Data");
    sheet.addRow([figure.question]).font = { bold: true, size: 14 };
    sheet.addRow([`${card.title}: ${place}`]);
    sheet.addRow([figure.takeaway]);
    sheet.addRow([]);
    cardTable(input).forEach((row, i) => {
      const added = sheet.addRow(row);
      if (i === 0) added.font = { bold: true };
    });
    sheet.columns.forEach((column, i) => (column.width = i === 0 ? 44 : 24));
    const about = workbook.addWorksheet("About this data");
    for (const line of [figure.caption, ...figure.notes, ...sourceLines(input)])
      about.addRow([line]);
    about.getColumn(1).width = 110;
    return send(
      await workbook.xlsx.writeBuffer(),
      "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
    );
  }
  // A picture shows the view the reader had open. With the switch off, `view` means nothing.
  const chart =
    params.get("view") === "chart" && cardVisualsOn()
      ? cardChart(card.id, figure, reading.figures)
      : null;
  const picture = cardSvg(
    input,
    chart && { drawn: drawChart(chart, WIDE), about: chart.about, notes: chartNotes(figure) },
  );
  const file = await figureFile(format, picture, figure.question, `${card.title}: ${place}`);
  return send(typeof file.body === "string" ? file.body : new Uint8Array(file.body), file.mime);
}
