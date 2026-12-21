import { z } from "zod";
import { facilitySearchQuery } from "./search";
import { catalogJourneyHref } from "@/lib/catalog/journey";
import { comparisonCodesSchema } from "./comparison";

export const NHFR_RECORD_SNAPSHOT = "nhfr-2026-09";
const viewSchema = z.object({
  types: z.array(z.string().min(1).max(200)).max(100).default([]),
  ownership: z.string().max(200).default(""),
  selected: z
    .string()
    .regex(/^$|^\d{10}$/)
    .default(""),
  search: z.string().max(200).default(""),
  order: z.enum(["name", "highest", "lowest"]).default("name"),
  page: z.number().int().min(0).max(5000).default(0),
  listSort: z.enum(["name", "type", "barangay"]).default("name"),
  listPage: z.number().int().min(0).max(5000).default(0),
  compare: comparisonCodesSchema.default([]),
});
export type FacilityView = z.infer<typeof viewSchema>;
export function readFacilityView(raw: string | null | undefined): FacilityView {
  try {
    if (raw && raw.length <= 24000) {
      const parsed = viewSchema.safeParse(JSON.parse(raw));
      if (parsed.success) return parsed.data;
    }
  } catch {
    /* Invalid navigation context never changes the record being read. */
  }
  return viewSchema.parse({});
}
export function facilityListHref(areaHref: string, query: string, view: FacilityView): string {
  const [pathname, raw] = areaHref.split("?");
  const params = new URLSearchParams(raw);
  params.delete("facilitySearch");
  if (query) params.set("facilitySearch", facilitySearchQuery(query));
  const normalized = viewSchema.parse(view);
  const defaults = viewSchema.parse({});
  const changed = Object.fromEntries(
    Object.entries(normalized).filter(
      ([key, value]) =>
        JSON.stringify(value) !== JSON.stringify(defaults[key as keyof FacilityView]),
    ),
  );
  params.delete("facilityView");
  if (Object.keys(changed).length) params.set("facilityView", JSON.stringify(changed));
  return `${pathname}${params.size ? `?${params}` : ""}#facility-list-search`;
}
export function facilityRecordHref(code: string, returnTo: string): string {
  const params = new URLSearchParams({ returnTo });
  return `/facilities/records/${NHFR_RECORD_SNAPSHOT}/${encodeURIComponent(code)}?${params}`;
}
/** Only reconstruct a return to this record's municipality, never an arbitrary redirect. */
export function facilityRecordReturn(
  raw: string | string[] | undefined,
  citymunCode: string,
): string {
  const fallback = `/facilities/citymun/${citymunCode}#facility-list-search`;
  if (
    typeof raw !== "string" ||
    raw.length > 40000 ||
    !raw.startsWith("/") ||
    raw.startsWith("//") ||
    /[\\\u0000-\u001f]/.test(raw)
  )
    return fallback;
  try {
    const url = new URL(raw, "https://local.invalid");
    if (url.origin !== "https://local.invalid") return fallback;
    let area: string;
    if (url.pathname === `/facilities/citymun/${citymunCode}`) area = url.pathname;
    else if (
      url.pathname === "/catalog" &&
      url.searchParams.get("mode") === "psgc" &&
      url.searchParams.get("dataset") === "nhfr" &&
      url.searchParams.get("location") === `citymun:${citymunCode}`
    ) {
      area = catalogJourneyHref(
        { mode: "psgc", level: "citymun", code: citymunCode },
        "nhfr",
        url.searchParams.get("mapState") ?? undefined,
      );
    } else return fallback;
    return facilityListHref(
      area,
      facilitySearchQuery(url.searchParams.get("facilitySearch") ?? undefined),
      readFacilityView(url.searchParams.get("facilityView")),
    );
  } catch {
    return fallback;
  }
}
