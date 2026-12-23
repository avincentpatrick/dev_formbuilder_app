import { readFileSync } from "node:fs";
import pg from "pg";
import { describe, expect, it } from "vitest";
import { loadRelease, parseTable, placeIndex, readContractFiles } from "./card-loader.mjs";
import { INDICATORS, loadLguHsc, prepareLguHsc, readResult } from "./load-lgu-hsc.mjs";
import { loadLhsMl, prepareLhsMl } from "./load-lhs-ml.mjs";
import { EXPENSES, loadLiph, PAYERS, prepareLiph, PROGRAMS } from "./load-liph.mjs";

/** Made-up places in the shape of dim_geo, and made-up source rows. Nothing here is a real result. */
const GEO = [
  ["13", "region", "Region A", "PH", null],
  ["19", "region", "Region B", "PH", null],
  ["01028", "province", "PROVINCE ONE", "13", "13"],
  ["13806", "province", "CITY OF MANILA (HUC)", "13", "13"],
  ["13801", "province", "CITY TWO (HUC)", "13", "13"],
  ["19087", "province", "NORTH", "19", "19"],
  ["19088", "province", "SOUTH", "19", "19"],
  ["19999", "province", "SPECIAL AREA", "19", "19"],
  ["0102801", "citymun", "TOWN A", "01028", "13"],
  ["0102802", "citymun", "TOWN B", "01028", "13"],
  ["1380100", "citymun", "CITY TWO", "13801", "13"],
  ["1380601", "citymun", "DISTRICT A", "13806", "13"],
  ["1380602", "citymun", "DISTRICT B", "13806", "13"],
].map(([geo_code, geo_level, geo_name, parent_code, region_code]) => ({
  geo_code,
  geo_level,
  geo_name,
  parent_code,
  region_code,
}));
const places = placeIndex(GEO);

type Steps = [0 | 1, 0 | 1, 0 | 1];
const ALL: Steps[] = Array(10).fill([1, 1, 1]);
function lhsFiles(
  sites: { id: string; type?: string; steps?: Steps[]; level?: string | null }[],
  review = "4",
) {
  const keys = ["functional", "organized", "ready_to_integrate", "ongoing"];
  const reported = sites.filter((s) => s.steps);
  const year = { fiscal_year: "2025" };
  return {
    characteristics: Array.from({ length: 10 }, (_, i) => ({ id: String(i + 1) })),
    v_uhc_is: sites.map((s) => ({
      city_class: s.type ?? "Province",
      lgu_name: `SITE ${s.id}`,
      lgu_id: s.id,
    })),
    bhw_connect_area_map: [
      { uhc_is_lgu_type: "province", uhc_is_lgu_id: "128", provcode: "01028", citycode: "0102801" },
      { uhc_is_lgu_type: "province", uhc_is_lgu_id: "128", provcode: "09999", citycode: "0999901" },
      { uhc_is_lgu_type: "huc_icc", uhc_is_lgu_id: "77", provcode: "13801", citycode: "1380100" },
    ],
    v_count_status: reported.flatMap((s) =>
      Array.from({ length: 10 }, () => ({ ...year, lgu_id: s.id, review_status_id: review })),
    ),
    v_summary_status: reported.flatMap((s) =>
      s.steps!.map(([p, o, f], i) => ({
        ...year,
        province_hucc_icc_id: s.id,
        characteristic_id: String(i + 1),
        preparatory_achieved: String(p),
        organizational_achieved: String(o),
        functional_achieved: String(f),
      })),
    ),
    v_summary_status_result: reported.map((s) => ({
      ...year,
      province_hucc_icc_id: s.id,
      ...Object.fromEntries(keys.map((key) => [key, key === s.level ? "1" : "0"])),
    })),
  };
}

