import Link from "next/link";
import { FigureView } from "@/components/charts/figure-view";
import { FigureFiles } from "@/components/dashboards/figure-files";
import { PresentationSlide } from "@/components/present/presentation-slide";
import { fhsisBreakdownBars, fhsisFigureFormat, fhsisUnitLabel } from "@/lib/charts/fhsis";
import {
  FHSIS_RELEASE_LABEL,
  fhsisBreakdownLabel,
  fhsisPeriodLabel,
  fhsisRateLabel,
  workforceRatio,
  type FhsisBreakdown,
  type FhsisIndicator,
  type FhsisSpreadLevel,
  type WorkforceRow,
} from "@/lib/db/fhsis";
import type { GeoOption } from "@/lib/db/geo";
import { FHSIS_CADRES } from "@/lib/fhsis/cadres";
import { areaNoun, daggered, shortPlace } from "@/lib/health-services/charts";
import {
  CAUSES_NOTE,
  fhsisGroupBars,
  fhsisSpread,
  fhsisStaffBars,
  isCityOrMunicipality,
  opensGroups,
  type fhsisLeadingCauses,
} from "@/lib/health-services/depth-charts";
import { measureOf, type FhsisStanding } from "@/lib/health-services/standing";
import { DrawnChart } from "./drawn-chart";
import { Dagger, Fold, Table, about, cellOf, count } from "./page-parts";

/**
 * The sections of the Health services page that go one step deeper, behind BHW_ANALYTICS_FHSIS. A figure
 * that shows the ages 10 to 14 of a city or municipality is as many clicks away as it was before them.
 */
const at = ({ geoLevel, geoCode }: GeoOption) => ({ geoLevel, geoCode });

