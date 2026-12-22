import { StatValue } from "@/components/home/stat-value";
import { FigureView } from "@/components/charts/figure-view";
import { BenchmarkBars } from "@/components/place/benchmark";
import {
  fhsisBreakdownBars,
  fhsisChildBars,
  fhsisFigureFormat,
  fhsisProgramCharts,
  fhsisUnitLabel,
  isPercentUnit,
} from "@/lib/charts/fhsis";
import { NATIONAL_GEO_CODE } from "@/lib/filters/schema";
import { formatPct, percentageFormatter } from "@/lib/format";
import Link from "next/link";
import { getBhwCounts } from "@/lib/db/indicators";
import {
  type FhsisIndicator,
  FHSIS_RELEASE_LABEL,
  FHSIS_OVER_100_NOTE,
  FHSIS_BRAND_LABEL,
  getFhsisArea,
  getFhsisChildren,
  getFhsisReconciliation,
  fhsisAreaHref,
  fhsisRateLabel,
  fhsisPeriodLabel,
  workforceRatio,
  getFhsisBreakdowns,
  getFhsisDefinitions,
  fhsisBreakdownLabel,
  fhsisLimitedGeography,
  fhsisPrograms,
  fhsisProgramHref,
  orderFhsisProgramIndicators,
  resolveFhsisProgram,
} from "@/lib/db/fhsis";
import type { GeoOption } from "@/lib/db/geo";
import { FHSIS_CADRES } from "@/lib/fhsis/cadres";
import { FigureFiles, VisualSlide } from "@/components/dashboards/figure-files";
import { PresentButton } from "@/components/present/present-button";
import { PresentationProvider } from "@/components/present/presentation-context";
import { dashboardVisualsOn } from "@/lib/exports/dashboard-visuals";

const count = (value: number | null) =>
  value === null ? "Not reported" : value.toLocaleString("en-PH");

const overview = [
  { title: "Child immunisation", keys: ["fic"], related: ["vax_pentavalent3_0_12m"] },
  { title: "Maternal care", keys: ["anc4", "anc8"], related: [] },
  {
    title: "Chronic disease screening",
    keys: ["ncd_20_59_assessed", "ncd_60plus_assessed"],
    related: [],
  },
  { title: "Water and sanitation", keys: ["water_basic", "sanitation_basic"], related: [] },
  { title: "Tuberculosis", keys: ["tb_tsr_dstb"], related: ["tb_notified", "tb_tpt"] },
];

