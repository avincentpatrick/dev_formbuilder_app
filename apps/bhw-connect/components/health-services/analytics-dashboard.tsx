import Link from "next/link";
import type { ReactNode } from "react";
import { FigureView } from "@/components/charts/figure-view";
import { FigureFiles } from "@/components/dashboards/figure-files";
import { StatValue } from "@/components/home/stat-value";
import { PresentButton } from "@/components/present/present-button";
import { PresentationProvider } from "@/components/present/presentation-context";
import { PresentationSlide } from "@/components/present/presentation-slide";
import { drawAnalytics, drawLegend } from "@/lib/cards/analytics-svg";
import { NARROW, WIDE } from "@/lib/cards/chart-svg";
import {
  fhsisBreakdownBars,
  fhsisChildBars,
  fhsisFigureFormat,
  fhsisProgramCharts,
  fhsisUnitLabel,
  isPercentUnit,
} from "@/lib/charts/fhsis";
import {
  FHSIS_BRAND_LABEL,
  FHSIS_HEADLINE_KEYS,
  FHSIS_OVER_100_NOTE,
  FHSIS_RELEASE_LABEL,
  fhsisAreaHref,
  fhsisBreakdownLabel,
  fhsisLimitedGeography,
  fhsisPeriodLabel,
  fhsisProgramHref,
  fhsisPrograms,
  fhsisRateLabel,
  getFhsisArea,
  getFhsisBreakdowns,
  getFhsisChildren,
  getFhsisDefinitions,
  getFhsisReconciliation,
  getFhsisScorecard,
  orderFhsisProgramIndicators,
  resolveFhsisProgram,
  workforceRatio,
  type FhsisIndicator,
} from "@/lib/db/fhsis";
import type { GeoOption } from "@/lib/db/geo";
import { getBhwCounts } from "@/lib/db/indicators";
import { FHSIS_CADRES } from "@/lib/fhsis/cadres";
import { FHSIS_CAVEATS, caveatAnchor, caveatOf } from "@/lib/health-services/caveats";
import {
  areaNoun,
  daggered,
  fhsisCountBars,
  fhsisHeadlines,
  fhsisProgramDots,
  fhsisScorecard,
  shortMeasure,
  shortPlace,
} from "@/lib/health-services/charts";
import { getFhsisStanding, measureOf } from "@/lib/health-services/standing";
import { AboutLink } from "./about-link";
import { Drawing, DrawnChart } from "./drawn-chart";
import { SlideNote } from "./slide-note";

/**
 * The Health services page as charts, behind BHW_ANALYTICS_FHSIS (docs/ANALYTICS_VISUALS.md). The page it
 * takes the place of, `area-dashboard.tsx`, stays as it is: that is what turning the switch off gives back.
 */
const OVER_100 = "over-100";
const TILE = 230;
const count = (value: number | null) =>
  value === null ? "Not reported" : value.toLocaleString("en-PH");

