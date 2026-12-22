import "server-only";
import { cardDb, closed, provinceShapes, regionNames, rowsOf, scopeOf } from "./db";
import { liphAreaReading, liphPlaceReading, type LiphCount, type LiphPlan } from "./liph-reading";
import type { CardReader } from "./readers";

/** Yearly totals come inside their plan, so the row limit counts plans and not items. */
const PLAN =
  "id,plan_name,geo_code,node_code,region_code,years:liph_item_count(plan_year,n_items)" as const;
const COUNT = "plan_year,breakdown,category_no,label,n_items" as const;

export const readLiph: CardReader = async (datasetId, selection, detail) => {
  const plans = () =>
    cardDb()
      .from("liph_plan")
      .select(PLAN)
      .eq("dataset_id", datasetId)
      .eq("years.breakdown", "all");
  const inScope = (scope: string) =>
    rowsOf<LiphPlan>(scope === "PH" ? plans() : plans().eq("region_code", scope));
  const countsOf = (scope: string) =>
    rowsOf<LiphCount>(
      cardDb()
        .from("liph_area_summary")
        .select(COUNT)
        .eq("dataset_id", datasetId)
        .eq("scope_code", scope)
        .order("category_no"),
    );
  const scope = scopeOf(selection);
  if (scope) {
    const [rows, counts, country, regions] = await Promise.all([
      inScope(scope),
      countsOf(scope),
      detail && scope !== "PH" ? countsOf("PH") : undefined,
      detail ? regionNames() : undefined,
    ]);
    if (!rows.length) return closed("unavailable", "The source has no investment plan here.");
    return liphAreaReading({
      plans: rows,
      counts,
      country,
      regions,
      shapes: provinceShapes(scope),
      national: scope === "PH",
    });
  }
  const code = selection.mode === "psgc" ? selection.code : "";
  const [plan] = await rowsOf<LiphPlan>(plans().or(`geo_code.eq.${code},node_code.eq.${code}`));
  if (!plan)
    return closed(
      "unsupported",
      "Municipalities, component cities and city districts plan inside the investment plan of their province or city. Choose that place to see its plan.",
    );
  const [counts, country, peers, regions] = await Promise.all([
    rowsOf<LiphCount>(
      cardDb().from("liph_item_count").select(COUNT).eq("plan_id", plan.id).order("category_no"),
    ),
    detail ? countsOf("PH") : undefined,
    detail ? inScope(plan.region_code) : undefined,
    detail ? regionNames() : undefined,
  ]);
  return liphPlaceReading({
    plan,
    counts,
    country,
    peers,
    regions,
    shapes: provinceShapes(plan.region_code),
  });
};
