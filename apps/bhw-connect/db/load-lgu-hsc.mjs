#!/usr/bin/env node
/**
 * Loads the LGU Health Scorecard 2024 release (docs/LGU_HSC_ANALYTICS_READABILITY.md).
 *   node db/load-lgu-hsc.mjs <folder of CSV files>            checks everything, keeps nothing
 *   node db/load-lgu-hsc.mjs <folder of CSV files> --apply    keeps the result
 */
import { resolve } from "node:path";
import { pathToFileURL } from "node:url";
import { loadRelease, readContractFiles, requireThat, runLoader } from "./card-loader.mjs";

export const YEAR = "2024";
export const RELEASE = {
  slug: "lgu-hsc-2024",
  name: "LGU Health Scorecard, 2024",
  source_name: "DOH LGU Health Scorecard information system",
  license: null,
  methodology_md:
    "Scorecard results for 2024 as exported on 3 November 2026. Met means the value reaches the stated target.",
  geo_join_level: "citymun",
  as_of_date: "2026-11-03",
};
/** Which LGU types each indicator applies to. */
const INDICATOR_LEVELS = "tbl_indicator_accesslevel";
export const FILES = {
  tbl_indicator_main_data: "9dcb7e3a599ea24953c0c393bd0435c47e0fc151011bd76fd0418b9a173b0158",
  tbl_indicator_main: "7a342e6b870e302f25fbeeff65d3a536769f7f962adf18a9b6d84ba84182af93",
  tbl_indicator_list: "e128ccb453db67a43425abe5b6c9289acab062f977d8b82f8881b080ff4766b6",
  [INDICATOR_LEVELS]: "7a808dc6edb6af6cc11e32f4ba94da6ed7453111f81989a395dfa550457c9a1f",
  tbl_submitted_scorecard: "684714734f93524b242d7c741c315dda5cb86c119b899fdd635f9b501941b005",
  ref_city_2025: "a9dd8abe3bc13e0af2fc37d23763323991e61ab1067df5d77e2f8519ff22eec4",
  ref_province_2025: "244a71f1dbb8d047f41726aeca5e4173ab434d9b8d613ba8843a1b2d01677c6b",
};

const TYPE_BY_LEVEL = { 4: "province", 5: "city", 6: "municipality" };
const SUPPLIER = { 1: "LGU", 2: "National agency", 3: "Field Health Services Information System" };
const NO_TARGET = "The source states no national target.";
const GOVERNANCE = "Leadership and governance";
const SERVICES = "Safe, high-quality and people-centered services";
/** The 2024 indicators shown: source number, words for a reader, unit, target, LGU levels. */
export const INDICATORS = [
  [
    652,
    "Share of the LGU budget allocated to health",
    GOVERNANCE,
    "percent",
    null,
    "45",
    NO_TARGET,
  ],
  [653, "Share of the LGU budget allocated to health", GOVERNANCE, "percent", null, "6", NO_TARGET],
  [
    654,
    "Health investment plan concurred by the DOH regional office",
    GOVERNANCE,
    "yes_no",
    100,
    "45",
  ],
  [655, "Health investment plan endorsed to the province", GOVERNANCE, "yes_no", 100, "6"],
  [656, "Working local health board", GOVERNANCE, "yes_no", 100, "456"],
  [657, "Working local AIDS council", GOVERNANCE, "yes_no", 100, "456"],
  [
    658,
    "Accredited Konsulta providers",
    "Every Filipino experiences health and well-being",
    "count",
    null,
    "456",
    "The source has not set a target.",
  ],
  [659, "Fully immunized children", SERVICES, "percent", 95, "456"],
  [660, "At least four prenatal check-ups", SERVICES, "percent", 88.2, "456"],
  [661, "Adults risk-assessed with PhilPEN", SERVICES, "percent", 30, "456"],
  [
    662,
    "TB cases notified",
    SERVICES,
    "per_100k",
    null,
    "456",
    "The target in the source is in a different unit, so no comparison is made.",
  ],
  [663, "TB treatment success", SERVICES, "percent", 90, "456"],
  [664, "Approved nutrition action plan", SERVICES, "yes_no", 100, "456"],
  [665, "Nutrition action officer with staff", SERVICES, "yes_no", 100, "4"],
  [666, "Nutrition action officer with staff", SERVICES, "yes_no", 100, "56"],
  [667, "Households using safely managed drinking water", SERVICES, "percent", 73.62, "456"],
  [668, "Households using safely managed sanitation", SERVICES, "percent", 74.58, "456"],
  [
    670,
    "Disaster risk management for health in place",
    "Ready for health crises and emergencies",
    "yes_no",
    100,
    "456",
  ],
  [
    671,
    "Health promotion policies carried out",
    "Disease prevention and health promotion",
    "yes_no",
    100,
    "456",
  ],
  [
    672,
    "Localized mental health program",
    "Mental health and overall well-being",
    "yes_no",
    100,
    "456",
  ],
  [
    676,
    "Full hazard pay and allowances for health workers",
    "Protection of health workers' rights and well-being",
    "yes_no",
    100,
    "456",
  ],
].map(([no, label, category, unit, target, levels, reason = null]) => ({
  no,
  label,
  category,
  unit,
  target,
  levels: [...levels],
  reason,
}));

