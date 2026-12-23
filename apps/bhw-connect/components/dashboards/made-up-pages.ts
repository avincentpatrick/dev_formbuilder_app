/** Made-up readings for the pages `pages-golden.test.tsx` freezes. No figure here comes from a real source. */
import type { DistrictDetail, DistrictIndexRow } from "@/lib/db/districts";
import type { FhsisBreakdown, IndicatorDefinition } from "@/lib/db/fhsis";
import { toFhsisIndicator } from "@/lib/db/fhsis";
import type { GeoOption } from "@/lib/db/geo";
import { toNhfrCounts, type NhfrTypeCount } from "@/lib/db/nhfr";
import { toUucPhcCounts } from "@/lib/db/uuc-phc";
import { toUucBhwCoverage, type Row as CoverageRow } from "@/lib/db/uuc-phc-bhw-coverage";
import type { UucListChange, UucValueChange } from "@/lib/db/uuc-phc-changes";
import { toUucPhcCriteria } from "@/lib/db/uuc-phc-criteria";
import { toIndicatorDist, UUC_PHC_INDICATORS } from "@/lib/db/uuc-phc-indicator-dist";
import { toBarangayDetail } from "@/lib/db/uuc-phc-indicators";
import { toQualityTotals, type UucPhcBenchmarkGap } from "@/lib/db/uuc-phc-quality";
import type { CatalogDataset, CatalogIndicator } from "@/lib/catalog/types";
import type { ExplorationInput } from "@/lib/facilities/exploration";
import type { GeoLevel } from "@/lib/filters/schema";

export const PLACES: Record<string, GeoOption> = Object.fromEntries(
  (
    [
      ["PH", "national", "Philippines"],
      ["01", "region", "Region A & B"],
      ["01028", "province", "Province <C>"],
      ["0102801", "citymun", "Town D"],
    ] as const
  ).map(([geoCode, geoLevel, geoName]) => [
    geoCode,
    { geoCode, geoLevel, geoName, incomeClass: null },
  ]),
);
const CHILD: Partial<Record<GeoLevel, GeoLevel>> = {
  national: "region",
  region: "province",
  province: "citymun",
};
/** The children of an area: an ordinary one, one with a real zero, one that is only part-known, one odd. */
const children = (level: GeoLevel) => {
  const geo_level = CHILD[level];
  return geo_level
    ? (["Area One", "Area Two & Co", "Area <Three>", "Area Four"] as const).map((geoName, i) => ({
        geoName,
        geo_code: `0${i + 1}`,
        geo_level,
      }))
    : [];
};
const named = <T, U extends { geoName: string }>(rows: U[], map: (row: U, i: number) => T) =>
  rows.map((row, i) => ({ ...map(row, i), geoName: row.geoName }));

/* ------------------------------------------------------------------------------ UUC for PHC */

export const uucCounts = (geo_code: string, geo_level: GeoLevel, slug: string) =>
  toUucPhcCounts({
    geo_code,
    geo_level,
    n_listed: slug.endsWith("2025") ? 110 : 120,
    n_barangays: 1000,
  });
export const uucChildren = (level: GeoLevel) =>
  named(children(level), (row, i) =>
    toUucPhcCounts({ ...row, n_listed: [20, 100, 0, 0][i], n_barangays: [400, 500, 100, 0][i] }),
  );
export const uucBarangays = () => [
  { geoCode: "0102801001", geoName: "Barangay One", listed: true },
  { geoCode: "0102801002", geoName: "Barangay Two", listed: false },
];
export const uucBarangayDetails = () => [
  toBarangayDetail(
    {
      geo_code: "0102801001",
      physical_factor: 40,
      ip_pop: 12,
      armed_conf: 0,
      idp: null,
      four_ps: 30,
      elcac_brgy: false,
      imr: 10,
      ufmr: 12,
      fic: 100,
      abr: 5,
      pre_natal: 60,
      sba: null,
      water: 0,
      imr_prov_ref: 8,
      ufmr_prov_ref: 14,
      fic_prov_ref: 80,
      abr_prov_ref: 6,
      pre_natal_prov_ref: 70,
      sba_prov_ref: 90,
      water_prov_ref: 85,
      capped_indicators: ["fic"],
    },
    "Barangay One",
  ),
];

const criteria = (
  geo_code: string,
  geo_level: GeoLevel,
  [n, ip, conflict, fourPs, health, ok]: number[],
) =>
  toUucPhcCriteria({
    geo_code,
    geo_level,
    n_listed: n,
    n_route_ip: ip,
    n_route_conflict: conflict,
    n_route_four_ps: fourPs,
    n_route_health: health,
    n_health_evaluable: ok,
  });