describe("LHS ML", () => {
  it("keeps the source's level, its silence and a missing form apart", () => {
    const skipped: Steps[] = [[1, 0, 1], ...ALL.slice(1)];
    const { systems, report } = prepareLhsMl(
      lhsFiles([
        { id: "128", steps: ALL, level: "functional" },
        { id: "77", type: "HUC", steps: skipped, level: null },
        { id: "133900", type: "HUC" },
        { id: "1538", steps: [[0, 0, 0], ...ALL.slice(1)], level: "ongoing" },
      ]),
      places,
    );
    expect(
      systems.map((s) => [s.geo_code, s.node_code ?? null, s.form_status, s.maturity_level]),
    ).toEqual([
      ["01028", null, "level", "functional"],
      ["1380100", "13801", "not_stated", null],
      ["13806", null, "no_form", null],
      [null, null, "level", "ongoing"],
    ]);
    expect(systems[3].boundary_note).toContain("divided");
    expect(report).toMatchObject({ registered: 4, level: 2, not_stated: 1, no_form: 1 });
  });
  it("refuses an unvalidated year, a level the steps do not support and an unknown place", () => {
    const one = [{ id: "128", steps: ALL, level: "functional" }];
    expect(() => prepareLhsMl(lhsFiles(one, "3"), places)).toThrow("not fully validated");
    expect(() =>
      prepareLhsMl(lhsFiles([{ id: "128", steps: ALL, level: "ongoing" }]), places),
    ).toThrow("disagree");
    expect(() =>
      prepareLhsMl(lhsFiles([{ id: "128", steps: ALL.slice(1), level: "functional" }]), places),
    ).toThrow();
    expect(() =>
      prepareLhsMl(lhsFiles([{ id: "5", steps: ALL, level: "functional" }]), places),
    ).toThrow("0 current places");
  });
});

const YEAR = "2024";
function hscFiles(values: Record<string, string> = {}) {
  const cards = [
    ["0128", "4"],
    ["133900", "5"],
    ["1538", "4"],
    ["012801", "6"],
  ];
  return {
    tbl_indicator_list: INDICATORS.map((i) => ({
      DataID: `00${i.no}`,
      Indicator_Title: `Title ${i.no}`,
    })),
    tbl_indicator_main: INDICATORS.map((i) => ({
      DataID: `00${i.no}`,
      Indicator_Profile_Year: YEAR,
      Indicator_Title: `00${i.no}`,
      Indicator_Status: "1",
      Internal_Benchmark_Checking: "1",
      Target_Value: i.target === null ? "NA" : String(i.target),
      DataSource: "1",
    })),
    tbl_indicator_accesslevel: INDICATORS.flatMap((i) =>
      i.levels.map((UserType) => ({ ProfileYear: YEAR, Indicator_ID: `00${i.no}`, UserType })),
    ),
    tbl_submitted_scorecard: cards.map(([DCF_Level_Value, DCF_Level_Code]) => ({
      ProfileYear: YEAR,
      DCF_Level_Value,
      DCF_Level_Code,
    })),
    ref_city_2025: [{ citycode_9: "012801", citycode: "0102801", status: "A" }],
    ref_province_2025: [
      { provcode_9: "0128", provcode: "01028", provname: "PROVINCE ONE", status: "A" },
      { provcode_9: "0128", provcode: "13801", provname: "CITY TWO (HUC)", status: "A" },
    ],
    tbl_indicator_main_data: Object.entries(values).map(([key, Indicator_Value]) => {
      const [code, no] = key.split(":");
      return {
        Indicator_Profile_Year: YEAR,
        province: code.slice(0, 4),
        city: code.length > 4 ? code : "\\N",
        Indicator_ID: `00${no}`,
        Indicator_Value,
      };
    }),
  };
}