const cellOf = "p-3 align-top";
function Table({
  label,
  caption,
  head,
  children,
}: {
  label: string;
  caption: string;
  head: readonly string[];
  children: ReactNode;
}) {
  return (
    <div className="overflow-x-auto" role="region" aria-label={label} tabIndex={0}>
      <table className="w-full min-w-[640px] text-left text-sm">
        <caption className="sr-only">{caption}</caption>
        <thead>
          <tr className="border-b border-border">
            {head.map((name) => (
              <th key={name} scope="col" className="p-3 align-bottom">
                {name}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>{children}</tbody>
      </table>
    </div>
  );
}
function Fold({ summary, children }: { summary: string; children: ReactNode }) {
  return (
    <details className="mt-4 text-sm">
      <summary className="cursor-pointer font-medium">{summary}</summary>
      <div className="mt-3">{children}</div>
    </details>
  );
}
const about = (id: string) => {
  const caveat = FHSIS_CAVEATS.find((c) => c.id === id)!;
  return <AboutLink to={caveatAnchor(id)} about={caveat.title.toLowerCase()} />;
};
/** The note itself stands once, under the headline figures. */
function Dagger({ slide }: { slide: string }) {
  return (
    <>
      <p className="mt-2 text-sm text-muted">
        † Over 100%:{" "}
        <a href={`#${OVER_100}`} className="underline hover:text-accent">
          see the note
        </a>
        .
      </p>
      <SlideNote slide={slide}>{FHSIS_OVER_100_NOTE}</SlideNote>
    </>
  );
}
/** Areas down, measures across, every rate in the page's own words. */
function RateGrid({
  label,
  areas,
}: {
  label: string;
  areas: { key: string; name: string; href?: string; indicators: FhsisIndicator[] }[];
}) {
  const measures = areas[0]?.indicators ?? [];
  return (
    <Table
      label={label}
      caption={`${label}: the rate for each area and measure`}
      head={["Area", ...measures.map(shortMeasure)]}
    >
      {areas.map((area) => (
        <tr key={area.key} className="border-b border-border">
          <th scope="row" className={`${cellOf} font-medium`}>
            {area.href ? (
              <Link href={area.href} className="underline hover:text-accent">
                {area.name}
              </Link>
            ) : (
              area.name
            )}
          </th>
          {area.indicators.map((i) => (
            <td key={i.indicator_key} className={cellOf}>
              {fhsisRateLabel(i)}
            </td>
          ))}
        </tr>
      ))}
    </Table>
  );
}

export async function AnalyticsDashboard({
  geo,
  parent,
  showAll = false,
  program,
  compare,
  table,
}: {
  geo: GeoOption;
  parent?: GeoOption | null;
  showAll?: boolean;
  /** The `?program=` the URL asks for; an unknown one falls back to the first reported program. */
  program?: string;
  /** The `?compare=` indicator for the areas; an unknown one falls back to FIC. */
  compare?: string;
  /** `open`: a link to one indicator's row, so the table it is in starts open. */
  table?: string;
}) {
  const definitions = await getFhsisDefinitions();
  const compareKey =
    compare && definitions?.some((d) => d.indicator_key === compare) ? compare : "fic";
  const { geoCode, geoLevel, geoName } = geo;
  const place = { geoLevel, geoCode };
  const [area, children, reconciliation, bhw, breakdowns, standing, childRows] = await Promise.all([
    getFhsisArea(geoCode, geoLevel),
    getFhsisChildren(geoCode, geoLevel, compareKey),
    getFhsisReconciliation(geoCode),
    getBhwCounts(geoCode, geoLevel).catch(() => null),
    getFhsisBreakdowns(geoCode, geoLevel),
    getFhsisStanding(geoCode, geoLevel),
    getFhsisScorecard(geoCode, geoLevel),
  ]);
  if (!area)
    return (
      <p role="status">Health services data is not available right now. Please try again later.</p>
    );

  const isMunicipality = geoLevel === "citymun";
  const reported = area.indicators.filter((indicator) => indicator.reported);
  const visible = isMunicipality && !showAll ? reported : area.indicators;
  const programs = fhsisPrograms(visible);
  const selected = resolveFhsisProgram(program, programs) ?? "";
  const selectedProgram = fhsisPrograms(area.indicators).find((p) => p.key === selected);
  const selectedLabel = selectedProgram?.label ?? "";
  // Only the chosen program's rows are rendered: the full dictionary is hundreds of indicators.
  const members = orderFhsisProgramIndicators(
    selected,
    visible.filter((i) => i.program_area === selected),
  );
  const programKeys = new Set(
    area.indicators.filter((i) => i.program_area === selected).map((i) => i.indicator_key),
  );
  const labels = new Map(area.indicators.map((i) => [i.indicator_key, i.label]));
  const compareParam = compareKey === compare ? compareKey : undefined;
  const programHref = (to: GeoOption, key: string, options = {}) =>
    fhsisProgramHref(to.geoLevel, to.geoCode, key, { showAll, compare: compareParam, ...options });
  const rowHref = (i: FhsisIndicator) =>
    `${programHref(geo, i.program_area)}&table=open#indicator-${i.indicator_key}`;
  const areaHref = (to: GeoOption) =>
    program === selected || compareParam
      ? programHref(to, selected, { showAll: false })
      : fhsisAreaHref(to.geoLevel, to.geoCode);

  const headlines = fhsisHeadlines(geo, area.indicators, standing);
  const headlineRows = [geo, ...standing.larger].map((g, i) => ({
    key: g.geoCode,
    name: g.geoName,
    indicators: FHSIS_HEADLINE_KEYS.flatMap(
      (key) => measureOf(i ? standing.larger[i - 1].area : area, key) ?? [],
    ),
  }));
  const besides = (standing.siblings ?? [])
    .filter((sibling) => sibling.geoCode !== geoCode)
    .map((sibling) => ({
      key: sibling.geoCode,
      name: sibling.geoName,
      href: areaHref(sibling),
      indicators: FHSIS_HEADLINE_KEYS.flatMap((key) => measureOf(sibling, key) ?? []),
    }));
  // A larger area that could not be read has no cells; it is named below the table instead.
  const headlineTable = [...headlineRows.filter((row) => row.indicators.length), ...besides];
  const unread = headlineRows.filter((row) => !row.indicators.length).map((row) => row.name);

  const scorecard = childRows?.length
    ? fhsisScorecard(childRows, children?.map((child) => child.geoCode) ?? [])
    : null;
  const compared = area.indicators.find((i) => i.indicator_key === compareKey);
  const comparedLabel = compared?.label ?? "";
  const compareOptions = area.indicators.filter(
    (i) => i.reported && (i.indicator_key === "fic" || i.program_area === selected),
  );
  const childBars = children ? fhsisChildBars(children) : null;
  const childFormat = fhsisFigureFormat(compared?.unit ?? "percent");
  const childOrder =
    compared && isPercentUnit(compared.unit) ? "lowest reported coverage first" : "highest first";
  const childHeading =
    geoLevel === "national"
      ? "Regions"
      : geoLevel === "region"
        ? "Provinces / HUCs"
        : "Cities / municipalities";
  const childCaption = `${geoName} · ${FHSIS_RELEASE_LABEL} · ${fhsisPeriodLabel(compareKey)}`;

  const dots = fhsisProgramDots(geo, members, standing);
  const dotRows = members.filter((i) => isPercentUnit(i.unit));
  const otherCharts = fhsisProgramCharts(members)
    .filter((chart) => !isPercentUnit(chart.unit))
    .slice(0, selected === "morbidity" || selected === "demographics" ? 1 : undefined);
  const counts = fhsisCountBars(selected, members);
  const programCaption = `${geoName} · ${FHSIS_RELEASE_LABEL}. Periods differ by indicator.`;
  const highest = (shown: number, available: number) =>
    available > shown ? ` (highest ${shown} of ${available})` : "";

  return (
    <PresentationProvider
      meta={{
        pageLabel: "Health services dashboard",
        areaName: geoName,
        filterChips: selectedLabel ? [selectedLabel] : [],
        captionLine: FHSIS_RELEASE_LABEL,
        brandLabel: FHSIS_BRAND_LABEL,
      }}
    >
      <div className="mb-6">
        <PresentButton variant="secondary" />
      </div>
      <div className="flex flex-col gap-10" data-testid="fhsis-analytics">
        {headlines && (
          <PresentationSlide id="headlines" title="Health services delivered">
            <section aria-labelledby="headlines-heading">
              <div className="flex items-center">
                <h2 id="headlines-heading" className="text-xl font-semibold">
                  Health services delivered
                </h2>
                {about("rates")}
              </div>
              <p className="mt-1 text-sm text-muted">
                {geoName} · {FHSIS_RELEASE_LABEL}
              </p>
              <div className="mt-4">
                <Drawing svg={drawLegend(headlines.legend, WIDE).svg} className="hidden lg:block" />
                <Drawing
                  svg={drawLegend(headlines.legend, NARROW).svg}
                  className="max-w-md lg:hidden"
                />
              </div>
              <p className="sr-only">{headlines.chart.about}</p>
              <ul className="mt-2 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                {headlines.items.map(({ indicator: i, value, strip, reported: n }) => (
                  <li
                    key={i.indicator_key}
                    data-testid={`headline-${i.indicator_key}`}
                    className="flex min-w-0 flex-col rounded-lg border border-border bg-background p-4"
                  >
                    <div className="flex items-center">
                      <h3 className="text-sm font-medium">
                        <Link className="underline hover:text-accent" href={rowHref(i)}>
                          {shortMeasure(i)}
                        </Link>
                      </h3>
                      {i.program_area === "ncd" && about("ncd")}
                    </div>
                    <p className="text-xs text-muted">{fhsisPeriodLabel(i.indicator_key)}</p>
                    {i.reported && i.rate !== null ? (
                      <StatValue value={value} />
                    ) : (
                      <p className="mt-2 text-lg font-medium text-muted">{value}</p>
                    )}
                    {i.reported && (
                      <p className="text-xs text-muted">
                        {count(i.numerator)} of {count(i.denominator)}
                      </p>
                    )}
                    <div className="mt-auto pt-3">
                      {strip && (
                        <Drawing svg={drawAnalytics(strip, TILE).svg} className="max-w-60" />
                      )}
                      {headlines.level && (
                        <p className="text-xs text-muted">
                          {n} of {headlines.areas} {areaNoun(headlines.level, headlines.areas)} with
                          a rate
                        </p>
                      )}
                    </div>
                  </li>
                ))}
              </ul>
              {standing.siblings === null && (
                <p className="mt-3 text-sm">The areas beside this one are not available now.</p>
              )}
              <p id={OVER_100} className="mt-3 text-sm text-muted">
                {FHSIS_OVER_100_NOTE}
              </p>
              <FigureFiles
                figure={{ figure: "fhsis-headlines", ...place }}
                name="Health services delivered"
                caption={`${geoName} · ${FHSIS_RELEASE_LABEL}. Periods differ by measure.`}
              />
              <Fold summary="Table: headline measures">
                <RateGrid label="Headline measures" areas={headlineTable} />
                {unread.length > 0 && (
                  <p className="mt-2 text-muted">Not available now: {unread.join(", ")}.</p>
                )}
                <h3 className="mt-4 font-medium">What each measure is a share of</h3>
                <dl className="mt-2 grid gap-x-4 gap-y-1 sm:grid-cols-[max-content_1fr]">
                  {headlines.items.map(({ indicator: i }) => (
                    <div key={i.indicator_key} className="contents">
                      <dt>{shortMeasure(i)}</dt>
                      <dd className="mb-2 text-muted sm:mb-0">{i.denominator_def}</dd>
                    </div>
                  ))}
                </dl>
              </Fold>
            </section>
          </PresentationSlide>
        )}

        {!isMunicipality && (
          <section aria-labelledby="scorecard-heading">
            <div className="flex items-center">
              <h2 id="scorecard-heading" className="text-xl font-semibold">
                Program scorecard
              </h2>
              {about("indicators")}
            </div>
            {childRows === null ? (
              <p className="mt-2">The scorecard is temporarily unavailable.</p>
            ) : !scorecard ? (
              <p className="mt-2">No child areas are available.</p>
            ) : (
              <>
                {scorecard.chart ? (
                  <PresentationSlide id="scorecard" title={`Program scorecard · ${geoName}`}>
                    <p className="mt-1 text-sm text-muted">
                      {childHeading} in the order of {comparedLabel || "the comparison below"},{" "}
                      {childOrder}. This is not a ranking.
                    </p>
                    <DrawnChart chart={scorecard.chart} parts={scorecard.parts} />
                    {scorecard.areas.some((row) => daggered(row.indicators)) && (
                      <Dagger slide="scorecard" />
                    )}
                    {scorecard.empty.length > 0 && (
                      <p className="mt-2 text-sm text-muted">
                        No area here reported a rate: {scorecard.empty.join(", ")}.
                      </p>
                    )}
                    <FigureFiles
                      figure={{ figure: "fhsis-scorecard", ...place, indicator: compareKey }}
                      name="Program scorecard"
                      caption={`${geoName} · ${FHSIS_RELEASE_LABEL}. Periods differ by measure.`}
                    />
                  </PresentationSlide>
                ) : (
                  <p className="mt-2">None of these areas reported a rate for these measures.</p>
                )}
                <Fold summary="Table: program scorecard">
                  <RateGrid
                    label="Program scorecard"
                    areas={scorecard.areas.map((row) => ({
                      key: row.geoCode,
                      name: row.geoName,
                      href: areaHref(row),
                      indicators: row.indicators,
                    }))}
                  />
                </Fold>
              </>
            )}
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
                  href={programHref(geo, p.key, { hash: "indicators-heading" })}
                  aria-current={active ? "page" : undefined}
                  className={
                    active
                      ? "rounded-full border border-accent bg-accent px-3 py-1 font-medium text-accent-foreground"
                      : "rounded-full border border-border px-3 py-1 text-muted hover:text-foreground"
                  }
                >
                  {p.label} ({isMunicipality && !showAll ? p.reported : p.total})
                </Link>
              );
            })}
          </nav>
          <div className="mt-4 flex items-center">
            <h3 className="font-semibold">
              {selectedLabel} indicators for {geoName}
            </h3>
            {about(caveatOf(selected))}
          </div>
          <p className="mt-1 text-sm text-muted">
            {FHSIS_RELEASE_LABEL} · Totals; available age and sex breakdowns are below.
          </p>
          {isMunicipality && (
            <div className="my-3 text-sm">
              <p>
                {reported.length} of {area.indicators.length} indicators have local totals for{" "}
                {geoName}
                {selectedProgram &&
                  `; ${selectedProgram.reported} of ${selectedProgram.total} in ${selectedLabel.toLowerCase()}`}
                .
              </p>
              {reported.length < area.indicators.length && (
                <Link
                  className="underline"
                  href={programHref(geo, selected, {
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
                  href={programHref(parent, selected, {
                    showAll: false,
                    hash: "indicators-heading",
                  })}
                >
                  View service indicators for {parent.geoName}
                </Link>
              )}
            </div>
          )}

          {dots && (
            <PresentationSlide id="program-dots" title={`${selectedLabel}: coverage (%)`}>
              <div className="my-6">
                <h4 className="text-sm font-medium">
                  {selectedLabel}: coverage (%){highest(dots.shown, dots.available)}
                </h4>
                <DrawnChart chart={dots.chart} />
                {daggered([
                  ...dotRows,
                  ...standing.larger.flatMap((larger) =>
                    dotRows.flatMap((i) => measureOf(larger.area, i.indicator_key) ?? []),
                  ),
                ]) && <Dagger slide="program-dots" />}
                <FigureFiles
                  figure={{ figure: "fhsis-dots", ...place, program: selected }}
                  name={`${selectedLabel}: coverage (%)`}
                  caption={programCaption}
                />
              </div>
            </PresentationSlide>
          )}
          {otherCharts.map((chart) => {
            const format = fhsisFigureFormat(chart.unit);
            const title = `${selectedLabel}: ${chart.title.toLowerCase()}`;
            return (
              <PresentationSlide key={chart.unit} id={`program-${chart.unit}`} title={title}>
                <div className="my-6">
                  <h4 className="mb-2 text-sm font-medium">
                    {title}
                    {highest(chart.data.length, chart.available)}
                  </h4>
                  <FigureView
                    data={chart.data}
                    title={`${title} · ${geoName}`}
                    caption={programCaption}
                    xLabel={chart.title}
                    yLabel="Indicator"
                    valueFormat={format.valueFormat}
                    valueSuffix={format.valueSuffix}
                    tableKind={format.tableKind}
                  />
                  <FigureFiles
                    figure={{
                      figure: "fhsis-program",
                      ...place,
                      program: selected,
                      unit: chart.unit,
                    }}
                    name={title}
                    caption={programCaption}
                  />
                </div>
              </PresentationSlide>
            );
          })}
          {counts && (
            <PresentationSlide id="program-counts" title={`${selectedLabel}: counts`}>
              <div className="my-6">
                <h4 className="mb-2 text-sm font-medium">
                  {selectedLabel}: counts{highest(counts.data.length, counts.available)}
                </h4>
                <FigureView
                  data={counts.data}
                  title={`${selectedLabel}: counts · ${geoName}`}
                  caption={programCaption}
                  xLabel="Count"
                  yLabel="Indicator"
                  valueFormat="count"
                  tableKind="amount"
                />
                <FigureFiles
                  figure={{ figure: "fhsis-counts", ...place, program: selected }}
                  name={`${selectedLabel}: counts`}
                  caption={programCaption}
                  note="These counts can overlap; do not add them."
                />
              </div>
            </PresentationSlide>
          )}

          <details open={table === "open"} className="mt-4" data-testid="program-table">
            <summary className="cursor-pointer text-sm font-medium">
              Table: {selectedLabel} indicators, definitions and sources
            </summary>
            <div className="mt-3">
              <Table
                label="Service indicators"
                caption={`Source-reported ${selectedLabel.toLowerCase()} indicators for ${geoName}${selected === "morbidity" ? ", highest case rate first" : ""}`}
                head={[
                  "Indicator",
                  "Rate",
                  "Numerator",
                  "Denominator",
                  ...standing.larger.map((larger) => shortPlace(larger.geoName)),
                ]}
              >
                {members.map((i) => (
                  <tr
                    id={`indicator-${i.indicator_key}`}
                    key={i.indicator_key}
                    className="border-b border-border"
                  >
                    <th scope="row" className={`${cellOf} font-medium`}>
                      {i.label}
                      {i.indicator_key.startsWith("morb_") && i.reported && (
                        <Link
                          className="mt-2 block text-sm underline"
                          href={`/health-services/morbidity/${i.indicator_key}/${geoCode}`}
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
                    <td className={cellOf}>
                      {!i.reported && isMunicipality && fhsisLimitedGeography(i.indicator_key)
                        ? "Not separately published for this municipality"
                        : fhsisRateLabel(i)}
                    </td>
                    <td className={cellOf}>{count(i.numerator)}</td>
                    <td className={cellOf}>{count(i.denominator)}</td>
                    {standing.larger.map((larger) => {
                      const other = measureOf(larger.area, i.indicator_key);
                      return (
                        <td key={larger.geoCode} className={cellOf}>
                          {other ? fhsisRateLabel(other) : "Not available"}
                        </td>
                      );
                    })}
                  </tr>
                ))}
              </Table>
            </div>
          </details>
        </section>

        {!isMunicipality && (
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
              <label className="flex min-w-0 flex-col gap-1 text-sm">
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
              {comparedLabel} · {fhsisPeriodLabel(compareKey)} · {childOrder}. Missing values appear
              last. {FHSIS_RELEASE_LABEL}.
            </p>
            {childBars && childBars.data.length >= 2 && (
              <PresentationSlide id="areas" title={`${comparedLabel} by area`}>
                <div className="my-4">
                  <FigureView
                    data={childBars.data}
                    preserveOrder
                    title={`${comparedLabel} by area`}
                    caption={childCaption}
                    xLabel={
                      compared?.unit === "count"
                        ? "Count"
                        : compared && isPercentUnit(compared.unit)
                          ? "Coverage (%)"
                          : fhsisUnitLabel(compared?.unit ?? "")
                    }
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
                  {children && daggered(children.map((child) => child.indicator)) && (
                    <Dagger slide="areas" />
                  )}
                  <FigureFiles
                    figure={{ figure: "fhsis-areas", ...place, indicator: compareKey }}
                    name={`${comparedLabel} by area`}
                    caption={childCaption}
                  />
                </div>
              </PresentationSlide>
            )}
            {children === null ? (
              <p>Area comparison is temporarily unavailable.</p>
            ) : children.length === 0 ? (
              <p>No child areas are available.</p>
            ) : (
              <Table
                label="Area comparison"
                caption={`${comparedLabel} by area, with the source numerator and denominator`}
                head={["Area", "Rate", "Numerator", "Denominator"]}
              >
                {children.map((child) => (
                  <tr key={child.geoCode} className="border-b border-border">
                    <th scope="row" className={`${cellOf} font-medium`}>
                      <Link href={areaHref(child)} className="underline hover:text-accent">
                        {child.geoName}
                      </Link>
                    </th>
                    <td className={cellOf}>{fhsisRateLabel(child.indicator)}</td>
                    <td className={cellOf}>{count(child.indicator.numerator)}</td>
                    <td className={cellOf}>{count(child.indicator.denominator)}</td>
                  </tr>
                ))}
              </Table>
            )}
          </section>
        )}

        <section aria-labelledby="breakdowns-heading">
          <div className="flex items-center">
            <h2 id="breakdowns-heading" className="text-xl font-semibold">
              Age and sex breakdowns
            </h2>
            {about("breakdowns")}
          </div>
          <p className="my-2 text-sm text-muted">{selectedLabel} indicators.</p>
          {breakdowns === null ? (
            <p role="status">Breakdown data is temporarily unavailable.</p>
          ) : selected === "morbidity" ? (
            <p>
              Open a disease&rsquo;s age and sex link in the table above for its detailed counts.
            </p>
          ) : !breakdowns.some((b) => programKeys.has(b.indicator_key)) ? (
            <p>
              No age or sex breakdowns were reported for {selectedLabel.toLowerCase()} in this area.
            </p>
          ) : (
            area.indicators.flatMap((i) => {
              const groups = breakdowns.filter((b) => b.indicator_key === i.indicator_key);
              if (!programKeys.has(i.indicator_key) || !groups.length) return [];
              const bars = fhsisBreakdownBars(
                i.unit,
                groups.map((b) => ({ ...b, label: fhsisBreakdownLabel(b.breakdown) })),
              );
              const format = bars && fhsisFigureFormat(bars.unit);
              const title = `${i.label}: age and sex`;
              const caption = `${fhsisPeriodLabel(i.indicator_key)} · ${FHSIS_RELEASE_LABEL}. Groups overlap; do not add them.`;
              return (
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
                  {bars && format && (
                    <div className="mb-3">
                      <FigureView
                        data={bars.data}
                        preserveOrder
                        title={`${title} · ${geoName}`}
                        caption={caption}
                        xLabel={bars.unit === "count" ? "Count" : fhsisUnitLabel(bars.unit)}
                        yLabel="Group"
                        valueFormat={format.valueFormat}
                        valueSuffix={format.valueSuffix}
                        tableKind={bars.unit === "count" ? "amount" : format.tableKind}
                      />
                      {bars.unit !== "count" && daggered(groups) && <Dagger slide="" />}
                      <FigureFiles
                        figure={{
                          figure: "fhsis-breakdown",
                          ...place,
                          indicator: i.indicator_key,
                        }}
                        name={title}
                        caption={`${geoName} · ${caption}`}
                      />
                    </div>
                  )}
                  <Table
                    label={`${i.label} breakdowns`}
                    caption={`Age and sex breakdowns: ${i.label}, ${geoName}`}
                    head={["Group", "Count", "Denominator", "Rate"]}
                  >
                    {groups.map((b) => (
                      <tr key={b.breakdown} className="border-t border-border">
                        <th scope="row" className="p-2 font-medium">
                          {fhsisBreakdownLabel(b.breakdown)}
                        </th>
                        <td className="p-2">{count(b.numerator)}</td>
                        <td className="p-2">{count(b.denominator)}</td>
                        <td className="p-2">{fhsisRateLabel(b)}</td>
                      </tr>
                    ))}
                  </Table>
                </details>
              );
            })
          )}
        </section>

        <section aria-labelledby="workforce-heading">
          <div className="flex items-center">
            <h2 id="workforce-heading" className="text-xl font-semibold">
              The workforce alongside BHWs
            </h2>
            {about("workforce")}
          </div>
          <p className="my-2 text-sm text-muted">{FHSIS_RELEASE_LABEL}</p>
          {area.workforce.length === 0 ? (
            <p>Workforce not reported in 2025 for this area.</p>
          ) : (
            <>
              {area.workforce.filter((row) => row.total !== null && row.total > 0).length >= 2 && (
                <PresentationSlide id="workforce" title={`Health workforce · ${geoName}`}>
                  <div className="mb-4">
                    <FigureView
                      data={area.workforce.flatMap((row) =>
                        row.total === null || row.total <= 0
                          ? []
                          : [{ label: FHSIS_CADRES[row.cadre] ?? row.cadre, value: row.total }],
                      )}
                      title={`Health workforce · ${geoName}`}
                      caption={`LGU- and DOH-hired staff · ${FHSIS_RELEASE_LABEL}`}
                      xLabel="Staff"
                      yLabel="Cadre"
                      valueFormat="count"
                    />
                    <FigureFiles
                      figure={{ figure: "fhsis-workforce", ...place }}
                      name="Health workforce"
                      caption={`LGU- and DOH-hired staff · ${FHSIS_RELEASE_LABEL}`}
                    />
                  </div>
                </PresentationSlide>
              )}
              <Table
                label="Workforce comparison"
                caption={`Health workforce in ${geoName}`}
                head={[
                  "Cadre",
                  "LGU hired",
                  "DOH hired",
                  "Total",
                  "Profiled BHWs per staff member",
                ]}
              >
                {area.workforce.map((row) => {
                  const ratio = workforceRatio(bhw?.nTotal ?? null, row.total);
                  return (
                    <tr key={row.cadre} className="border-b border-border">
                      <th scope="row" className={`${cellOf} font-medium`}>
                        {FHSIS_CADRES[row.cadre] ?? row.cadre}
                      </th>
                      <td className={cellOf}>{count(row.lgu_hired)}</td>
                      <td className={cellOf}>{count(row.doh_hired)}</td>
                      <td className={cellOf}>{count(row.total)}</td>
                      <td className={cellOf}>
                        {ratio === null
                          ? "Not available"
                          : ratio.toLocaleString("en-PH", { maximumFractionDigits: 1 })}
                      </td>
                    </tr>
                  );
                })}
              </Table>
            </>
          )}
        </section>

        <details className="rounded-lg border border-border p-4" data-testid="about-figures">
          <summary className="cursor-pointer text-lg font-semibold">About these figures</summary>
          <div className="mt-4 max-w-3xl space-y-6 text-sm">
            {FHSIS_CAVEATS.map(({ id, title, text }) => (
              <div key={id} id={caveatAnchor(id)} className="scroll-mt-4">
                <h3 className="font-semibold">{title}</h3>
                {text.map((paragraph) => (
                  <p key={paragraph} className="mt-2 text-muted">
                    {paragraph}
                  </p>
                ))}
              </div>
            ))}
            {!isMunicipality && (
              <div>
                <h3 className="font-semibold">
                  Source subtotal reconciliation: {selectedLabel.toLowerCase()}
                </h3>
                <p className="mt-2 text-muted">
                  Published parent numerator minus the sum of reported child numerators. Missing
                  child rows are not zero. We display the source’s parent figures, not a replacement
                  calculated from incomplete children. {FHSIS_RELEASE_LABEL}.
                </p>
                {reconciliation === null ? (
                  <p className="mt-2">Reconciliation is temporarily unavailable.</p>
                ) : !reconciliation.some((r) => programKeys.has(r.indicator_key ?? "")) ? (
                  <p className="mt-2">
                    No {selectedLabel.toLowerCase()} reconciliation rows are available for this
                    area; this does not establish agreement.
                  </p>
                ) : (
                  <ul className="mt-2 space-y-2">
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
              </div>
            )}
          </div>
        </details>
        <p className="text-sm text-muted">
          Read the{" "}
          <Link href="/health-services/methodology" className="underline hover:text-accent">
            methodology
          </Link>{" "}
          for release coverage, denominator definitions and limitations.
        </p>
      </div>
    </PresentationProvider>
  );
}
