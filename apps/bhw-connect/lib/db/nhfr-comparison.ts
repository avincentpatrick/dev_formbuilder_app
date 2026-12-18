import "server-only";
import { readNhfrRecord, type NhfrRecord } from "./nhfr-record";
import { DATASET_SLUGS } from "./dataset";
import { comparisonSelectionSchema } from "@/lib/facilities/comparison";
export type NhfrComparisonRead =
  | { state: "available"; records: NhfrRecord[]; area: string }
  | { state: "invalid" | "missing" | "failed" };
export async function readNhfrComparison(
  snapshot: unknown,
  area: unknown,
  codes: unknown,
): Promise<NhfrComparisonRead> {
  const selection = comparisonSelectionSchema.safeParse({ area, codes });
  if (snapshot !== DATASET_SLUGS.nhfr || !selection.success) return { state: "invalid" };
  const results = await Promise.all(
    selection.data.codes.map((code) => readNhfrRecord(snapshot, code)),
  );
  if (results.some((r) => r.state === "failed")) return { state: "failed" };
  const records: NhfrRecord[] = [];
  for (const result of results) {
    if (result.state !== "available" || result.value.citymunCode !== selection.data.area)
      return { state: "missing" };
    records.push(result.value);
  }
  return { state: "available", records, area: selection.data.area };
}