describe("LGU HSC", () => {
  it("reads each state as itself and never caps a value", () => {
    expect(readResult("ND", "percent").result_status).toBe("not_reported");
    expect(readResult("\\N", "percent").result_status).toBe("not_reported");
    expect(readResult("NA", "percent").result_status).toBe("not_applicable");
    expect(readResult("0", "percent")).toEqual({ result_status: "reported", result_value: 0 });
    expect(readResult("438.5", "percent").result_value).toBe(438.5);
    expect(() => readResult("WITHHELD_X", "percent")).toThrow("known state");
    expect(() => readResult("50", "yes_no")).toThrow("yes or no");
  });
  it("puts each scorecard at its own place and fills what was not reported", () => {
    const { lgus, results } = prepareLguHsc(
      hscFiles({ "0128:659": "96", "012801:665": "100", "159908:659": "10" }),
      places,
    );
    expect(lgus.map((l) => [l.lgu_type, l.geo_code])).toEqual([
      ["province", "01028"],
      ["city", "13806"],
      ["province", "19087"],
      ["municipality", "0102801"],
    ]);
    const of = (code: string) => results.filter((r) => r.source_code === code);
    expect(of("0128").filter((r) => r.result_status === "reported")).toHaveLength(1);
    // 665 applies to provinces only, so a municipality's value for it is not kept.
    expect(of("012801").some((r) => r.indicator_no === 665)).toBe(false);
    // Fifteen indicators with a target apply to every type of LGU.
    for (const type of ["4", "5", "6"])
      expect(INDICATORS.filter((i) => i.target && i.levels.includes(type))).toHaveLength(15);
  });
  it("refuses a changed target, a changed level and an LGU without a scorecard", () => {
    const target = hscFiles();
    target.tbl_indicator_main[7].Target_Value = "90";
    expect(() => prepareLguHsc(target, places)).toThrow("target changed");
    const level = hscFiles();
    level.tbl_indicator_accesslevel.pop();
    expect(() => prepareLguHsc(level, places)).toThrow("levels changed");
    expect(() => prepareLguHsc(hscFiles({ "019999:659": "1" }), places)).toThrow(
      "without a scorecard",
    );
  });
});

/** [place code, year, payer, program, expense, items] per summary row; a plan per place code. */
type Line = [string, string, string, string, string, string];
function liphFiles(codes: string[], lines: Line[]) {
  const named = (key: string, rows: string[][]) =>
    rows.map(([id, name]) => ({ id, [key]: name }) as Record<string, string>);
  return {
    liph_list: codes.map((prov_huc_icc, i) => ({
      id: String(i + 1),
      prov_huc_icc,
      year: "2026-2027-2028",
    })),
    analytics_rollup: lines.map(([code, aop_year, payer, program, expense, total], i) => ({
      id: String(i + 1),
      list_id: String(codes.indexOf(code) + 1),
      prov_huc_icc: code,
      cycle: "2026-2027-2028",
      aop_year,
      fund_source_id: payer,
      program_id: program,
      expense_cat_id: expense,
      total,
      planned: "26150114000000000.00",
    })),
    ref_funding_source: named("funding_source", PAYERS),
    ref_expense_category: named("expense_category", EXPENSES),
    ref_programs: [
      ...named("program_name", PROGRAMS),
      { id: "13", program_name: "MOH-BARMM Program A" },
      { id: "14", program_name: "MOH-BARMM Program B" },
    ],
  };
}
const LIPH_LINES: Line[] = [
  ["01028", "2026", "1", "2", "3", "5"],
  ["01028", "2026", "7", "13", "3", "2"],
  ["01028", "2026", "7", "14", "1", "1"],
  ["01028", "2027", "1", "2", "3", "4"],
  ["13801", "2026", "3", "2", "3", "6"],
  ["07046", "2026", "1", "2", "3", "9"],
];
const LIPH_CODES = ["01028", "13801", "13806", "07046"];