/** Named because the source's crosswalk has no current code for them. For 2024 only. */
const FIXED = {
  133900: "13806",
  153839: "1908703",
  1538: "19087",
  1539: "19088",
  1599: "19999",
  ...Object.fromEntries([1, 2, 3, 4, 5, 6, 7].map((n) => [`15990${n}`, `199990${n}`])),
};

const id = (text) => String(Number(text));
const empty = (text) => text === "" || text === "\\N" || text === "ND";

function checkIndicators(files) {
  const titles = new Map(files.tbl_indicator_list.map((row) => [id(row.DataID), row]));
  const main = new Map(
    files.tbl_indicator_main
      .filter((row) => row.Indicator_Profile_Year === YEAR)
      .map((row) => [id(row.DataID), row]),
  );
  return INDICATORS.map((want, i) => {
    const row = main.get(String(want.no));
    const title = row && titles.get(id(row.Indicator_Title));
    requireThat(title && row.Indicator_Status === "1", `Indicator ${want.no} is not active`);
    requireThat(row.Internal_Benchmark_Checking === "1", `Indicator ${want.no}: unknown direction`);
    // 662 holds a placeholder in another unit (see the worksheet); every other target must agree.
    const stated = Number(row.Target_Value);
    requireThat(
      want.no === 662 ||
        (want.target === null ? row.Target_Value === "NA" : stated === want.target),
      `Indicator ${want.no}: the target changed`,
    );
    const levels = files[INDICATOR_LEVELS].filter(
      (r) => r.ProfileYear === YEAR && id(r.Indicator_ID) === String(want.no),
    )
      .map((r) => r.UserType)
      .sort();
    requireThat(levels.join() === want.levels.join(), `Indicator ${want.no}: LGU levels changed`);
    requireThat(SUPPLIER[row.DataSource], `Indicator ${want.no}: unknown supplier`);
    return {
      indicator_no: want.no,
      sort_order: i + 1,
      label: want.label,
      source_title: title.Indicator_Title.trim().replace(/\s+/g, " "),
      category: want.category,
      unit: want.unit,
      target_value: want.target,
      value_only_reason: want.reason,
      lgu_types: want.levels.map((level) => TYPE_BY_LEVEL[level]),
      supplied_by: SUPPLIER[row.DataSource],
    };
  });
}

function crosswalk(rows, from, to, places, skip = () => false) {
  const out = new Map();
  for (const row of rows)
    if (row.status === "A" && places.get(row[to]) && !skip(row))
      out.set(row[from], (out.get(row[from]) ?? new Set()).add(row[to]));
  return out;
}

export function readResult(text, unit) {
  if (empty(text)) return { result_status: "not_reported", result_value: null };
  if (text === "NA") return { result_status: "not_applicable", result_value: null };
  requireThat(/^\d+(\.\d+)?$/.test(text), "A result is neither a number nor a known state");
  const result_value = Number(text);
  requireThat(
    unit !== "yes_no" || result_value === 0 || result_value === 100,
    "A yes or no result holds another number",
  );
  return { result_status: "reported", result_value };
}

