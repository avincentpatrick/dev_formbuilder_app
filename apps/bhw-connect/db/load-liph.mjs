#!/usr/bin/env node
/**
 * Loads the LIPH 2026-2028 release from the LIPHIS extract (docs/LIPH_ANALYTICS_READABILITY.md).
 *   node db/load-liph.mjs <folder of CSV files>            checks everything, keeps nothing
 *   node db/load-liph.mjs <folder of CSV files> --apply    keeps the result
 * Counts of planned items only. The costs in this extract contain entry errors and are never read.
 */
import { resolve } from "node:path";
import { pathToFileURL } from "node:url";
import { loadRelease, readContractFiles, requireThat, runLoader } from "./card-loader.mjs";

export const CYCLE = "2026-2027-2028";
const YEARS = CYCLE.split("-");
export const RELEASE = {
  slug: "liph-2026-2028",
  name: "Local Investment Plans for Health, 2026 to 2028",
  source_name: "DOH Local Investment Plan for Health Information System (LIPHIS v3)",
  license: null,
  methodology_md:
    "Counts of planned items from a snapshot of LIPHIS, as on its own dashboard. Peso amounts are held back because of entry errors.",
  geo_join_level: "province",
  as_of_date: "2026-10-29",
};
export const FILES = {
  liph_list: "7dd5666c3318cdd6d86181bcc55d27442c4e427a86fcad9de03ccdd0a0418b38",
  analytics_rollup: "07a790eafa87fff68c62a852c9fc551ab6da5213426cea3a4b5346de34dc8c06",
  ref_funding_source: "6d94171a8efc5710e4f8eba53016b527c3e8bb5107c5aff09aca3fad279da77d",
  ref_programs: "6c8411f293074ef238ae8180f50fae4d46afdc8f55a7aa674c69360b330549c0",
  ref_expense_category: "0c72b11ae1d3daaa3073b8314e177a00523c63032c8ce09858abb1c2164b8792",
};
/** Place codes the source still lists although the area was renamed, moved or divided. */
export const RETIRED = ["06045", "07046", "07061", "13740", "13750", "13760", "19038"];

/** Source number, source name, reader's label. A name that changed stops the load. */
export const PAYERS = [
  ["1", "PROVINCE / HUC / ICC", "Province or independent city"],
  ["2", "MUNICIPALITY / CC", "Municipality or component city"],
  ["3", "DOH-CENTRAL OFFICE", "DOH Central Office"],
  ["4", "DOH-CHD / MOH-BARMM", "DOH regional office or MOH-BARMM"],
  ["5", "PHILHEALTH", "PhilHealth"],
  ["6", "OTHERS", "Other sources"],
  ["7", "UNFUNDED", "No funding source yet"],
];
export const PROGRAMS = [
  ["1", "Local Health Systems Development", "Local health systems development"],
  ["2", "Public Health Programs", "Public health programs"],
  ["3", "Health Promotion and Sanitation", "Health promotion and sanitation"],
  ["4", "Epidemiology and Surveillance", "Epidemiology and surveillance"],
  [
    "5",
    "Disaster Risk Reduction and Management in Health",
    "Disaster risk reduction and management in health",
  ],
  ["6", "Health Facility Development and Regulation", "Health facility development and regulation"],
  [
    "7",
    "Pharmaceutical, Supply Chain and Logistics Management",
    "Medicines, supply chain and logistics",
  ],
  ["8", "Digital Health", "Digital health"],
  ["9", "Hospital Programs (Not HFEP)", "Hospital programs, other than facility enhancement"],
  ["10", "Medical Assistance Program", "Medical assistance"],
  ["11", "HRH Management and Development", "Health workforce management and development"],
  ["12", "Tradtional and Alternative Health Care", "Traditional and alternative health care"],
];
/** The twenty Bangsamoro programs hold very few items between them: shown as one line. */
const BARMM = { code: 13, label: "MOH-BARMM programs", first: 13, last: 32 };
export const EXPENSES = [
  ["1", "Capital Outlay", "Buildings and equipment (capital outlay)"],
  ["2", "Personal Services", "Salaries and benefits (personal services)"],
  ["3", "Maintenance & Other Operating Expenses", "Supplies, training and other running costs"],
];

function labels(rows, nameKey, expected) {
  return new Map(
    expected.map(([id, name, label]) => {
      requireThat(
        rows.find((row) => row.id === id)?.[nameKey] === name,
        `“${name}” changed in the source`,
      );
      return [id, { code: Number(id), label }];
    }),
  );
}