describe("LIPH", () => {
  it("counts items per plan, in breakdowns that each add up to the total", () => {
    const { plans, report } = prepareLiph(liphFiles(LIPH_CODES, LIPH_LINES), places);
    expect(report).toEqual({
      plans: 3,
      with_items: 2,
      with_items_2026: 2,
      with_items_2027: 1,
      with_items_2028: 0,
      items: 18,
      items_left_out: 9,
    });
    expect(plans.map((p) => [p.source_code, p.geo_code, p.node_code, p.counts.length])).toEqual([
      ["01028", "01028", null, 11],
      ["13801", "1380100", "13801", 4],
      ["13806", "13806", null, 0],
    ]);
    const of = (breakdown: string) =>
      plans[0].counts.filter((c) => c.breakdown === breakdown && c.plan_year === 2026);
    for (const breakdown of ["all", "payer", "program", "expense"])
      expect(of(breakdown).reduce((sum, c) => sum + c.n_items, 0)).toBe(8);
    expect(of("program").find((c) => c.label === "MOH-BARMM programs")?.n_items).toBe(3);
    // The source's costs hold entry errors: no amount may leave the loader.
    expect(JSON.stringify(plans)).not.toContain("26150114");
  });
  it("refuses a changed name, an unknown place, a stray row and a bad count", () => {
    const renamed = liphFiles(LIPH_CODES, LIPH_LINES);
    renamed.ref_funding_source[6].funding_source = "FUNDED";
    expect(() => prepareLiph(renamed, places)).toThrow("changed in the source");
    const program = liphFiles(LIPH_CODES, LIPH_LINES);
    program.ref_programs.push({ id: "33", program_name: "New program" });
    expect(() => prepareLiph(program, places)).toThrow("Unknown program 33");
    expect(() => prepareLiph(liphFiles(["05999"], []), places)).toThrow("check place 05999");
    expect(() => prepareLiph(liphFiles(["01028", "01028"], []), places)).toThrow("repeated");
    const stray = liphFiles(LIPH_CODES, LIPH_LINES);
    stray.analytics_rollup[0].list_id = "2";
    expect(() => prepareLiph(stray, places)).toThrow("does not belong");
    for (const line of [
      ["01028", "2029", "1", "2", "3", "5"],
      ["01028", "2026", "1", "2", "3", "0"],
    ] as Line[])
      expect(() => prepareLiph(liphFiles(LIPH_CODES, [line]), places)).toThrow("year or count");
    expect(() =>
      prepareLiph(liphFiles(LIPH_CODES, [["01028", "2026", "8", "2", "3", "5"]]), places),
    ).toThrow("unknown payer");
  });
});

it("refuses a file that is not the audited one", () => {
  const folder = new URL("../supabase", import.meta.url).pathname.replace(/^\/([A-Z]:)/, "$1");
  expect(() => readContractFiles(folder, { nothing: "0" })).toThrow();
  expect(parseTable(Buffer.from('\uFEFF"a","b"\n"1","x, y"\n'))).toEqual([{ a: "1", b: "x, y" }]);
});