export function LeadingCauses({
  geo,
  found: { chart, causes, available },
  standing,
}: {
  geo: GeoOption;
  found: NonNullable<ReturnType<typeof fhsisLeadingCauses>>;
  standing: FhsisStanding;
}) {
  const title = "Leading reported causes of illness";
  return (
    <section aria-labelledby="causes-heading">
      <PresentationSlide id="causes" title={title}>
        <div className="flex items-center">
          <h2 id="causes-heading" className="text-xl font-semibold">
            {title}
          </h2>
          {about("morbidity")}
        </div>
        <p className="mt-1 text-sm text-muted">
          {geo.geoName} · {fhsisPeriodLabel(causes[0].indicator_key)} ·{" "}
          {available > causes.length
            ? `The highest ${causes.length} of ${available} diseases with a rate`
            : "Every disease with a rate"}
        </p>
        <DrawnChart chart={chart} />
        <FigureFiles
          figure={{ figure: "fhsis-causes", ...at(geo) }}
          name={title}
          caption={`${geo.geoName} · ${FHSIS_RELEASE_LABEL}`}
          note={CAUSES_NOTE}
        />
      </PresentationSlide>
      <Fold summary="Table: leading reported causes">
        <Table
          label="Leading reported causes"
          caption={`The diseases with the highest reported rates in ${geo.geoName}`}
          head={["Disease", "Rate", "Cases", ...standing.larger.map((l) => shortPlace(l.geoName))]}
        >
          {causes.map((i) => (
            <tr key={i.indicator_key} className="border-b border-border">
              <th scope="row" className={`${cellOf} font-medium`}>
                {i.label}
                <Link
                  className="mt-1 block font-normal underline hover:text-accent"
                  href={`/health-services/morbidity/${i.indicator_key}/${geo.geoCode}`}
                >
                  Cases by age and sex
                </Link>
              </th>
              <td className={cellOf}>{fhsisRateLabel(i)}</td>
              <td className={cellOf}>{count(i.numerator)}</td>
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
      </Fold>
    </section>
  );
}

export function Spread({
  geo,
  indicator,
  standing,
  spread,
  withheld,
}: {
  geo: GeoOption;
  indicator: FhsisIndicator;
  standing: FhsisStanding;
  spread: FhsisSpreadLevel[] | null;
  /** The indicator is itself about ages 10 to 14: its areas are not put together. */
  withheld: boolean;
}) {
  if (withheld)
    return (
      <p className="my-4 text-sm text-muted">
        The chart of every city and municipality is not drawn for ages 10 to 14.
      </p>
    );
  if (spread === null)
    return <p className="my-4 text-sm">The chart of every area is temporarily unavailable.</p>;
  const found = fhsisSpread(geo, indicator, standing, spread);
  if (!found) return null;
  const title = `${indicator.label}: every area`;
  return (
    <div className="my-6">
      <PresentationSlide id="spread" title={title}>
        <h3 className="font-semibold">
          Every area in {geo.geoLevel === "national" ? "the Philippines" : geo.geoName}
        </h3>
        <p className="mt-1 text-sm text-muted">
          {indicator.label} · {fhsisPeriodLabel(indicator.indicator_key)}. This is not a ranking.
        </p>
        <DrawnChart chart={found.chart} />
        {found.over100 && <Dagger slide="spread" />}
        {found.empty.length > 0 && (
          <p className="mt-2 text-sm text-muted">
            No value reported for any of the{" "}
            {found.empty.map((level) => areaNoun(level, 2)).join(" or the ")}.
          </p>
        )}
        <FigureFiles
          figure={{ figure: "fhsis-spread", ...at(geo), indicator: indicator.indicator_key }}
          name={title}
          caption={`${geo.geoName} · ${FHSIS_RELEASE_LABEL}`}
          note="The CSV and XLSX files name every area."
        />
      </PresentationSlide>
      <Fold summary="Table: every area, by level">
        <Table
          label="Every area, by level"
          caption={`${indicator.label}: how many areas have a value, and the lowest and highest`}
          head={["Level", "Areas with a value", "All areas", "Lowest", "Highest"]}
        >
          {found.rows.map((row) => (
            <tr key={row.level} className="border-b border-border">
              <th scope="row" className={`${cellOf} font-medium first-letter:uppercase`}>
                {areaNoun(row.level, row.areas)}
              </th>
              <td className={cellOf}>{count(row.reported)}</td>
              <td className={cellOf}>{count(row.areas)}</td>
              <td className={cellOf}>{row.lowest}</td>
              <td className={cellOf}>{row.highest}</td>
            </tr>
          ))}
        </Table>
      </Fold>
    </div>
  );
}

function Groups({
  geo,
  indicator: i,
  groups,
  open,
}: {
  geo: GeoOption;
  indicator: FhsisIndicator;
  groups: FhsisBreakdown[];
  /** On the page itself, and so a slide too; otherwise inside a closed block. */
  open: boolean;
}) {
  const title = `${i.label}: age and sex`;
  const caption = `${fhsisPeriodLabel(i.indicator_key)} · ${FHSIS_RELEASE_LABEL}. Groups overlap; do not add them.`;
  const city = isCityOrMunicipality(geo);
  const bars = city ? null : fhsisGroupBars(i, groups);
  const figure = bars && (
    <>
      <DrawnChart chart={bars.chart} />
      {bars.over100 && <Dagger slide={`groups-${i.indicator_key}`} />}
      <FigureFiles
        figure={{ figure: "fhsis-groups", ...at(geo), indicator: i.indicator_key }}
        name={title}
        caption={`${geo.geoName} · ${caption}`}
      />
    </>
  );
  const definition = (
    <>
      <p className="my-2 text-xs text-muted">
        {fhsisPeriodLabel(i.indicator_key)} · {i.source_workbook}
      </p>
      <p className="mb-2 text-sm text-muted">Denominator: {i.denominator_def}</p>
      {i.indicator_key.startsWith("infect_schisto_") && i.unit === "count" && (
        <p className="mb-2 text-sm text-muted">
          Source rates are withheld because their denominators could not be established from the
          annual tables. Source counts are retained.
        </p>
      )}
      {i.indicator_key === "maternal_td_repeat" && (
        <p className="mb-2 text-sm text-muted">
          Age-group rates are withheld because the source reports zero rates despite nonzero counts.
          Source counts are retained.
        </p>
      )}
    </>
  );
  const table = (
    <Table
      label={`${i.label} breakdowns`}
      caption={`Age and sex breakdowns: ${i.label}, ${geo.geoName}`}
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
  );
  if (open && figure)
    return (
      <div className="mb-6" data-testid={`groups-${i.indicator_key}`}>
        <PresentationSlide id={`groups-${i.indicator_key}`} title={title}>
          <h3 className="font-semibold">{title}</h3>
          {definition}
          {figure}
        </PresentationSlide>
        <Fold summary={`Table: ${title}`}>{table}</Fold>
      </div>
    );
  return (
    <details className="mb-3 rounded-lg border border-border p-4">
      <summary className="cursor-pointer font-medium">{i.label} — age / sex</summary>
      {definition}
      <div className="mb-3">
        {city ? <PlainGroups {...{ geo, i, groups, title, caption }} /> : figure}
      </div>
      {table}
    </details>
  );
}

/** The groups of a city or municipality, as they were: one more reading of them is not offered. */
function PlainGroups({
  geo,
  i,
  groups,
  title,
  caption,
}: {
  geo: GeoOption;
  i: FhsisIndicator;
  groups: FhsisBreakdown[];
  title: string;
  caption: string;
}) {
  const bars = fhsisBreakdownBars(
    i.unit,
    groups.map((b) => ({ ...b, label: fhsisBreakdownLabel(b.breakdown) })),
  );
  if (!bars) return null;
  const format = fhsisFigureFormat(bars.unit);
  return (
    <>
      <FigureView
        data={bars.data}
        preserveOrder
        title={`${title} · ${geo.geoName}`}
        caption={caption}
        xLabel={bars.unit === "count" ? "Count" : fhsisUnitLabel(bars.unit)}
        yLabel="Group"
        valueFormat={format.valueFormat}
        valueSuffix={format.valueSuffix}
        tableKind={bars.unit === "count" ? "amount" : format.tableKind}
      />
      {bars.unit !== "count" && daggered(groups) && <Dagger slide="" />}
      <FigureFiles
        figure={{ figure: "fhsis-breakdown", ...at(geo), indicator: i.indicator_key }}
        name={title}
        caption={`${geo.geoName} · ${caption}`}
      />
    </>
  );
}

export function Breakdowns({
  geo,
  indicators,
  breakdowns,
  program,
  label,
}: {
  geo: GeoOption;
  /** The chosen program's. */
  indicators: FhsisIndicator[];
  breakdowns: FhsisBreakdown[] | null;
  program: string;
  label: string;
}) {
  const found = indicators
    .map((indicator) => ({
      indicator,
      groups: (breakdowns ?? []).filter((b) => b.indicator_key === indicator.indicator_key),
      open: opensGroups(geo, indicator),
    }))
    .filter(({ groups }) => groups.length)
    .toSorted((a, b) => Number(b.open) - Number(a.open));
  return (
    <section aria-labelledby="breakdowns-heading">
      <div className="flex items-center">
        <h2 id="breakdowns-heading" className="text-xl font-semibold">
          Age and sex breakdowns
        </h2>
        {about("breakdowns")}
      </div>
      <p className="my-2 text-sm text-muted">{label} indicators.</p>
      {breakdowns === null ? (
        <p role="status">Breakdown data is temporarily unavailable.</p>
      ) : program === "morbidity" ? (
        <p>Open a disease&rsquo;s age and sex link in the table above for its detailed counts.</p>
      ) : !found.length ? (
        <p>No age or sex breakdowns were reported for {label.toLowerCase()} in this area.</p>
      ) : (
        found.map((item) => <Groups key={item.indicator.indicator_key} geo={geo} {...item} />)
      )}
    </section>
  );
}

export function Staff({
  geo,
  workforce,
  bhws,
}: {
  geo: GeoOption;
  workforce: WorkforceRow[];
  bhws: number | null;
}) {
  const staff = fhsisStaffBars(workforce);
  const title = "Health workforce by who hired them";
  return (
    <section aria-labelledby="workforce-heading">
      <div className="flex items-center">
        <h2 id="workforce-heading" className="text-xl font-semibold">
          The workforce alongside BHWs
        </h2>
        {about("workforce")}
      </div>
      <p className="my-2 text-sm text-muted">{FHSIS_RELEASE_LABEL}</p>
      {workforce.length === 0 ? (
        <p>Workforce not reported in 2025 for this area.</p>
      ) : (
        <>
          {staff && (
            <PresentationSlide id="workforce" title={`${title} · ${geo.geoName}`}>
              <div className="mb-4">
                <h3 className="font-semibold">{title}</h3>
                <DrawnChart chart={staff.chart} />
                {staff.notes.map((note) => (
                  <p key={note} className="mt-2 text-sm text-muted">
                    {note}
                  </p>
                ))}
                <FigureFiles
                  figure={{ figure: "fhsis-staff", ...at(geo) }}
                  name={title}
                  caption={`${geo.geoName} · LGU- and DOH-hired staff · ${FHSIS_RELEASE_LABEL}`}
                />
              </div>
            </PresentationSlide>
          )}
          <Table
            label="Workforce comparison"
            caption={`Health workforce in ${geo.geoName}`}
            head={["Cadre", "LGU hired", "DOH hired", "Total", "Profiled BHWs per staff member"]}
          >
            {workforce.map((row) => {
              const ratio = workforceRatio(bhws, row.total);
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
  );
}
