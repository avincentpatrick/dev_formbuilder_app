#!/usr/bin/env node
/**
 * Loads the LHS ML 2025 release from the LHSMLIS extract (docs/LHS_ML_ANALYTICS_READABILITY.md).
 *   node db/load-lhs-ml.mjs <folder of CSV files>            checks everything, keeps nothing
 *   node db/load-lhs-ml.mjs <folder of CSV files> --apply    keeps the result
 */
import { resolve } from "node:path";
import { pathToFileURL } from "node:url";
import { loadRelease, readContractFiles, requireThat, runLoader } from "./card-loader.mjs";

export const YEAR = "2025";
export const RELEASE = {
  slug: "lhs-ml-2025",
  name: "Local Health Systems Maturity Levels, fiscal year 2025",
  source_name: "DOH Bureau of Local Health Systems Development, LHSMLIS",
  license: null,
  methodology_md:
    "Validated results for fiscal year 2025 from a snapshot of LHSMLIS. Levels are the source's own.",
  geo_join_level: "province",
  as_of_date: "2026-11-04",
};
export const FILES = {
  bhw_connect_area_map: "658a99d112e670bf3ac5ee846fd92b913e760da6cd6aef4dd259bcbd60f2a675",
  characteristics: "5ec98dccd7ff51ec73a7fd3fa4c6936a73ed41c6a9d931cc28a8a19c0b723a06",
  v_count_status: "5a3f08fa30600efb82a472021ac8f16c9bc2e22c6736ff1b330e8158fdca21af",
  v_summary_status: "ed471b6678eafe8154bc876899412199a11f8a498193956fe665de159153d59e",
  v_summary_status_result: "3569dbd5c756c97b44d9459fe94013b67d2f2751bf45b69a16cf52394a6c0063",
  v_uhc_is: "5014e322264224e4231abbef7b675d9f77da6712fceeeb3ed25b35d5be3f308c",
};
/** One record from before the province was divided: shown in neither province. */
const UNDIVIDED = {
  1538: {
    region_code: "19",
    note: "The source has one record for Maguindanao from before it was divided into two provinces.",
  },
};
/** The city has one record and fourteen districts; it belongs to the city's own area only. */
const FIXED = { 133900: "13806" };
const LEVELS = {
  functional: "functional",
  organized: "organizational",
  ready_to_integrate: "preparatory",
  ongoing: "ongoing",
};

function flag(row, key) {
  requireThat(row[key] === "0" || row[key] === "1", `Unknown value in ${key}`);
  return row[key] === "1";
}
function only(rows, key) {
  const out = new Map();
  for (const row of rows) {
    requireThat(row[key] && !out.has(row[key]), `Missing or repeated ${key}`);
    out.set(row[key], row);
  }
  return out;
}
/** The rule the source follows: the weakest characteristic decides. */
function levelFrom(steps) {
  if (!steps.every((s) => s.preparatory)) return "ongoing";
  if (!steps.every((s) => s.organizational))
    return steps.every((s) => s.functional) ? null : "preparatory";
  return steps.every((s) => s.functional) ? "functional" : "organizational";
}

