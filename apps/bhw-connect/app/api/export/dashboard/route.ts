import { NextResponse } from "next/server";
import { z } from "zod";
import { dashboardFile } from "@/lib/exports/dashboard-file";
import { readDashboardFigure } from "@/lib/exports/dashboard-figures";
import { DASHBOARD_FORMATS } from "@/lib/exports/dashboard-links";
import { dashboardVisualsOn } from "@/lib/exports/dashboard-visuals";
import { getAvailableUucEditions } from "@/lib/db/uuc-phc-edition";
import { geoLevelSchema } from "@/lib/filters/schema";

export const runtime = "nodejs";
const refuse = (status: number, error: string) => NextResponse.json({ error }, { status });

const place = { geoLevel: geoLevelSchema, geoCode: z.string().min(1).max(20) };
const key = z.string().min(1).max(200);
const schema = z.discriminatedUnion("figure", [
  z.object({ figure: z.literal("fhsis-areas"), ...place, indicator: key }),
  z.object({ figure: z.literal("fhsis-breakdown"), ...place, indicator: key }),
  z.object({ figure: z.literal("fhsis-program"), ...place, program: key, unit: key }),
  z.object({ figure: z.literal("fhsis-workforce"), ...place }),
  z.object({ figure: z.literal("uuc-regions"), edition: z.string().regex(/^\d{4}$/) }),
]);

/** A figure of the FHSIS or UUC for PHC pages, read again from its address. Absent while the switch is off. */
export async function GET(request: Request) {
  if (!dashboardVisualsOn()) return refuse(404, "Not found");
  const params = Object.fromEntries(new URL(request.url).searchParams);
  const parsed = schema.safeParse(params);
  const format = DASHBOARD_FORMATS.find((f) => f === params.format);
  if (!parsed.success || !format) return refuse(400, "Invalid export parameters");
  const ref = parsed.data;
  const edition =
    ref.figure === "uuc-regions"
      ? ((await getAvailableUucEditions()).find((e) => e.year === ref.edition) ?? null)
      : null;
  const figure = await readDashboardFigure(ref, edition);
  if (figure === "failed") return refuse(503, "The figures could not be loaded. Please try again.");
  if (!figure) return refuse(404, "Figure not found");
  const file = await dashboardFile(figure, format);
  return new NextResponse(typeof file.body === "string" ? file.body : new Uint8Array(file.body), {
    headers: {
      "Content-Type": file.mime,
      "Content-Disposition": `attachment; filename="${figure.filename}.${format}"`,
      "Cache-Control": "no-store",
    },
  });
}
