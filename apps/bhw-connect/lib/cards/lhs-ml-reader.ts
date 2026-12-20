import "server-only";
import { cardDb, closed, provinceShapes, regionNames, rowsOf, scopeOf } from "./db";
import { LHS_YEAR } from "./lhs-ml";
import {
  lhsAreaReading,
  lhsPlaceReading,
  type LhsStep,
  type LhsStepCount,
  type LhsSystem,
} from "./lhs-ml-reading";
import type { CardReader } from "./readers";

const COLUMNS =
  "id,system_name,system_type,geo_code,node_code,region_code,form_status,maturity_level,boundary_note";
/** The two provinces made from the one the source still records. */
const DIVIDED = ["19087", "19088"];

export const readLhsMl: CardReader = async (datasetId, selection, detail) => {
  const systems = () =>
    cardDb()
      .from("lhsml_system")
      .select(COLUMNS)
      .eq("dataset_id", datasetId)
      .eq("fiscal_year", LHS_YEAR);
  const inScope = (scope: string) =>
    rowsOf<LhsSystem>(scope === "PH" ? systems() : systems().eq("region_code", scope));
  const scope = scopeOf(selection);
  if (scope) {
    const [rows, steps, regions] = await Promise.all([
      inScope(scope),
      detail
        ? rowsOf<LhsStepCount>(
            cardDb()
              .from("lhsml_characteristic_summary")
              .select("characteristic_no,n_systems,n_preparatory,n_organizational,n_functional")
              .eq("dataset_id", datasetId)
              .eq("fiscal_year", LHS_YEAR)
              .eq("scope_code", scope),
          )
        : undefined,
      detail ? regionNames() : undefined,
    ]);
    if (!rows.length) return closed("unavailable", "No local health system is registered here.");
    return lhsAreaReading({
      systems: rows,
      steps,
      regions,
      shapes: provinceShapes(scope),
      national: scope === "PH",
    });
  }
  const code = selection.mode === "psgc" ? selection.code : "";
  const [system] = await rowsOf<LhsSystem>(
    systems().or(`geo_code.eq.${code},node_code.eq.${code}`),
  );
  if (!system)
    return closed(
      "unsupported",
      DIVIDED.includes(code)
        ? "The source still has one record for Maguindanao, from before it was divided into two provinces. It cannot be given to either one."
        : selection.mode === "psgc" && selection.level === "citymun"
          ? "Cities and municipalities inside a province have no maturity level of their own. Choose the province to see its system."
          : "This area is not registered as an integration site.",
    );
  const [steps, peers, regions] = await Promise.all([
    rowsOf<LhsStep>(
      cardDb()
        .from("lhsml_characteristic")
        .select("characteristic_no,preparatory,organizational,functional")
        .eq("system_id", system.id)
        .order("characteristic_no"),
    ),
    detail ? inScope(system.region_code) : undefined,
    detail ? regionNames() : undefined,
  ]);
  return lhsPlaceReading({
    system,
    steps,
    peers,
    regions,
    shapes: provinceShapes(system.region_code),
  });
};
