import { drawAnalytics, type AnalyticsChart } from "@/lib/cards/analytics-svg";
import { NARROW, WIDE } from "@/lib/cards/chart-svg";

const DRAWING = "text-foreground [&_svg]:font-sans";

/**
 * Markup the server drew, which escapes every word. A screen reader is given the table beside it instead:
 * the same numbers, with their headings.
 */
export function Drawing({ svg, className = "" }: { svg: string; className?: string }) {
  return (
    <div
      aria-hidden="true"
      className={`${DRAWING} ${className}`}
      dangerouslySetInnerHTML={{ __html: svg }}
    />
  );
}

/** A chart in two widths. `parts` are smaller charts to unfold on a phone, where one would be too long. */
export function DrawnChart({
  chart,
  parts,
}: {
  chart: AnalyticsChart;
  parts?: readonly { title: string; chart: AnalyticsChart }[];
}) {
  const narrow = parts ?? [{ title: "", chart }];
  return (
    <div data-testid="drawn-chart" className="mt-4">
      <p className="mb-3 text-sm text-muted">{chart.about}</p>
      <Drawing svg={drawAnalytics(chart, WIDE).svg} className="hidden lg:block" />
      <div className="max-w-md lg:hidden">
        {narrow.map((part, i) =>
          part.title ? (
            <details key={part.title} open={i === 0} className="border-t border-border py-2">
              <summary className="cursor-pointer text-sm font-medium">{part.title}</summary>
              <Drawing svg={drawAnalytics(part.chart, NARROW).svg} className="mt-3" />
            </details>
          ) : (
            <Drawing key="chart" svg={drawAnalytics(part.chart, NARROW).svg} />
          ),
        )}
      </div>
    </div>
  );
}
