import Link from "next/link";
import { notFound } from "next/navigation";
import { MorbidityAnalytics } from "@/components/health-services/morbidity-analytics";
import { getGeoByCode } from "@/lib/db/geo";
import {
  getFhsisDefinitions,
  getFhsisBreakdowns,
  fhsisAreaHref,
  fhsisBreakdownLabel,
} from "@/lib/db/fhsis";
import { fhsisAnalyticsOn } from "@/lib/health-services/analytics-switch";
import { fhsisAgePyramid } from "@/lib/health-services/depth-charts";

const BREAKDOWN_ORDER = [
  "male",
  "female",
  ...[
    "0-6d",
    "7-28d",
    "29d-11m",
    "1-4",
    "5-9",
    "10-14",
    "15-19",
    "20-24",
    "25-29",
    "30-34",
    "35-39",
    "40-44",
    "45-49",
    "50-54",
    "55-59",
    "60plus",
  ].flatMap((age) => ["male", "female", "total"].map((sex) => `age:${age}:${sex}`)),
];

export const dynamic = "force-dynamic";
export const metadata = { title: "Morbidity age and sex · FHSIS 2025" };

export default async function MorbidityBreakdowns({
  params,
}: {
  params: Promise<{ indicator: string; geoCode: string }>;
}) {
  const { indicator, geoCode } = await params;
  if (!/^morb_\d{2}_\d{3}$/.test(indicator) || !/^(PH|\d{2,7})$/.test(geoCode)) notFound();
  const [geo, definitions] = await Promise.all([getGeoByCode(geoCode), getFhsisDefinitions()]);
  if (!geo || geo.geoLevel === "barangay") notFound();
  if (!definitions) return <p role="status">Morbidity data is temporarily unavailable.</p>;
  const definition = definitions.find(
    (d) => d.indicator_key === indicator && d.program_area === "morbidity",
  );
  if (!definition) notFound();
  const sourceRows = await getFhsisBreakdowns(geoCode, geo.geoLevel, indicator);
  const rows =
    sourceRows?.toSorted(
      (a, b) => BREAKDOWN_ORDER.indexOf(a.breakdown) - BREAKDOWN_ORDER.indexOf(b.breakdown),
    ) ?? null;
  // A city or municipality has no pyramid, so its page stays as it is (FHSIS_2025_PLAN.md, Decision 4).
  const pyramid = fhsisAnalyticsOn() && rows ? fhsisAgePyramid(geo, rows) : null;
  if (rows && pyramid)
    return <MorbidityAnalytics geo={geo} definition={definition} groups={rows} pyramid={pyramid} />;
  return (
    <div className="flex flex-col gap-6">
      <Link href={fhsisAreaHref(geo.geoLevel, geoCode)} className="underline">
        Back to health services
      </Link>
      <h1 className="text-2xl font-semibold break-words">{definition.label}</h1>
      <p>{geo.geoName} · January–December 2025 · FHSIS partial release</p>
      <p className="text-sm text-muted">
        These are cumulative case reports, not unique patients. Region XII’s May report is missing.
        The source counts blank submitted cells as zero, so zero does not establish complete
        reporting. All-age totals and age groups are different views of the same cases; do not add
        them together. Overlapping ICD categories must not be added as distinct cases.
      </p>
      <p className="text-sm text-muted">
        Age and sex figures are counts only; the source supplies no matching population
        denominators.
      </p>
      {rows === null ? (
        <p role="status">Breakdown data is temporarily unavailable.</p>
      ) : rows.length === 0 ? (
        <p>No separate morbidity breakdown was published for this area.</p>
      ) : (
        <div
          className="overflow-x-auto"
          role="region"
          aria-label="Morbidity breakdowns"
          tabIndex={0}
        >
          <table className="w-full text-left text-sm">
            <caption className="sr-only">Age and sex case counts for {geo.geoName}</caption>
            <thead>
              <tr>
                <th scope="col" className="p-3">
                  Age / sex
                </th>
                <th scope="col" className="p-3">
                  Reported cases
                </th>
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.breakdown} className="border-t border-border">
                  <th scope="row" className="p-3 font-medium">
                    {["male", "female"].includes(r.breakdown)
                      ? `All ages, ${r.breakdown}`
                      : fhsisBreakdownLabel(r.breakdown)}
                  </th>
                  <td className="p-3">
                    {r.numerator === null ? "Not reported" : r.numerator.toLocaleString("en-PH")}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      <details className="text-sm text-muted">
        <summary className="cursor-pointer">Definition and source</summary>
        <p className="mt-2">{definition.numerator_def}</p>
        <p className="break-words">
          {definition.source_workbook}; provincial companion workbook for province/HUC rows.
        </p>
      </details>
    </div>
  );
}