export async function AreaDashboard({
  geo,
  parent,
  showAll = false,
  program,
  compare,
  ancestors = [],
}: {
  geo: GeoOption;
  parent?: GeoOption | null;
  showAll?: boolean;
  /** The `?program=` the URL asks for; an unknown one falls back to the first reported program. */
  program?: string;
  /** The `?compare=` indicator for the child-area chart; an unknown one falls back to FIC. */
  compare?: string;
  /** Larger areas this one sits in, nearest first; the Philippines is added here. */
  ancestors?: GeoOption[];
}) {
  const definitions = await getFhsisDefinitions();
  const compareKey =
    compare && definitions?.some((d) => d.indicator_key === compare) ? compare : "fic";
  const benchmarkGeos: GeoOption[] =
    geo.geoLevel === "national"
      ? []
      : [
          ...ancestors.filter((g) => g.geoCode !== geo.geoCode),
          {
            geoCode: NATIONAL_GEO_CODE,
            geoLevel: "national",
            geoName: "Philippines",
            incomeClass: null,
          },
        ];
  const [area, children, reconciliation, bhw, breakdowns, benchmarkAreas] = await Promise.all([
    getFhsisArea(geo.geoCode, geo.geoLevel),
    getFhsisChildren(geo.geoCode, geo.geoLevel, compareKey),
    getFhsisReconciliation(geo.geoCode),
    getBhwCounts(geo.geoCode, geo.geoLevel).catch(() => null),
    getFhsisBreakdowns(geo.geoCode, geo.geoLevel),
    Promise.all(benchmarkGeos.map((g) => getFhsisArea(g.geoCode, g.geoLevel))),
  ]);
  if (!area)
    return (
      <p role="status">Health services data is not available right now. Please try again later.</p>
    );
  const isMunicipality = geo.geoLevel === "citymun";
  const reported = area.indicators.filter((indicator) => indicator.reported);
  const visible = isMunicipality && !showAll ? reported : area.indicators;
  const programs = fhsisPrograms(isMunicipality && !showAll ? reported : area.indicators);
  const allPrograms = fhsisPrograms(area.indicators);
  const selected = resolveFhsisProgram(program, programs) ?? "";
  const selectedProgram = allPrograms.find((p) => p.key === selected);
  const selectedLabel = selectedProgram?.label ?? "";
  // Only the chosen program's rows are rendered: the full dictionary is hundreds of indicators.
  const programVisible = orderFhsisProgramIndicators(
    selected,
    visible.filter((i) => i.program_area === selected),
  );
  const programKeys = new Set(
    area.indicators.filter((i) => i.program_area === selected).map((i) => i.indicator_key),
  );
  const indicatorHref = (i: FhsisIndicator) =>
    i.program_area === selected
      ? `#indicator-${i.indicator_key}`
      : fhsisProgramHref(geo.geoLevel, geo.geoCode, i.program_area, {
          showAll,
          hash: `indicator-${i.indicator_key}`,
        });
  const byKey = new Map(visible.map((indicator) => [indicator.indicator_key, indicator]));
  const findIndicators = (keys: string[]) =>
    keys.map((key) => byKey.get(key)).filter((i): i is FhsisIndicator => !!i);
  const programMeasures = findIndicators([
    "fp_demand_q4",
    "birth_shp",
    "pnc2",
    "nutrition_early_bf",
    "nutrition_mam_enrolled",
    "child_pneumonia_abx",
    "oral_infant_first",
    "vital_infant_deaths",
  ]).filter((i) => i.reported);
  const labels = new Map(area.indicators.map((i) => [i.indicator_key, i.label]));
  // This area against the larger areas it sits in, for the same indicator and unit only.
  const benchmarkRows = (i: FhsisIndicator) => [
    { label: geo.geoName.split(" (")[0], value: i.rate, isPrimary: true },
    ...benchmarkGeos.map((g, index) => ({
      // "REGION I (ILOCOS REGION)" reads as "REGION I" in the narrow label column.
      label: g.geoName.split(" (")[0],
      value:
        benchmarkAreas[index]?.indicators.find((b) => b.indicator_key === i.indicator_key)?.rate ??
        null,
    })),
  ];
  const compareParam = compareKey === compare ? compareKey : undefined;
  const compared = area.indicators.find((i) => i.indicator_key === compareKey);
  const compareOptions = area.indicators.filter(
    (i) => i.reported && (i.indicator_key === "fic" || i.program_area === selected),
  );
  const childBars = children ? fhsisChildBars(children) : null;
  const childFormat = fhsisFigureFormat(compared?.unit ?? "percent");
  const childValueLabel = compared
    ? compared.unit === "count"
      ? "Count"
      : isPercentUnit(compared.unit)
        ? "Coverage (%)"
        : fhsisUnitLabel(compared.unit)
    : "";
  const programCharts =
    selected === "morbidity" || selected === "demographics"
      ? fhsisProgramCharts(programVisible).slice(0, 1)
      : fhsisProgramCharts(programVisible);
  const childHeading =
    geo.geoLevel === "national"
      ? "Regions"
      : geo.geoLevel === "region"
        ? "Provinces / HUCs"
        : "Cities / municipalities";
  const visuals = dashboardVisualsOn();
  const place = { geoLevel: geo.geoLevel, geoCode: geo.geoCode };
  const daggered = (data: { label: string }[]) =>
    data.some((d) => d.label.endsWith("†")) && FHSIS_OVER_100_NOTE;
  const dashboard = (
    <div className="flex flex-col gap-8">
      <VisualSlide on={visuals} id="coverage" title="Health services delivered">
        <section aria-labelledby="coverage-heading">
          <h2 id="coverage-heading" className="text-xl font-semibold">
            Health services delivered
          </h2>
          <p className="mt-2 text-sm text-muted">
            {FHSIS_RELEASE_LABEL} · Source-reported rates and their own denominators; rates are
            never averaged across places.
          </p>
          <div className="mt-4 grid gap-4 sm:grid-cols-2">
            {overview.map(({ title, keys, related }) => {
              const measures = findIndicators(keys);
              if (!measures.length) return null;
              const percent =
                // With comparison bars beneath, the headline uses their precision so the two agree.
                keys.length === 1 && benchmarkGeos.length === 0
                  ? (rate: number) => formatPct(rate, "single")
                  : percentageFormatter(measures.flatMap((i) => (i.rate === null ? [] : [i.rate])));
              return (
                <article key={title} className="rounded-lg border border-border bg-background p-5">
                  <h3 className="font-semibold">{title}</h3>
                  {measures.map((i) => {
                    return (
                      <div key={i.indicator_key} className="mt-3">
                        <Link className="underline" href={indicatorHref(i)}>
                          {i.label}
                        </Link>
                        <p className="text-sm text-muted">
                          {geo.geoName} · {fhsisPeriodLabel(i.indicator_key)}
                        </p>
                        {i.reported && i.rate !== null ? (
                          <StatValue value={fhsisRateLabel(i, percent)} />
                        ) : (
                          <p className="mt-2 text-lg font-medium text-muted">
                            {fhsisRateLabel(i, percent)}
                          </p>
                        )}
                        <p className="text-sm">
                          Numerator: {count(i.numerator)} · Denominator: {count(i.denominator)}
                        </p>
                        <p className="text-xs text-muted">{i.denominator_def}</p>
                        {isPercentUnit(i.unit) && (
                          <BenchmarkBars rows={benchmarkRows(i)} format="percent" />
                        )}
                      </div>
                    );
                  })}
                  {findIndicators(related).map((i) => (
                    <Link
                      key={i.indicator_key}
                      className="mt-2 block text-sm underline"
                      href={indicatorHref(i)}
                    >
                      {i.label}
                    </Link>
                  ))}
                </article>
              );
            })}
          </div>
          <p className="mt-3 text-sm text-muted">{FHSIS_OVER_100_NOTE}</p>
          <p className="mt-2 text-sm text-muted">
            Eight-visit antenatal care covers Q3–Q4 only; it is not directly comparable with the
            full-year four-visit figure. Water and sanitation are Q4 snapshots.
          </p>
        </section>
      </VisualSlide>

      {programMeasures.length > 0 && (
        <section aria-labelledby="program-heading">
          <h2 id="program-heading" className="text-xl font-semibold">
            Program indicators for {geo.geoName}
          </h2>
          <table className="mt-3 w-full text-left text-sm">
            <thead>
              <tr>
                <th scope="col" className="p-2">
                  Indicator
                </th>
                <th scope="col" className="p-2">
                  Period
                </th>
                <th scope="col" className="p-2">
                  Rate
                </th>
              </tr>
            </thead>
            <tbody>
              {programMeasures.map((i) => (
                <tr key={i.indicator_key} className="border-t border-border">
                  <th scope="row" className="p-2 font-medium">
                    <Link className="underline" href={indicatorHref(i)}>
                      {i.label}
                    </Link>
                  </th>
                  <td className="p-2">{fhsisPeriodLabel(i.indicator_key)}</td>
                  <td className="p-2">{fhsisRateLabel(i, formatPct)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </section>
      )}

      {geo.geoLevel !== "citymun" && (
        <section aria-labelledby="areas-heading">
          <h2 id="areas-heading" className="text-xl font-semibold">
            {childHeading}
          </h2>
          <form
            method="get"
            action="#areas-heading"
            className="my-3 flex flex-wrap items-end gap-2"
          >
            <input type="hidden" name="program" value={selected} />
            <label className="flex flex-col gap-1 text-sm">
              <span className="font-medium">Compare areas on</span>
              <select
                name="compare"
                defaultValue={compareKey}
                className="max-w-full rounded-md border border-border bg-background px-2 py-1.5 sm:max-w-xl"
              >
                {compareOptions.every((i) => i.indicator_key !== compareKey) && compared && (
                  <option value={compared.indicator_key}>{compared.label}</option>
                )}
                {compareOptions.map((i) => (
                  <option key={i.indicator_key} value={i.indicator_key}>
                    {i.label}
                  </option>
                ))}
              </select>
            </label>
            <button
              type="submit"
              className="rounded-md border border-border px-3 py-1.5 text-sm font-medium hover:border-accent hover:text-accent"
            >
              Compare
            </button>
          </form>
          <p className="my-2 text-sm text-muted">
            {compared?.label ?? "Fully immunised children (FIC)"} · {fhsisPeriodLabel(compareKey)} ·{" "}
            {compared && isPercentUnit(compared.unit)
              ? "lowest reported coverage first"
              : "highest first"}
            . Missing values appear last. {FHSIS_RELEASE_LABEL}.
          </p>
          {childBars && childBars.data.length >= 2 && (
            <VisualSlide on={visuals} id="areas" title={`${compared?.label ?? ""} by area`}>
              <div className="my-4">
                <FigureView
                  data={childBars.data}
                  preserveOrder
                  title={`${compared?.label ?? ""} by area`}
                  caption={`${geo.geoName} · ${FHSIS_RELEASE_LABEL} · ${fhsisPeriodLabel(compareKey)}`}
                  xLabel={childValueLabel}
                  yLabel={childHeading}
                  valueFormat={childFormat.valueFormat}
                  valueSuffix={childFormat.valueSuffix}
                  tableKind={childFormat.tableKind}
                />
                {childBars.missing.length > 0 && (
                  <p className="mt-2 text-sm text-muted">
                    No value reported: {childBars.missing.join(", ")}.
                  </p>
                )}
                {visuals && (
                  <FigureFiles
                    figure={{ figure: "fhsis-areas", ...place, indicator: compareKey }}
                    name={`${compared?.label ?? ""} by area`}
                    caption={`${geo.geoName} · ${FHSIS_RELEASE_LABEL} · ${fhsisPeriodLabel(compareKey)}`}
                    note={daggered(childBars.data)}
                  />
                )}
              </div>
            </VisualSlide>
          )}
          {children === null ? (
            <p>Area comparison is temporarily unavailable.</p>
          ) : children.length === 0 ? (
            <p>No child areas are available.</p>
          ) : (
            <div
              className="overflow-x-auto"
              role="region"
              aria-label="Area comparison"
              tabIndex={0}
            >
              <table className="w-full min-w-[640px] text-left text-sm">
                <caption className="sr-only">
                  {compared?.label} by area, with the source numerator and denominator
                </caption>
                <thead>
                  <tr className="border-b border-border">
                    <th scope="col" className="p-3">
                      Area
                    </th>
                    <th scope="col" className="p-3">
                      Rate
                    </th>
                    <th scope="col" className="p-3">
                      Numerator
                    </th>
                    <th scope="col" className="p-3">
                      Denominator
                    </th>
                  </tr>
                </thead>
                <tbody>
                  {children.map((child) => (
                    <tr key={child.geoCode} className="border-b border-border">
                      <th scope="row" className="p-3 font-medium">
                        <Link
                          href={
                            program === selected || compareParam
                              ? fhsisProgramHref(child.geoLevel, child.geoCode, selected, {
                                  compare: compareParam,
                                })
                              : fhsisAreaHref(child.geoLevel, child.geoCode)
                          }
                          className="underline hover:text-accent"
                        >
                          {child.geoName}
                        </Link>
                      </th>
                      <td className="p-3">{fhsisRateLabel(child.indicator)}</td>
                      <td className="p-3">{count(child.indicator.numerator)}</td>
                      <td className="p-3">{count(child.indicator.denominator)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
          <p className="mt-3 text-sm text-muted">{FHSIS_OVER_100_NOTE}</p>
        </section>
      )}

      <section aria-labelledby="indicators-heading">
        <h2 id="indicators-heading" className="text-xl font-semibold">
          Service indicators by program
        </h2>
        <nav aria-label="Program areas" className="mt-3 flex flex-wrap gap-2 text-sm">
          {programs.map((p) => {
            const active = p.key === selected;
            return (
              <Link
                key={p.key}
                href={fhsisProgramHref(geo.geoLevel, geo.geoCode, p.key, {
                  showAll,
                  compare: compareParam,
                  hash: "indicators-heading",
                })}
                aria-current={active ? "page" : undefined}
                className={
                  active
                    ? "rounded-full border border-accent bg-accent px-3 py-1 font-medium text-accent-foreground"
                    : "rounded-full border border-border px-3 py-1 text-muted hover:text-foreground"
                }
              >
                {p.label}{" "}
                <span className={active ? "" : "text-muted"}>
                  ({isMunicipality && !showAll ? p.reported : p.total})
                </span>
              </Link>
            );
          })}
        </nav>
        <h3 className="mt-4 font-semibold">
          {selectedLabel} indicators for {geo.geoName}
        </h3>
        <p className="my-2 text-sm text-muted">
          {FHSIS_RELEASE_LABEL} · Totals; available age and sex breakdowns are below. TB
          notification and leprosy detection rates are cases per 100,000; leprosy prevalence is per
          10,000. These are not percentages. Additional prenatal and postnatal care,
          delivery/newborn care, nutrition, school vaccination and childhood illness sources cover
          provinces/HUCs and selected separately listed cities; they do not provide every
          municipality separately.
        </p>
        {isMunicipality && (
          <div className="my-3 text-sm">
            <p>
              {reported.length} of {area.indicators.length} indicators have local totals for{" "}
              {geo.geoName}
              {selectedProgram &&
                `; ${selectedProgram.reported} of ${selectedProgram.total} in ${selectedLabel.toLowerCase()}`}
              .
            </p>
            {reported.length < area.indicators.length && (
              <Link
                className="underline"
                href={fhsisProgramHref(geo.geoLevel, geo.geoCode, selected, {
                  showAll: !showAll,
                  hash: "indicators-heading",
                })}
              >
                {showAll ? "Show locally reported indicators" : "Show all indicator definitions"}
              </Link>
            )}
            {parent && (
              <Link
                className="mt-2 block underline"
                href={fhsisProgramHref(parent.geoLevel, parent.geoCode, selected, {
                  hash: "indicators-heading",
                })}
              >
                View service indicators for {parent.geoName}
              </Link>
            )}
          </div>
        )}
        {programCharts.map((chart) => {
          const format = fhsisFigureFormat(chart.unit);
          return (
            <VisualSlide
              key={chart.unit}
              on={visuals}
              id={`program-${chart.unit}`}
              title={`${selectedLabel}: ${chart.title.toLowerCase()}`}
            >
              <div className="my-4">
                <h4 className="mb-2 text-sm font-medium">
                  {selectedLabel}: {chart.title.toLowerCase()}
                  {chart.available > chart.data.length &&
                    ` (highest ${chart.data.length} of ${chart.available})`}
                </h4>
                <FigureView
                  data={chart.data}
                  title={`${selectedLabel}: ${chart.title.toLowerCase()} · ${geo.geoName}`}
                  caption={`${geo.geoName} · ${FHSIS_RELEASE_LABEL}. Periods differ by indicator; see the table.`}
                  xLabel={chart.title}
                  yLabel="Indicator"
                  valueFormat={format.valueFormat}
                  valueSuffix={format.valueSuffix}
                  tableKind={format.tableKind}
                />
                {visuals && (
                  <FigureFiles
                    figure={{
                      figure: "fhsis-program",
                      ...place,
                      program: selected,
                      unit: chart.unit,
                    }}
                    name={`${selectedLabel}: ${chart.title.toLowerCase()}`}
                    caption={`${geo.geoName} · ${FHSIS_RELEASE_LABEL}. Periods differ by indicator.`}
                    note={daggered(chart.data)}
                  />
                )}
              </div>
            </VisualSlide>
          );
        })}
        <div className="overflow-x-auto" role="region" aria-label="Service indicators" tabIndex={0}>
          <table className="w-full min-w-[640px] text-left text-sm">
            <caption className="sr-only">
              Source-reported {selectedLabel.toLowerCase()} indicators for {geo.geoName}
              {selected === "morbidity" ? ", highest case rate first" : ""}
            </caption>
            <thead>
              <tr className="border-b border-border">
                <th scope="col" className="p-3">
                  Indicator
                </th>
                <th scope="col" className="p-3">
                  Rate
                </th>
                <th scope="col" className="p-3">
                  Numerator
                </th>
                <th scope="col" className="p-3">
                  Denominator
                </th>
              </tr>
            </thead>
            <tbody>
              {programVisible.map((i) => (
                <tr
                  id={`indicator-${i.indicator_key}`}
                  key={i.indicator_key}
                  className="border-b border-border align-top"
                >
                  <th scope="row" className="p-3 font-medium">
                    {i.label}
                    {i.indicator_key.startsWith("morb_") && i.reported && (
                      <Link
                        className="mt-2 block text-sm underline"
                        href={`/health-services/morbidity/${i.indicator_key}/${geo.geoCode}`}
                      >
                        View age and sex case counts
                      </Link>
                    )}
                    <details className="mt-2 font-normal text-muted">
                      <summary className="cursor-pointer">Definition and source</summary>
                      <p className="mt-2">Numerator: {i.numerator_def}</p>
                      <p>Denominator: {i.denominator_def}</p>
                      <p>Period: {fhsisPeriodLabel(i.indicator_key)}</p>
                      <p className="break-words">Workbook: {i.source_workbook}</p>
                    </details>
                  </th>
                  <td className="p-3">
                    {!i.reported &&
                    geo.geoLevel === "citymun" &&
                    fhsisLimitedGeography(i.indicator_key)
                      ? "Not separately published for this municipality"
                      : fhsisRateLabel(i)}
                  </td>
                  <td className="p-3">{count(i.numerator)}</td>
                  <td className="p-3">{count(i.denominator)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        <p className="mt-3 text-sm text-muted">{FHSIS_OVER_100_NOTE}</p>
      </section>

      {programVisible.some((i) => i.indicator_key.startsWith("fp_")) && (
        <p className="text-sm text-muted">
          Family-planning beginning and ending users are snapshots. New acceptors, other acceptors
          and dropouts are separate annual flows; do not add them to user totals. Method totals
          already include their age groups. Source fractional counts are retained and are not
          presented as unique people. Demand satisfied is a Q4 measure for ages 15–49 and uses the
          denominator published in that table.
        </p>
      )}

      {programVisible.some((i) => i.indicator_key.startsWith("ncd_")) && (
        <p className="text-sm text-muted">
          NCD medicine access is a December 2025 snapshot. Other included NCD measures are annual.
          Risk factors and cancer screening pathways can overlap; do not add them as unique people.
          Suspicious or significant screening findings are not confirmed cancer diagnoses. Most NCD
          sources report provinces/HUCs and selected cities; adult and senior annual PhilPEN
          reporting also includes municipalities. The cervical precancerous-lesion denominator
          includes VIA, Pap smear and HPV DNA screenings, excluding assessed-only women.
        </p>
      )}

      {programVisible.some((i) =>
        ["ncd_60plus_assessed", "ncd_60plus_htn", "ncd_60plus_dm"].includes(i.indicator_key),
      ) && (
        <p className="text-sm text-muted">
          Senior PhilPEN annual figures are corroborated by the 2025 annual report despite a
          conflicting 2024 workbook heading. Published annual totals are retained; they differ from
          quarter sums in Region V and the national rollup. Sex breakdowns are counts only.
        </p>
      )}

      {programVisible.some(
        (i) => i.indicator_key === "infect_schisto_treated" && i.unit.startsWith("percent"),
      ) && (
        <p className="text-sm text-muted">
          Schistosomiasis treatment uses confirmed acute plus chronic cases as its denominator.
          Rates with zero denominators are undefined; reported treatment counts remain visible.
        </p>
      )}

      {programVisible.some((i) => i.indicator_key.startsWith("oral_")) && (
        <p className="text-sm text-muted">
          Oral-health first visits and completed two visits are separate measures. Facility and
          non-facility reports may overlap; do not add them as unique people. For ages 5 and above,
          annual rates are withheld because the source adds quarterly populations into the annual
          denominator. Visit counts are retained. These sources cover provinces/HUCs and selected
          cities, not every municipality.
        </p>
      )}

      {programVisible.some((i) => i.indicator_key.startsWith("oral_pregnant_")) && (
        <p className="text-sm text-muted">
          Pregnant-women oral-health counts use the cohort confirmed in the 2025 annual report,
          despite a conflicting senior-citizen workbook heading. Ages 10–14, 15–19 and 20–49 are
          reported separately. Coverage rates are withheld because the annual denominator sums
          quarterly population estimates. Missing quarterly entries mean annual counts do not
          establish complete reporting in every quarter.
        </p>
      )}

      {programVisible.some((i) => i.program_area === "vital_statistics") && (
        <p className="text-sm text-muted">
          Vital statistics distinguish live births from deliveries. Adolescent birth rates are per
          1,000 source estimated population in the stated age group; infant mortality is per 1,000
          live births, and maternal mortality ratios are per 100,000 live births. The workbook’s
          percent headings do not describe these scales. Direct/indirect and resident/nonresident
          maternal deaths are separate source groups.
        </p>
      )}
      {programVisible.some((i) => i.program_area === "morbidity") && (
        <p className="text-sm text-muted">
          Morbidity covers cumulative January–December case reports, not unique patients. Region
          XII’s May report is missing. The source counts blank submitted cells as zero; a zero does
          not prove complete reporting. Do not add overlapping ICD categories. Rates are per 100,000
          population; regional and national population denominators were not supplied. Provincial
          rows use the companion Province workbook. Open a disease’s age and sex link for its
          detailed counts.
        </p>
      )}

      {programVisible.some((i) => i.program_area === "demographics") && (
        <p className="text-sm text-muted">
          FHSIS demographic summaries report population, household estimates and counts of
          barangays, rural health units and barangay health stations. Population per unit is a
          ratio, not a percentage or a staffing target; it is undefined where the source reports
          zero units. Facility and barangay summaries cover provinces/HUCs and selected cities, not
          every municipality. These source totals are separate from the facility registry, the BHW
          census and the population figures used elsewhere on this site.
        </p>
      )}

      <section aria-labelledby="breakdowns-heading">
        <h2 id="breakdowns-heading" className="text-xl font-semibold">
          Age and sex breakdowns
        </h2>
        <p className="my-2 text-sm text-muted">
          {selectedLabel} indicators. These are the source’s reported groups. Age groups and sexes
          are separate views of the same services; do not add them together. Sex-specific counts
          have no rate where the source supplies no matching denominator. Some maternal age rates
          use the same all-age estimated population and represent shares of that population;
          screening-positive rates use the matching age group tested. Check each indicator’s
          denominator definition.
        </p>
        {breakdowns === null ? (
          <p role="status">Breakdown data is temporarily unavailable.</p>
        ) : selected === "morbidity" ? (
          <p>Open a disease&rsquo;s age and sex link in the table above for its detailed counts.</p>
        ) : !breakdowns.some((b) => programKeys.has(b.indicator_key)) ? (
          <p>
            No age or sex breakdowns were reported for {selectedLabel.toLowerCase()} in this area.
          </p>
        ) : (
          area.indicators
            .filter(
              (i) =>
                programKeys.has(i.indicator_key) &&
                breakdowns.some((b) => b.indicator_key === i.indicator_key),
            )
            .map((i) => (
              <details key={i.indicator_key} className="mb-3 rounded-lg border border-border p-4">
                <summary className="cursor-pointer font-medium">{i.label} — age / sex</summary>
                <p className="my-2 text-xs text-muted">
                  {fhsisPeriodLabel(i.indicator_key)} · {i.source_workbook}
                </p>
                <p className="mb-2 text-sm text-muted">Denominator: {i.denominator_def}</p>
                {i.indicator_key.startsWith("infect_schisto_") && i.unit === "count" && (
                  <p className="mb-2 text-sm text-muted">
                    Source rates are withheld because their denominators could not be established
                    from the annual tables. Source counts are retained.
                  </p>
                )}
                {i.indicator_key === "maternal_td_repeat" && (
                  <p className="mb-2 text-sm text-muted">
                    Age-group rates are withheld because the source reports zero rates despite
                    nonzero counts. Source counts are retained.
                  </p>
                )}
                {(() => {
                  const bars = fhsisBreakdownBars(
                    i.unit,
                    breakdowns
                      .filter((b) => b.indicator_key === i.indicator_key)
                      .map((b) => ({ ...b, label: fhsisBreakdownLabel(b.breakdown) })),
                  );
                  if (!bars) return null;
                  const format = fhsisFigureFormat(bars.unit);
                  return (
                    <div className="mb-3">
                      <FigureView
                        data={bars.data}
                        preserveOrder
                        title={`${i.label}: age and sex · ${geo.geoName}`}
                        caption={`${fhsisPeriodLabel(i.indicator_key)} · ${FHSIS_RELEASE_LABEL}. Groups overlap; do not add them.`}
                        xLabel={bars.unit === "count" ? "Count" : fhsisUnitLabel(bars.unit)}
                        yLabel="Group"
                        valueFormat={format.valueFormat}
                        valueSuffix={format.valueSuffix}
                        tableKind={bars.unit === "count" ? "amount" : format.tableKind}
                      />
                      {visuals && (
                        <FigureFiles
                          figure={{
                            figure: "fhsis-breakdown",
                            ...place,
                            indicator: i.indicator_key,
                          }}
                          name={`${i.label}: age and sex`}
                          caption={`${geo.geoName} · ${fhsisPeriodLabel(i.indicator_key)} · ${FHSIS_RELEASE_LABEL}. Groups overlap; do not add them.`}
                          note={daggered(bars.data)}
                        />
                      )}
                    </div>
                  );
                })()}
                <div
                  className="overflow-x-auto"
                  role="region"
                  aria-label={`${i.label} breakdowns`}
                  tabIndex={0}
                >
                  <table className="w-full min-w-[480px] text-left text-sm">
                    <caption className="sr-only">
                      Age and sex breakdowns: {i.label}, {geo.geoName}
                    </caption>
                    <thead>
                      <tr>
                        <th scope="col" className="p-2">
                          Group
                        </th>
                        <th scope="col" className="p-2">
                          Count
                        </th>
                        <th scope="col" className="p-2">
                          Denominator
                        </th>
                        <th scope="col" className="p-2">
                          Rate
                        </th>
                      </tr>
                    </thead>
                    <tbody>
                      {breakdowns
                        .filter((b) => b.indicator_key === i.indicator_key)
                        .map((b) => (
                          <tr key={b.breakdown} className="border-t border-border">
                            <th scope="row" className="p-2 font-medium">
                              {fhsisBreakdownLabel(b.breakdown)}
                            </th>
                            <td className="p-2">{count(b.numerator)}</td>
                            <td className="p-2">{count(b.denominator)}</td>
                            <td className="p-2">{fhsisRateLabel(b)}</td>
                          </tr>
                        ))}
                    </tbody>
                  </table>
                </div>
              </details>
            ))
        )}
      </section>

      <section aria-labelledby="workforce-heading">
        <h2 id="workforce-heading" className="text-xl font-semibold">
          The workforce alongside BHWs
        </h2>
        <p className="my-2 text-sm text-muted">
          {FHSIS_RELEASE_LABEL} · LGU- and DOH-hired staff. Ratios use profiled BHWs from BHW
          Profiles 2025, not a FHSIS BHW count.
        </p>
        {area.workforce.length === 0 ? (
          <p>Workforce not reported in 2025 for this area.</p>
        ) : (
          <>
            {area.workforce.filter((row) => row.total !== null && row.total > 0).length >= 2 && (
              <VisualSlide on={visuals} id="workforce" title={`Health workforce · ${geo.geoName}`}>
                <div className="mb-4">
                  <FigureView
                    data={area.workforce.flatMap((row) =>
                      row.total === null || row.total <= 0
                        ? []
                        : [{ label: FHSIS_CADRES[row.cadre] ?? row.cadre, value: row.total }],
                    )}
                    title={`Health workforce · ${geo.geoName}`}
                    caption={`LGU- and DOH-hired staff · ${FHSIS_RELEASE_LABEL}`}
                    xLabel="Staff"
                    yLabel="Cadre"
                    valueFormat="count"
                  />
                  {visuals && (
                    <FigureFiles
                      figure={{ figure: "fhsis-workforce", ...place }}
                      name="Health workforce"
                      caption={`LGU- and DOH-hired staff · ${FHSIS_RELEASE_LABEL}`}
                    />
                  )}
                </div>
              </VisualSlide>
            )}
            <div
              className="overflow-x-auto"
              role="region"
              aria-label="Workforce comparison"
              tabIndex={0}
            >
              <table className="w-full min-w-[640px] text-left text-sm">
                <caption className="sr-only">Health workforce in {geo.geoName}</caption>
                <thead>
                  <tr className="border-b border-border">
                    <th scope="col" className="p-3">
                      Cadre
                    </th>
                    <th scope="col" className="p-3">
                      LGU hired
                    </th>
                    <th scope="col" className="p-3">
                      DOH hired
                    </th>
                    <th scope="col" className="p-3">
                      Total
                    </th>
                    <th scope="col" className="p-3">
                      Profiled BHWs per staff member
                    </th>
                  </tr>
                </thead>
                <tbody>
                  {area.workforce.map((row) => {
                    const ratio = workforceRatio(bhw?.nTotal ?? null, row.total);
                    return (
                      <tr key={row.cadre} className="border-b border-border">
                        <th scope="row" className="p-3 font-medium">
                          {FHSIS_CADRES[row.cadre] ?? row.cadre}
                        </th>
                        <td className="p-3">{count(row.lgu_hired)}</td>
                        <td className="p-3">{count(row.doh_hired)}</td>
                        <td className="p-3">{count(row.total)}</td>
                        <td className="p-3">
                          {ratio === null
                            ? "Not available"
                            : ratio.toLocaleString("en-PH", { maximumFractionDigits: 1 })}
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          </>
        )}
        <p className="mt-3 text-sm text-muted">
          Ratios are unavailable when the census count is unavailable or suppressed, or the staff
          denominator is missing or zero. FHSIS projections do not replace the population used
          elsewhere on this site.
        </p>
      </section>

      {geo.geoLevel !== "citymun" && (
        <details className="rounded-lg border border-border p-4">
          <summary className="cursor-pointer font-semibold">
            Source subtotal reconciliation: {selectedLabel.toLowerCase()}
          </summary>
          <p className="my-3 text-sm text-muted">
            Published parent numerator minus the sum of reported child numerators. Missing child
            rows are not zero. We display the source’s parent figures, not a replacement calculated
            from incomplete children. {FHSIS_RELEASE_LABEL}.
          </p>
          {reconciliation === null ? (
            <p>Reconciliation is temporarily unavailable.</p>
          ) : !reconciliation.some((r) => programKeys.has(r.indicator_key ?? "")) ? (
            <p>
              No {selectedLabel.toLowerCase()} reconciliation rows are available for this area; this
              does not establish agreement.
            </p>
          ) : (
            <ul className="space-y-2 text-sm">
              {reconciliation
                .filter((r) => programKeys.has(r.indicator_key ?? ""))
                .map((r) => (
                  <li key={r.indicator_key}>
                    {labels.get(r.indicator_key ?? "") ?? r.indicator_key}:{" "}
                    {count(r.published_parent)} published; {count(r.child_sum)} across{" "}
                    {count(r.child_count)} reported children; residual {count(r.residual)}.
                  </li>
                ))}
            </ul>
          )}
        </details>
      )}
      <p className="text-sm text-muted">
        Read the{" "}
        <Link href="/health-services/methodology" className="underline hover:text-accent">
          methodology
        </Link>{" "}
        for release coverage, denominator definitions and limitations.
      </p>
    </div>
  );
  if (!visuals) return dashboard;
  return (
    <PresentationProvider
      meta={{
        pageLabel: "Health services dashboard",
        areaName: geo.geoName,
        filterChips: selectedLabel ? [selectedLabel] : [],
        captionLine: FHSIS_RELEASE_LABEL,
        brandLabel: FHSIS_BRAND_LABEL,
      }}
    >
      <div className="mb-6">
        <PresentButton variant="secondary" />
      </div>
      {dashboard}
    </PresentationProvider>
  );
}