export function prepareLhsMl(files, places) {
  requireThat(
    files.characteristics.length === 10 &&
      files.characteristics.every((row, i) => row.id === String(i + 1)),
    "The ten characteristics changed",
  );
  const sites = only(files.v_uhc_is, "lgu_id");
  const ofYear = (rows) => rows.filter((row) => row.fiscal_year === YEAR);
  const results = only(ofYear(files.v_summary_status_result), "province_hucc_icc_id");
  requireThat(
    [...results.keys()].every((code) => sites.has(code)),
    "A result is not for a registered site",
  );
  const review = ofYear(files.v_count_status);
  requireThat(
    review.length === results.size * 10 && review.every((row) => row.review_status_id === "4"),
    "The year is not fully validated",
  );
  const stepsBySite = new Map();
  for (const row of ofYear(files.v_summary_status)) {
    const steps = stepsBySite.get(row.province_hucc_icc_id) ?? [];
    steps.push({
      characteristic_no: Number(row.characteristic_id),
      preparatory: flag(row, "preparatory_achieved"),
      organizational: flag(row, "organizational_achieved"),
      functional: flag(row, "functional_achieved"),
    });
    stepsBySite.set(row.province_hucc_icc_id, steps);
  }
  requireThat(stepsBySite.size === results.size, "Characteristics and results disagree on sites");
  const codes = new Map();
  for (const row of files.bhw_connect_area_map) {
    const province = row.uhc_is_lgu_type === "province";
    const key = `${province ? "province" : "city"}:${row.uhc_is_lgu_id}`;
    const code = province ? row.provcode : row.citycode;
    if (places.get(code)) codes.set(key, (codes.get(key) ?? new Set()).add(code));
  }
  const systems = [...sites.values()].map((site) => {
    const id = site.lgu_id;
    requireThat(["Province", "HUC", "ICC"].includes(site.city_class), "Unknown site class");
    const system_type = site.city_class === "Province" ? "province" : "city";
    const undivided = UNDIVIDED[id];
    let place;
    if (undivided) place = { geo_code: null, region_code: undivided.region_code };
    else {
      const found = FIXED[id] ? [FIXED[id]] : [...(codes.get(`${system_type}:${id}`) ?? [])];
      requireThat(found.length === 1, `Site ${id} has ${found.length} current places`);
      place = places.place(found[0]);
    }
    const result = results.get(id);
    const steps = (stepsBySite.get(id) ?? []).sort(
      (a, b) => a.characteristic_no - b.characteristic_no,
    );
    let maturity_level = null;
    if (result) {
      requireThat(
        steps.length === 10 && steps.every((s, i) => s.characteristic_no === i + 1),
        `Site ${id} does not have ten characteristics`,
      );
      const stated = Object.keys(LEVELS).filter((key) => flag(result, key));
      requireThat(stated.length <= 1, `Site ${id} has more than one level`);
      maturity_level = stated.length ? LEVELS[stated[0]] : null;
      requireThat(maturity_level === levelFrom(steps), `Site ${id}: level and steps disagree`);
    }
    return {
      source_code: id,
      fiscal_year: Number(YEAR),
      system_name: (place.geo_code ? places.get(place.geo_code).geo_name : site.lgu_name).trim(),
      system_type,
      ...place,
      form_status: result ? (maturity_level ? "level" : "not_stated") : "no_form",
      maturity_level,
      boundary_note: undivided?.note ?? null,
      steps,
    };
  });
  const count = (status) => systems.filter((s) => s.form_status === status).length;
  return {
    systems,
    report: {
      registered: systems.length,
      level: count("level"),
      not_stated: count("not_stated"),
      no_form: count("no_form"),
      no_current_place: systems.filter((s) => !s.geo_code).length,
    },
  };
}

export async function loadLhsMl(client, files, { apply = false } = {}) {
  return loadRelease(client, {
    release: RELEASE,
    apply,
    prepare: (places) => prepareLhsMl(files, places),
    async insert(rows, dataset_id, { systems }) {
      const ids = await rows(
        "lhsml_system",
        [
          "dataset_id",
          "source_code",
          "fiscal_year",
          "system_name",
          "system_type",
          "geo_code",
          "node_code",
          "region_code",
          "province_code",
          "form_status",
          "maturity_level",
          "boundary_note",
        ],
        systems.map((s) => ({ ...s, dataset_id })),
        "id, source_code",
      );
      const bySource = new Map(ids.map((row) => [row.source_code, row.id]));
      await rows(
        "lhsml_characteristic",
        ["system_id", "characteristic_no", "preparatory", "organizational", "functional"],
        systems.flatMap((s) =>
          s.steps.map((step) => ({ ...step, system_id: bySource.get(s.source_code) })),
        ),
      );
    },
  });
}
if (process.argv[1] && import.meta.url === pathToFileURL(resolve(process.argv[1])).href)
  await runLoader((client, folder, options) =>
    loadLhsMl(client, readContractFiles(folder, FILES), options),
  );
