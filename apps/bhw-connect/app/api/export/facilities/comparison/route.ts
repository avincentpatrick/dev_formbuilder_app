import { NextResponse } from "next/server";
import { readNhfrComparison } from "@/lib/db/nhfr-comparison";
import { comparisonCsv } from "@/lib/facilities/comparison";
export const runtime = "nodejs";
export async function GET(request: Request) {
  const params = new URL(request.url).searchParams;
  const result = await readNhfrComparison(
    params.get("snapshot"),
    params.get("area"),
    params.getAll("facility"),
  );
  if (result.state !== "available")
    return NextResponse.json(
      {
        error:
          result.state === "invalid"
            ? "Select two or three distinct facilities in one municipality and the accepted snapshot."
            : result.state === "missing"
              ? "One or more selected records are not available in this municipality and snapshot."
              : "The complete comparison could not be loaded. Please try again.",
      },
      { status: result.state === "invalid" ? 400 : result.state === "missing" ? 404 : 503 },
    );
  return new NextResponse(
    comparisonCsv(
      result.records.map((r) => r.facility),
      result.area,
    ),
    {
      headers: {
        "Content-Type": "text/csv; charset=utf-8",
        "Content-Disposition": 'attachment; filename="nhfr-facility-comparison-2026-09.csv"',
        "Cache-Control": "no-store",
      },
    },
  );
}