export function prepareLguHsc(files, places) {
  const indicators = checkIndicators(files);
  const cities = crosswalk(files.ref_city_2025, "citycode_9", "citycode", places);
  // A city that left its province keeps the province's old number: only the province's own row counts.
  const provinces = crosswalk(files.ref_province_2025, "provcode_9", "provcode", places, (row) =>
    row.provname.includes("(HUC)"),
  );
  const lgus = new Map();
  for (const row of files.tbl_submitted_scorecard.filter((r) => r.ProfileYear === YEAR)) {
    const code = row.DCF_Level_Value;
    const lgu_type = TYPE_BY_LEVEL[row.DCF_Level_Code];
    requireThat(lgu_type && !lgus.has(code), `Scorecard ${code} is repeated or of unknown level`);
    const found = FIXED[code]
      ? [FIXED[code]]
      : [...((lgu_type === "province" ? provinces : cities).get(code) ?? [])];
    requireThat(found.length === 1, `Scorecard ${code} has ${found.length} current places`);
    lgus.set(code, { source_code: code, lgu_type, ...places.place(found[0]) });
  }
  const values = new Map();
  const unnamed = new Set();
  for (const row of files.tbl_indicator_main_data) {
    if (row.Indicator_Profile_Year !== YEAR) continue;
    const code = empty(row.city) ? row.province : row.city;
    if (!lgus.has(code)) {
      unnamed.add(code);
      continue;
    }
    const key = `${code}:${id(row.Indicator_ID)}`;
    requireThat(!values.has(key), `Result ${key} is repeated`);
    values.set(key, row.Indicator_Value.trim());
  }
  // One code holds results but has no name and no scorecard. Any other is a new problem.
  requireThat(
    [...unnamed].every((code) => code === "159908"),
    "Results for an LGU without a scorecard",
  );
  const results = [...lgus.values()].flatMap((lgu) =>
    indicators
      .filter((indicator) => indicator.lgu_types.includes(lgu.lgu_type))
      .map((indicator) => ({
        source_code: lgu.source_code,
        indicator_no: indicator.indicator_no,
        ...readResult(
          values.get(`${lgu.source_code}:${indicator.indicator_no}`) ?? "",
          indicator.unit,
        ),
      })),
  );
  const count = (status) => results.filter((r) => r.result_status === status).length;
  return {
    indicators,
    lgus: [...lgus.values()],
    results,
    report: {
      lgus: lgus.size,
      indicators: indicators.length,
      reported: count("reported"),
      not_reported: count("not_reported"),
      not_applicable: count("not_applicable"),
      codes_without_a_scorecard: unnamed.size,
    },
  };
}

export async function loadLguHsc(client, files, { apply = false } = {}) {
  return loadRelease(client, {
    release: RELEASE,
    apply,
    prepare: (places) => prepareLguHsc(files, places),
    async insert(rows, dataset_id, { indicators, lgus, results }) {
      const indicatorIds = await rows(
        "hsc_indicator",
        [
          "dataset_id",
          "indicator_no",
          "sort_order",
          "label",
          "source_title",
          "category",
          "unit",
          "target_value",
          "value_only_reason",
          "lgu_types",
          "supplied_by",
        ],
        indicators.map((row) => ({ ...row, dataset_id })),
        "id, indicator_no",
      );
      const lguIds = await rows(
        "hsc_lgu",
        [
          "dataset_id",
          "source_code",
          "lgu_type",
          "geo_code",
          "node_code",
          "region_code",
          "province_code",
        ],
        lgus.map((row) => ({ ...row, dataset_id })),
        "id, source_code",
      );
      const byNo = new Map(indicatorIds.map((row) => [row.indicator_no, row.id]));
      const byCode = new Map(lguIds.map((row) => [row.source_code, row.id]));
      await rows(
        "hsc_result",
        ["lgu_id", "indicator_id", "result_status", "result_value"],
        results.map((row) => ({
          ...row,
          lgu_id: byCode.get(row.source_code),
          indicator_id: byNo.get(row.indicator_no),
        })),
      );
    },
  });
}
if (process.argv[1] && import.meta.url === pathToFileURL(resolve(process.argv[1])).href)
  await runLoader((client, folder, options) =>
    loadLguHsc(client, readContractFiles(folder, FILES), options),
  );
