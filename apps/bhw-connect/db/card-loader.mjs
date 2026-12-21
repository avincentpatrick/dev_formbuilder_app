/** Shared by the card-standard loaders (docs/CARD_STANDARD.md). Server operator only. */
import { createHash } from "node:crypto";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import { parse } from "csv-parse/sync";
import pg from "pg";

export function requireThat(condition, message) {
  if (!condition) throw new Error(message);
}

/** Reads each named file, refusing one whose bytes are not the audited ones. */
export function readContractFiles(folder, files) {
  return Object.fromEntries(
    Object.entries(files).map(([name, sha256]) => {
      const bytes = readFileSync(join(folder, `${name}.csv`));
      requireThat(
        createHash("sha256").update(bytes).digest("hex") === sha256,
        `${name}.csv is not the audited file: stop and review the source`,
      );
      return [name, parseTable(bytes)];
    }),
  );
}
export const parseTable = (bytes) =>
  parse(bytes, { columns: true, bom: true, skip_empty_lines: true, relax_quotes: true });

/** Places by code, with the province-level area that is the same city where one exists. */
export function placeIndex(rows) {
  const byCode = new Map(rows.map((row) => [row.geo_code, row]));
  const children = new Map();
  for (const row of rows)
    if (row.geo_level === "citymun")
      children.set(row.parent_code, [...(children.get(row.parent_code) ?? []), row.geo_code]);
  return {
    get: (code) => byCode.get(code),
    /** The one city a province-level area consists of, or undefined when it holds several places. */
    onlyCity: (code) => (children.get(code)?.length === 1 ? children.get(code)[0] : undefined),
    place(code) {
      const row = byCode.get(code);
      requireThat(
        row && ["province", "citymun"].includes(row.geo_level),
        `No current place for code ${code}`,
      );
      const parent = row.geo_level === "citymun" ? row.parent_code : null;
      return {
        geo_code: code,
        region_code: row.region_code,
        province_code: parent,
        node_code: parent && children.get(parent).length === 1 ? parent : null,
      };
    },
  };
}

async function insertRows(client, table, columns, rows, returning) {
  const out = [];
  for (let i = 0; i < rows.length; i += 1000) {
    const part = rows.slice(i, i + 1000);
    const params = [];
    const values = part.map(
      (row) => `(${columns.map((c) => `$${params.push(row[c] ?? null)}`).join(",")})`,
    );
    const result = await client.query(
      `INSERT INTO public.${table} (${columns.join(",")}) VALUES ${values.join(",")}${returning ? ` RETURNING ${returning}` : ""}`,
      params,
    );
    out.push(...result.rows);
  }
  return out;
}

/**
 * Registers a release and its rows in one transaction, or nothing. Rolls back unless `apply`.
 * A release already registered is never changed.
 */
export async function loadRelease(client, { release, prepare, insert, apply = false }) {
  await client.query("BEGIN");
  try {
    await client.query("SET LOCAL lock_timeout = '10s'");
    await client.query("SET LOCAL statement_timeout = '120s'");
    const prior = await client.query("SELECT 1 FROM public.dim_dataset WHERE slug = $1", [
      release.slug,
    ]);
    requireThat(
      prior.rows.length === 0,
      "This release is already registered; do not overwrite a release",
    );
    const places = await client.query(
      "SELECT geo_code, geo_level, geo_name, parent_code, region_code FROM public.dim_geo WHERE geo_level <> 'barangay'",
    );
    const { report, ...rows } = prepare(placeIndex(places.rows));
    const [{ dataset_id }] = await insertRows(
      client,
      "dim_dataset",
      [
        "slug",
        "name",
        "source_name",
        "license",
        "methodology_md",
        "geo_join_level",
        "as_of_date",
        "version",
        "status",
      ],
      [{ ...release, version: "1", status: "published" }],
      "dataset_id",
    );
    await insert((...args) => insertRows(client, ...args), dataset_id, rows);
    await client.query(apply ? "COMMIT" : "ROLLBACK");
    return { applied: apply, ...report };
  } catch (error) {
    await client.query("ROLLBACK");
    throw error;
  }
}

/** `BHW_LOAD_DATABASE_URL` stays in the operator's shell; nothing is written without --apply. */
export async function runLoader(load) {
  const [folder] = process.argv.slice(2).filter((arg) => !arg.startsWith("--"));
  requireThat(
    process.env.BHW_LOAD_DATABASE_URL && folder,
    "Set BHW_LOAD_DATABASE_URL privately and give the folder of CSV files; add --apply to keep the result",
  );
  const client = new pg.Client({ connectionString: process.env.BHW_LOAD_DATABASE_URL });
  try {
    await client.connect();
    console.log(await load(client, folder, { apply: process.argv.includes("--apply") }));
  } finally {
    await client.end();
  }
}