export const uucCriteria = (code: string, level: GeoLevel) =>
  criteria(code, level, [120, 60, 24, 30, 50, 100]);
export const uucCriteriaChildren = (level: GeoLevel) =>
  named(children(level), (row, i) =>
    criteria(
      row.geo_code,
      row.geo_level,
      [
        [20, 10, 4, 5, 10, 20],
        [100, 50, 20, 25, 40, 80],
        [0, 0, 0, 0, 0, 0],
        [6, 6, 0, 1, 0, 0],
      ][i],
    ),
  );

const coverage = (geo_code: string, geo_level: GeoLevel, change: Partial<CoverageRow> = {}) =>
  toUucBhwCoverage({
    geo_code,
    geo_level,
    n_barangays_listed: 120,
    n_barangays_other: 880,
    n_listed_with_data: 118,
    n_other_with_data: 870,
    n_listed_no_bhw: 2,
    n_other_no_bhw: 5,
    listed_n_bhw: 600,
    other_n_bhw: 5000,
    listed_households: 12000,
    other_households: 180000,
    listed_registered_universe: 600,
    other_registered_universe: 5000,
    listed_n_profiled: 580,
    other_n_profiled: 4900,
    unallocated_n_bhw: 3,
    unallocated_households: 900,
    listed_is_suppressed: false,
    other_is_suppressed: false,
    ...change,
  });
export const uucCoverage = (code: string, level: GeoLevel) => coverage(code, level);
/** The four things a comparison can be: made, reversed, not possible because none is listed, withheld. */
export const uucCoverageChildren = (level: GeoLevel) =>
  named(children(level), (row, i) =>
    coverage(
      row.geo_code,
      row.geo_level,
      [
        {},
        { listed_households: 36000 },
        { n_barangays_listed: 0, listed_n_bhw: 0, listed_households: 0 },
        {
          n_barangays_listed: 2,
          listed_is_suppressed: true,
          listed_n_bhw: null,
          listed_households: null,
          listed_registered_universe: null,
          listed_n_profiled: null,
        },
      ][i],
    ),
  );

export const uucDists = (geo_code: string, geo_level: GeoLevel) =>
  UUC_PHC_INDICATORS.map((meta, i) =>
    toIndicatorDist({
      geo_code,
      geo_level,
      indicator: meta.key,
      value_max: meta.max,
      n_listed: 120,
      bin_counts: [0, 5, 10, 15, 20, 10, 5, 5, 10, 38],
      bin_capped: [0, 0, 0, 0, 0, 0, 0, 0, 0, meta.group === "health" ? 12 : 0],
      n_missing: 2,
      provincial_ref: meta.group === "health" && geo_level === "province" ? meta.max / 2 + i : null,
      n_comparable: meta.group === "health" ? 100 : 0,
      n_worse: meta.group === "health" ? 40 : 0,
    })!,
  );

export const uucQuality = () =>
  toQualityTotals({
    n_listed: 120,
    n_barangays_capped: 30,
    n_values_capped: 45,
    n_barangays_multi_capped: 9,
    n_score_disagreement: 7,
    n_score_understated: 6,
    n_no_route_if_recomputed: 2,
    n_no_route_as_recorded: 0,
  });
export const uucGaps = (): UucPhcBenchmarkGap[] => [
  {
    provinceCode: "01028",
    provinceName: "Province <C>",
    nListedProvince: 20,
    nAffected: 20,
    kind: "every benchmark is 1",
    witnessValue: 1,
    finding: "criterion_d",
  },
  {
    provinceCode: "01029",
    provinceName: "Province E",
    nListedProvince: 12,
    nAffected: 11,
    kind: "benchmark above 100",
    witnessValue: 102.5,
    finding: "fic_only",
  },
];

const spot = (code: string, barangayName: string, region: string) => ({
  geoCode: code,
  barangayName,
  citymunName: `Town of ${region}`,
  provinceCode: `${region}028`,
  provinceName: `Province ${region}`,
  regionCode: region,
  regionName: `Region ${region}`,
});
/** One region gains, one loses, one does both evenly. */
export const uucListChanges = (): UucListChange[] =>
  (
    [
      ["added", "0102801001", "Joined One", "01"],
      ["added", "0102801002", "Joined <Two>", "01"],
      ["removed", "0202801001", "Left One", "02"],
      ["added", "0302801001", "Joined Three", "03"],
      ["removed", "0302801002", "Left Two", "03"],
    ] as const
  ).map(([change, code, name, region]) => ({
    change,
    citymunCode: code.slice(0, 7),
    ...spot(code, name, region),
  }));
