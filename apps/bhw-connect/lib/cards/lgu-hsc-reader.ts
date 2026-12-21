import "server-only";
import { cardDb, closed, provinceShapes, regionNames, rowsOf, scopeOf } from "./db";
import { HSC_YEAR } from "./lgu-hsc";
import {
  hscAreaReading,
  hscPlaceReading,
  type HscCount,
  type HscIndicator,
  type HscLgu,
  type HscType,
} from "./lgu-hsc-reading";
import type { CardReader } from "./readers";

/** Areas whose places have no boundary file of their own: Pateros, and the Special Geographic Area. */
const UNDRAWN = ["13817", "19999"];
const SGA_REGION = "19";

type LguRow = Omit<HscLgu, "name"> & { place: { geo_name: string } };
const LGU =
  "id,geo_code,node_code,lgu_type,region_code,province_code,place:dim_geo!hsc_lgu_geo_code_fkey(geo_name),results:hsc_result(indicator_id,result_status,result_value)";

export const readLguHsc: CardReader = async (datasetId, selection, detail) => {
  // Results come inside their LGU, so the row limit counts LGUs and not results.
  const query = () => cardDb().from("hsc_lgu").select(LGU).eq("dataset_id", datasetId);
  const lgus = async (request: ReturnType<typeof query>): Promise<HscLgu[]> =>
    (await rowsOf<LguRow>(request)).map(({ place, ...row }) => ({
      ...row,
      name: place.geo_name.trim(),
    }));
  const indicatorRows = rowsOf<HscIndicator>(
    cardDb()
      .from("hsc_indicator")
      .select(
        "id,indicator_no,label,category,unit,target_value,value_only_reason,supplied_by,sort_order",
      )
      .eq("dataset_id", datasetId)
      .order("sort_order"),
  );
  const counts = (scope: string) =>
    rowsOf<HscCount>(
      cardDb()
        .from("hsc_indicator_summary")
        .select("indicator_no,lgu_type,n_lgus,n_reported,n_not_reported,n_not_applicable,n_met")
        .eq("dataset_id", datasetId)
        .eq("scope_code", scope),
    );
  const scope = scopeOf(selection);
  if (scope) {
    const large = () => query().in("lgu_type", ["province", "city"]);
    const [indicators, summary, rows, regions] = await Promise.all([
      indicatorRows,
      counts(scope),
      detail ? lgus(scope === "PH" ? large() : large().eq("region_code", scope)) : undefined,
      detail && scope === "PH" ? regionNames() : undefined,
    ]);
    if (!summary.length) return closed("unavailable", `No LGU here has a ${HSC_YEAR} scorecard.`);
    return hscAreaReading({
      indicators,
      counts: summary,
      lgus: rows,
      regions,
      shapes: provinceShapes(scope),
      national: scope === "PH",
      sga: scope === "PH" || scope === SGA_REGION,
    });
  }
  const code = selection.mode === "psgc" ? selection.code : "";
  const [indicators, [lgu]] = await Promise.all([
    indicatorRows,
    lgus(query().or(`geo_code.eq.${code},node_code.eq.${code}`)),
  ]);
  if (!lgu) return closed("unavailable", `The source has no ${HSC_YEAR} scorecard for this place.`);
  const province = lgu.lgu_type === "province" ? lgu.geo_code : lgu.province_code;
  const ofType = (type: HscType) => query().eq("lgu_type", type);
  const inProvince = lgu.lgu_type !== "city" && province !== null;
  const [peers, inside, around] = await Promise.all([
    detail
      ? lgus(
          lgu.lgu_type === "municipality" && province
            ? ofType("municipality").eq("province_code", province)
            : ofType(lgu.lgu_type).eq("region_code", lgu.region_code),
        )
      : undefined,
    detail && lgu.lgu_type === "province" ? counts(lgu.geo_code) : undefined,
    !detail || lgu.lgu_type === "municipality"
      ? undefined
      : inProvince
        ? lgus(ofType("municipality").eq("province_code", lgu.geo_code))
        : lgus(query().in("lgu_type", ["province", "city"]).eq("region_code", lgu.region_code)),
  ]);
  return hscPlaceReading({
    lgu,
    indicators,
    peers,
    peersText:
      lgu.lgu_type === "municipality" && province ? "in the same province" : "in the same region",
    inside,
    mapLgus: around ?? peers,
    shapes: inProvince ? [`citymun/${province}.json`] : provinceShapes(lgu.region_code),
    hasMap: !(province && inProvince && UNDRAWN.includes(province)),
  });
};
