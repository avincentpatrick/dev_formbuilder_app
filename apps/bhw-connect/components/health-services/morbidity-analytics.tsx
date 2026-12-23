import Link from "next/link";
import { FigureFiles } from "@/components/dashboards/figure-files";
import { PresentButton } from "@/components/present/present-button";
import { PresentationProvider } from "@/components/present/presentation-context";
import { PresentationSlide } from "@/components/present/presentation-slide";
import {
  FHSIS_BRAND_LABEL,
  FHSIS_RELEASE_LABEL,
  fhsisAreaHref,
  fhsisPeriodLabel,
  type FhsisBreakdown,
  type IndicatorDefinition,
} from "@/lib/db/fhsis";
import type { GeoOption } from "@/lib/db/geo";
import { morbidityGroups, type fhsisAgePyramid } from "@/lib/health-services/depth-charts";
import { AboutLink } from "./about-link";
import { DrawnChart } from "./drawn-chart";
import { Table, cellOf, count } from "./page-parts";

const ABOUT = "about-cases";

/**
 * A disease's cases by age and sex as a chart, behind BHW_ANALYTICS_FHSIS. The page it takes the place of
 * is still in `page.tsx`, and still the page of a city or municipality. Its sentences are all here.
 */
export function MorbidityAnalytics({
  geo,
  definition,
  groups,
  pyramid,
}: {
  geo: GeoOption;
  definition: IndicatorDefinition;
  groups: FhsisBreakdown[];
  pyramid: NonNullable<ReturnType<typeof fhsisAgePyramid>>;
}) {
  const rows = morbidityGroups(groups);
  const ages = [...new Set(rows.map((row) => row.age))];
  const cases = (age: string, sex: string) => {
    const row = rows.find((r) => r.age === age && r.sex === sex);
    return row ? count(row.cases) : "In the area’s own table";
  };
  const title = `${definition.label}: cases by age and sex`;
  return (
    <PresentationProvider
      meta={{
        pageLabel: "Health services dashboard",
        areaName: geo.geoName,
        filterChips: [definition.label],
        captionLine: FHSIS_RELEASE_LABEL,
        brandLabel: FHSIS_BRAND_LABEL,
      }}
    >
      <div className="flex flex-col gap-6" data-testid="morbidity-analytics">
        <Link href={fhsisAreaHref(geo.geoLevel, geo.geoCode)} className="underline">
          Back to health services
        </Link>
        <h1 className="text-2xl font-semibold break-words">{definition.label}</h1>
        <p>{geo.geoName} · January–December 2025 · FHSIS partial release</p>
        <div>
          <PresentButton variant="secondary" />
        </div>
        <PresentationSlide id="ages" title={title}>
          <section aria-labelledby="ages-heading">
            <div className="flex items-center">
              <h2 id="ages-heading" className="text-xl font-semibold">
                Reported cases by age and sex
              </h2>
              <AboutLink to={ABOUT} about="case reports" />
            </div>
            <DrawnChart chart={pyramid.chart} />
            <FigureFiles
              figure={{
                figure: "fhsis-ages",
                geoLevel: geo.geoLevel,
                geoCode: geo.geoCode,
                indicator: definition.indicator_key,
              }}
              name={title}
              caption={`${geo.geoName} · ${fhsisPeriodLabel(definition.indicator_key)} · ${FHSIS_RELEASE_LABEL}`}
              note="These are case reports, not unique patients."
            />
          </section>
        </PresentationSlide>
        <Table
          label="Morbidity breakdowns"
          caption={`Age and sex case counts for ${geo.geoName}`}
          head={["Age group", "Male", "Female", "Both sexes"]}
        >
          {ages.map((age) => (
            <tr key={age} className="border-b border-border">
              <th scope="row" className={`${cellOf} font-medium`}>
                {age}
              </th>
              {["Male", "Female", "Both sexes"].map((sex) => (
                <td key={sex} className={cellOf}>
                  {cases(age, sex)}
                </td>
              ))}
            </tr>
          ))}
        </Table>
        <details className="rounded-lg border border-border p-4 text-sm text-muted">
          <summary className="cursor-pointer text-lg font-semibold text-foreground">
            About these figures
          </summary>
          <p id={ABOUT} className="mt-4">
            These are cumulative case reports, not unique patients. Region XII’s May report is
            missing. The source counts blank submitted cells as zero, so zero does not establish
            complete reporting. All-age totals and age groups are different views of the same cases;
            do not add them together. Overlapping ICD categories must not be added as distinct
            cases.
          </p>
          <p className="mt-2">
            Age and sex figures are counts only; the source supplies no matching population
            denominators.
          </p>
        </details>
        <details className="text-sm text-muted">
          <summary className="cursor-pointer">Definition and source</summary>
          <p className="mt-2">{definition.numerator_def}</p>
          <p className="break-words">
            {definition.source_workbook}; provincial companion workbook for province/HUC rows.
          </p>
        </details>
      </div>
    </PresentationProvider>
  );
}