/**
 * @typedef {{ plan_year: number, breakdown: string, category_no: number, label: string, n_items: number }} ItemCount
 * @typedef {{ source_code: string, plan_name: string, geo_code: string, node_code: string | null, counts: ItemCount[] }} Plan
 * @returns {{ plans: Plan[], report: Record<string, number> }}
 */
export function prepareLiph(files, places) {
  const payers = labels(files.ref_funding_source, "funding_source", PAYERS);
  const programs = labels(files.ref_programs, "program_name", PROGRAMS);
  const expenses = labels(files.ref_expense_category, "expense_category", EXPENSES);
  requireThat(files.ref_funding_source.length === PAYERS.length, "The payers changed");
  requireThat(files.ref_expense_category.length === EXPENSES.length, "The expense types changed");
  for (const row of files.ref_programs)
    if (!programs.has(row.id)) {
      const no = Number(row.id);
      requireThat(
        no >= BARMM.first && no <= BARMM.last && row.program_name.startsWith("MOH-BARMM "),
        `Unknown program ${row.id}`,
      );
      programs.set(row.id, BARMM);
    }

  const plans = new Map();
  for (const row of files.liph_list) {
    const code = row.prov_huc_icc;
    requireThat(row.year === CYCLE, `Plan ${row.id} is for another cycle`);
    requireThat(
      !plans.has(row.id) && ![...plans.values()].some((p) => p.source_code === code),
      `Plan ${row.id} is repeated`,
    );
    const retired = RETIRED.includes(code);
    requireThat(retired !== Boolean(places.get(code)), `Plan ${row.id}: check place ${code}`);
    const place = retired ? null : places.place(places.onlyCity(code) ?? code);
    plans.set(row.id, {
      source_code: code,
      retired,
      ...place,
      plan_name: place && places.get(place.geo_code).geo_name.trim(),
      counts: new Map(),
    });
  }

  let items = 0;
  let left_out = 0;
  for (const row of files.analytics_rollup) {
    const plan = plans.get(row.list_id);
    const n = Number(row.total);
    requireThat(
      plan && plan.source_code === row.prov_huc_icc && row.cycle === CYCLE,
      `Summary row ${row.id} does not belong to its plan`,
    );
    requireThat(
      YEARS.includes(row.aop_year) && Number.isInteger(n) && n > 0,
      `Summary row ${row.id} has an unknown year or count`,
    );
    if (plan.retired) {
      left_out += n;
      continue;
    }
    items += n;
    for (const [breakdown, found] of [
      ["all", { code: 0, label: "All items" }],
      ["payer", payers.get(row.fund_source_id)],
      ["program", programs.get(row.program_id)],
      ["expense", expenses.get(row.expense_cat_id)],
    ]) {
      requireThat(found, `Summary row ${row.id} has an unknown ${breakdown}`);
      const id = [row.aop_year, breakdown, found.code].join(":");
      const count = plan.counts.get(id) ?? {
        plan_year: Number(row.aop_year),
        breakdown,
        category_no: found.code,
        label: found.label,
        n_items: 0,
      };
      count.n_items += n;
      plan.counts.set(id, count);
    }
  }
  const kept = [...plans.values()]
    .filter((p) => !p.retired)
    .map((plan) => ({ ...plan, counts: [...plan.counts.values()] }));
  const withItems = (year) =>
    kept.filter((p) => p.counts.some((c) => c.plan_year === Number(year))).length;
  return {
    plans: kept,
    report: {
      plans: kept.length,
      with_items: kept.filter((p) => p.counts.length).length,
      ...Object.fromEntries(YEARS.map((year) => [`with_items_${year}`, withItems(year)])),
      items,
      items_left_out: left_out,
    },
  };
}

export async function loadLiph(client, files, { apply = false } = {}) {
  return loadRelease(client, {
    release: RELEASE,
    apply,
    prepare: (places) => prepareLiph(files, places),
    async insert(rows, dataset_id, { plans }) {
      const ids = await rows(
        "liph_plan",
        [
          "dataset_id",
          "source_code",
          "plan_name",
          "geo_code",
          "node_code",
          "region_code",
          "province_code",
        ],
        plans.map((p) => ({ ...p, dataset_id })),
        "id, source_code",
      );
      const bySource = new Map(ids.map((row) => [row.source_code, row.id]));
      await rows(
        "liph_item_count",
        ["plan_id", "plan_year", "breakdown", "category_no", "label", "n_items"],
        plans.flatMap((p) =>
          p.counts.map((count) => ({ ...count, plan_id: bySource.get(p.source_code) })),
        ),
      );
    },
  });
}
if (process.argv[1] && import.meta.url === pathToFileURL(resolve(process.argv[1])).href)
  await runLoader((client, folder, options) =>
    loadLiph(client, readContractFiles(folder, FILES), options),
  );
