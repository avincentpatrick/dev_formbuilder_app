import { z } from "zod";
import type { NhfrFacility } from "@/lib/db/nhfr";
import { licensingLabel } from "./licensing-label";
import { formatCount } from "@/lib/format";

export const comparisonCodeSchema = z.string().regex(/^[A-Za-z0-9_-]{1,100}$/);
export const comparisonCodesSchema = z
  .array(comparisonCodeSchema)
  .max(3)
  .refine((codes) => new Set(codes).size === codes.length);
export const comparisonSelectionSchema = z.object({
  area: z.string().regex(/^\d{7}$/),
  codes: comparisonCodesSchema.refine((codes) => codes.length >= 2),
});
/** The same explicit values feed the screen and its CSV, without private source fields. */
export function comparisonFields(f: NhfrFacility): [string, string][] {
  return [
    ["Facility code", f.facilityCode],
    ["Facility type", f.facilityType?.trim() || "Not stated"],
    ["Ownership", [f.ownershipMajor, f.ownershipSub].filter(Boolean).join(" · ") || "Not stated"],
    ["Barangay recorded in source", f.barangayName?.trim() || "Not stated"],
    ["Recorded bed capacity", f.bedCapacity > 0 ? formatCount(f.bedCapacity) : "Not recorded"],
    ["Licensing label in this snapshot", licensingLabel(f.licensingStatus)],
  ];
}
export function comparisonCsv(facilities: NhfrFacility[], area: string): string {
  const rows = [
    [
      "Facility",
      ...comparisonFields(facilities[0]).map(([label]) => label),
      "City / municipality code",
      "Snapshot",
      "Source",
      "Retrieved",
      "Interpretation",
    ],
    ...facilities.map((f) => [
      f.facilityName || "Name not stated",
      ...comparisonFields(f).map(([label, value]) =>
        label === "Recorded bed capacity" && f.bedCapacity > 0 ? String(f.bedCapacity) : value,
      ),
      area,
      "September 2026",
      "DOH National Health Facility Registry",
      "2026-09-05",
      "Snapshot records only; beds are not availability; licensing is not current compliance; barangays are not exact addresses.",
    ]),
  ];
  const cell = (value: string) =>
    `"${value.replace(/^[=+@\-\t\r\n]/, "'$&").replaceAll('"', '""')}"`;
  return "\uFEFF" + rows.map((row) => row.map(cell).join(",")).join("\r\n");
}