export const uucValueChanges = (): UucValueChange[] => [
  { ...spot("0102801003", "Stayed One", "01"), changedIndicators: ["fic", "water"] },
  { ...spot("0202801003", "Stayed Two", "02"), changedIndicators: ["fic", "health_indicators"] },
];

/* ------------------------------------------------------------------------------ morbidity */

export const MORBIDITY_KEY = "morb_01_001";
export const morbidityDefinitions: IndicatorDefinition[] = [
  {
    indicator_key: MORBIDITY_KEY,
    program_area: "morbidity",
    label: "Made-up illness & fever",
    unit: "per 100,000 population",
    numerator_def: "Made-up cases",
    denominator_def: "Made-up population",
    source_workbook: "made-up.xlsx",
    uuc_criterion_d: false,
  },
];
/** Every age band by sex, out of order, with one the source left out and one real zero. */
export const morbidityBreakdowns = (geo_code: string, geo_level: GeoLevel): FhsisBreakdown[] =>
  ["age:60plus:female", "male", "female", "age:0-6d:male", "age:0-6d:female", "age:1-4:total"].map(
    (breakdown, i) => ({
      ...toFhsisIndicator(morbidityDefinitions[0], {
        id: i,
        dataset_id: 1,
        geo_code,
        geo_level,
        indicator_key: MORBIDITY_KEY,
        breakdown,
        numerator: [1234, 900, 1100, 0, null, 77][i],
        denominator: null,
        numerator_exact: null,
        denominator_exact: null,
        rate_pct: null,
        over_100: false,
        source_psgc: null,
        source_area_name: null,
      }),
      breakdown,
    }),
  );

/* ------------------------------------------------------------- data quality, districts, facilities */

export const completeness = () => [
  { fieldName: "bloodtype", nMissing: 12345, pctMissing: 45.6 },
  { fieldName: "birthdate", nMissing: 1, pctMissing: 0.004 },
  { fieldName: "a_field_without_a_label", nMissing: null, pctMissing: null },
  { fieldName: "sex", nMissing: 0, pctMissing: 0 },
];
export const activeDataset = () => ({
  datasetId: 1,
  slug: "bhw-2025",
  name: "Made-up profiles",
  sourceName: "Made-up publisher",
  license: null,
  asOfDate: "2025-12-31",
  lastUpdatedAt: "2026-10-01T00:00:00Z",
});

export const districts = (): DistrictIndexRow[] =>
  (["all_exact", "has_overrides", "has_unresolved", "resolved", "no_members"] as const).map(
    (matchQuality, i) => ({
      districtCode: `D-0${i + 1}`,
      districtName: `District ${i + 1} & Co`,
      ordinal: i === 2 ? null : i + 1,
      isLone: i === 2,
      regionCode: i === 4 ? null : `0${1 + (i % 2)}`,
      regionName: i === 4 ? null : `Region ${1 + (i % 2)}`,
      memberCount: 4 - i,
      bhwTotal: [900, 1200, 300, 0, 0][i],
      population: i === 3 ? null : 100000 * (i + 1),
      matchQuality,
    }),
  );
export const districtDetail = (): DistrictDetail => {
  const member = {
    id: 1,
    geoCode: "0102801",
    geoName: "Town D",
    geoLevel: "citymun" as const,
    matchMethod: "exact",
    sourceKind: "law",
    sourceRef: "Made-up Act 1",
    retrievedAt: "2026-01-02T00:00:00Z",
    status: "accepted",
    reviewedAt: null,
    reviewedBy: null,
    reviewNote: null,
    supersededBy: null,
  };
  return {
    districtCode: "D-01",
    districtName: "District 1 & Co",
    congressNo: 20,
    ordinal: 1,
    isLone: false,
    regionCode: "01",
    regionName: "Region A & B",
    psaPopulation: 100000,
    representative: null,
    members: [member],
    correctionHistory: [{ ...member, id: 2, geoName: "Town E", supersededBy: 1 }],
    gapMembers: [{ geoCode: "0102802", geoName: "Town F", geoLevel: "citymun" }],
  };
};
export const districtFigures = () => ({
  districtCode: "D-01",
  nTotal: 900,
  nAccredited: 450,
  pctAccredited: 50,
  avgActiveYears: 7.5,
  anyHonorariumPct: 88.8,
});