const database = process.env.BHW_TEST_DATABASE_URL;
it.skipIf(!database)(
  "keeps nothing until applied, then serves the counts to the public role",
  async () => {
    const db = new pg.Client({ connectionString: database });
    await db.connect();
    const schema = `card_loader_test_${process.pid}`;
    const local = (sql: string) => sql.replaceAll("public.", `${schema}.`);
    const client = { query: (sql: string, params?: unknown[]) => db.query(local(sql), params) };
    try {
      await db.query(`create schema ${schema}`);
      await client.query(`create type public.geo_level_enum as enum ('national','region','province','citymun','barangay');
      create table public.dim_geo(geo_code text primary key, geo_level public.geo_level_enum, geo_name text, parent_code text, region_code text);
      create table public.dim_dataset(dataset_id bigint generated always as identity primary key, slug text unique, name text, source_name text, license text, methodology_md text, geo_join_level public.geo_level_enum, as_of_date date, version text, status text);
      create table public.dataset_registry(registry_id bigint generated always as identity primary key, table_name text unique, title text, summary text, grain text, dataset_slug text, exposure text, source_kind text, status text, notes_md text, doc_path text);
      create table public.dataset_column(registry_id bigint, column_name text, ordinal int, data_type text, allowed_values text[], meaning text, unit text, role text, is_join_key boolean, joins_to text, is_queryable boolean, status text, unique(registry_id, column_name))`);
      for (const g of GEO)
        await client.query("insert into public.dim_geo values ($1,$2,$3,$4,$5)", [
          g.geo_code,
          g.geo_level,
          g.geo_name,
          g.parent_code,
          g.region_code,
        ]);
      await client.query(
        readFileSync(
          new URL("../supabase/migrations/20261220090000_lhs_ml_and_lgu_hsc.sql", import.meta.url),
          "utf8",
        ),
      );
      await client.query(
        readFileSync(
          new URL("../supabase/migrations/20261220150000_liph.sql", import.meta.url),
          "utf8",
        ),
      );
      const hsc = hscFiles({ "0128:659": "96", "012801:659": "20", "012801:656": "100" });
      const lhs = lhsFiles([{ id: "128", steps: ALL, level: "functional" }, { id: "1538" }]);
      const releases = async () =>
        (await client.query("select slug from public.dim_dataset order by 1")).rows.map(
          (r) => r.slug,
        );
      await loadLguHsc(client, hsc);
      expect(await releases()).toEqual([]);
      await loadLguHsc(client, hsc, { apply: true });
      await loadLhsMl(client, lhs, { apply: true });
      await loadLiph(client, liphFiles(LIPH_CODES, LIPH_LINES), { apply: true });
      expect(await releases()).toEqual(["lgu-hsc-2024", "lhs-ml-2025", "liph-2026-2028"]);
      await expect(loadLhsMl(client, lhs, { apply: true })).rejects.toThrow("already registered");
      await expect(
        loadRelease(client, {
          release: { slug: "other" },
          prepare: () => ({ report: {} }),
          insert: () => Promise.reject(new Error("stopped")),
          apply: true,
        }),
      ).rejects.toThrow("stopped");
      expect(await releases()).toHaveLength(3);
      // Each table is described for the assistant, column by column.
      const undescribed = await client.query(
        `select c.table_name, c.column_name from information_schema.columns c
       join information_schema.tables t using (table_schema, table_name)
       where c.table_schema = $1 and t.table_type = 'BASE TABLE' and c.table_name ~ '^(lhsml|hsc|liph)_'
         and not exists (select 1 from public.dataset_registry r join public.dataset_column d using (registry_id)
           where r.table_name = c.table_name and d.column_name = c.column_name)`,
        [schema],
      );
      expect(undescribed.rows).toEqual([]);

      await db.query(
        `grant usage on schema ${schema} to anon; grant select on ${schema}.dim_geo to anon`,
      );
      await db.query("set role anon");
      const town = await client.query(
        "select * from public.hsc_lgu_summary where geo_code = '0102801'",
      );
      expect(town.rows[0]).toMatchObject({ n_met: 1, n_rated: 2, n_not_reported: 13 });
      const fic = await client.query(
        "select scope_code, n_lgus, n_met from public.hsc_indicator_summary where indicator_no = 659 and lgu_type = 'municipality' order by 1",
      );
      expect(fic.rows).toEqual([
        { scope_code: "01028", n_lgus: 1, n_met: 0 },
        { scope_code: "13", n_lgus: 1, n_met: 0 },
        { scope_code: "PH", n_lgus: 1, n_met: 0 },
      ]);
      const steps = await client.query(
        "select scope_code, n_systems, n_functional from public.lhsml_characteristic_summary where characteristic_no = 1 order by 1",
      );
      expect(steps.rows).toEqual([
        { scope_code: "13", n_systems: 1, n_functional: 1 },
        { scope_code: "PH", n_systems: 1, n_functional: 1 },
      ]);
      const items = await client.query(
        "select scope_code, label, n_items, n_plans from public.liph_area_summary where plan_year = 2026 and breakdown in ('all','payer') order by scope_code, category_no",
      );
      const both = [
        { label: "All items", n_items: 14, n_plans: 2 },
        { label: "Province or independent city", n_items: 5, n_plans: 1 },
        { label: "DOH Central Office", n_items: 6, n_plans: 1 },
        { label: "No funding source yet", n_items: 3, n_plans: 1 },
      ];
      expect(items.rows).toEqual(
        ["13", "PH"].flatMap((scope_code) => both.map((row) => ({ scope_code, ...row }))),
      );
      for (const sql of [
        "truncate public.liph_item_count",
        "insert into public.hsc_result (lgu_id) values (1)",
        "truncate public.lhsml_system",
        "delete from public.hsc_lgu",
      ])
        await expect(client.query(sql)).rejects.toThrow("permission denied");
    } finally {
      await db.query("reset role");
      await db.query(`drop schema if exists ${schema} cascade`);
      await db.end();
    }
  },
);