const nhfr = (geo_code: string, geo_level: GeoLevel, n: number, covered: number, all: number) =>
  toNhfrCounts({
    geo_code,
    geo_level,
    n_facilities: n,
    n_government: Math.ceil(n * 0.75),
    n_private: Math.floor(n * 0.25),
    n_barangay_health_station: Math.floor(n / 2),
    n_rural_health_unit: Math.floor(n / 10),
    n_hospital: Math.floor(n / 20),
    n_birthing_home: 0,
    total_bed_capacity: n * 3,
    n_barangays_with_facility: covered,
    n_barangays: all,
  });
export const nhfrCounts = (code: string, level: GeoLevel) =>
  level === "citymun" ? nhfr(code, level, 3, 2, 3) : nhfr(code, level, 400, 300, 1000);
export const nhfrChildren = (level: GeoLevel) =>
  named(children(level), (row, i) =>
    nhfr(
      row.geo_code,
      row.geo_level,
      [300, 100, 0, 0][i],
      [200, 100, 0, 0][i],
      [400, 500, 100, 0][i],
    ),
  );
export const nhfrTypes = (level: GeoLevel): NhfrTypeCount[] =>
  level === "citymun"
    ? [{ facilityType: "Clinic", nFacilities: 3, nGovernment: 2, nPrivate: 1 }]
    : [
        {
          facilityType: "Barangay Health Station",
          nFacilities: 300,
          nGovernment: 300,
          nPrivate: 0,
        },
        { facilityType: "Hospital & Annex", nFacilities: 100, nGovernment: 0, nPrivate: 100 },
      ];
export const nhfrExploration = (): ExplorationInput => ({
  code: "0102801",
  name: "Town D",
  expected: 3,
  expectedBarangays: 3,
  facilities: (["1", "1", "2"] as const).map((barangay, i) => ({
    facilityCode: `F${i}`,
    facilityName: `Facility ${i} & Co`,
    facilityType: "Clinic",
    ownershipMajor: i === 2 ? "Private" : "Government",
    ownershipSub: null,
    barangayName: `Barangay ${barangay}`,
    barangayGeoCode: barangay,
    bedCapacity: i,
    licensingStatus: i ? null : "With License",
  })),
  barangays: ["1", "2", "3"].map((geoCode) => ({ geoCode, geoName: `Barangay ${geoCode}` })),
  centroids: [["1", [120, 14]]],
  outlineUrl: null,
});

/* -------------------------------------------------------------------- the BHW card's own pages */

const indicator = (
  id: string,
  label: string,
  unit: string,
  values: CatalogIndicator["values"],
): CatalogIndicator => ({
  id,
  label,
  unit,
  sourceSlug: "bhw-2025",
  state: values.length ? "available" : "unavailable",
  reason: values.length ? null : "Not published for this place.",
  values,
  reportedAreaRecords: 1,
});
export const bhwDataset = (): CatalogDataset => {
  const indicators = [
    indicator("bhw.total", "BHW headcount", "people", [{ value: 1200 }]),
    indicator("bhw.validated-profiles", "Validated profiles", "people", [{ value: 1000 }]),
    indicator("bhw.profile-accreditation", "Accredited", "%", [
      { value: 62.5, numerator: 625, denominator: 1000, ciLow: 59.4, ciHigh: 65.5 },
    ]),
    indicator("bhw.workload.p25", "Workload, 25th percentile", "households", [{ value: 20 }]),
    indicator("bhw.workload.median", "Workload, median", "households", [{ value: 40 }]),
    indicator("bhw.workload.p75", "Workload, 75th percentile", "households", [{ value: 80 }]),
    indicator("bhw.demographics.education", "Education", "people", [
      { value: 700, label: "College & above" },
      { value: 0, label: "None" },
    ]),
    indicator("bhw.demographics.bloodtype", "Blood type", "people", []),
  ];
  return {
    id: "bhw",
    title: "BHW",
    category: "Health workforce",
    state: "partial",
    indicators,
    availableIndicators: 7,
    totalIndicators: 8,
    supportedLevels: ["national", "region"],
    detailHref: "/bhw",
    sources: [
      {
        slug: "bhw-2025",
        name: "Made-up profiles",
        sourceName: "Made-up publisher",
        license: "Made-up licence",
        asOfDate: "2025-12-31",
        lastUpdatedAt: "2026-10-01T00:00:00Z",
      },
    ],
  };
};
