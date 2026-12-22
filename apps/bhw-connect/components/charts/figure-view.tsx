"use client";

import { useState } from "react";
import { BarChartClient } from "@/components/charts/bar-chart-client";
import { ColorSwatches } from "@/components/charts/color-swatches";
import { FigureTable } from "@/components/charts/figure-table";
import { Modal } from "@/components/ui/modal";
import { ViewToggle, type ViewMode } from "@/components/ui/view-toggle";
import type { BarDatum } from "@/lib/charts/bar-chart";
import { usePaletteAccent } from "@/lib/charts/use-palette-accent";
import { percentageFormatter, formatterFor, type ValueFormatKind } from "@/lib/format";

/**
 * Chart/table toggle + "Enlarge" wrapper around a figure's data. Keeps the
 * inline view compact and moves the enlarged figure into a shared <Modal>,
 * both driven by the same view state so switching stays in sync.
 *
 * `valueFormat` is a named kind (not a function): the figures that render
 * this are Server Components, and functions can't cross the Server -> Client
 * Component boundary, so the formatter is resolved locally instead.
 */
export function FigureView({
  data,
  title,
  caption,
  xLabel,
  yLabel,
  valueSuffix,
  valueFormat,
  preserveOrder = false,
  hoveredGeoCode,
  onHoverGeoCode,
  tableKind,
}: {
  data: BarDatum[];
  /** Use the supplied category sequence in chart and default table view. */
  preserveOrder?: boolean;
  /** Modal title. */
  title: string;
  /** WPSAR-style Person/Place/Time line shown in the enlarged modal —
   * matches the same caption already shown on the figure's FigureCard. */
  caption?: string;
  xLabel?: string;
  yLabel?: string;
  valueSuffix?: string;
  valueFormat?: ValueFormatKind;
  /** Forwarded to the table view for the map <-> ranked-list linked hover
   * (E0.4). Only the table half reflects it; the chart keeps its own hover. */
  hoveredGeoCode?: string | null;
  onHoverGeoCode?: (code: string | null) => void;
  /** Overrides the table's columns. "amount" keeps one value column, for values that are not
   * shares of a total (rates per population, overlapping groups). */
  tableKind?: "count" | "percent" | "amount";
}) {
  const [mode, setMode] = useState<ViewMode>("chart");
  const [enlarged, setEnlarged] = useState(false);
  // Default the bar color to the live palette accent so the chart tracks the
  // appearance setting; an explicit swatch pick (below) overrides it.
  const paletteAccent = usePaletteAccent();
  const [override, setOverride] = useState<string | null>(null);
  const color = override ?? paletteAccent;

  const percent = valueFormat === "percent" || valueSuffix === "%";
  const format = percent
    ? percentageFormatter(data.map((d) => d.value))
    : formatterFor(valueFormat);
  const suffix = percent ? "" : valueSuffix;
  const tableFormat = (n: number) => `${format(n)}${suffix ?? ""}`;
  // "amount" (e.g. peso averages) can't be turned into a "% of total" — the
  // honorarium-amount figure's averages aren't additive across payer levels —
  // so that table keeps a single sortable value column instead of No./%.
  const valueKind: "count" | "percent" | "amount" =
    tableKind ??
    (valueFormat === "peso"
      ? "amount"
      : valueFormat === "percent" || valueSuffix === "%"
        ? "percent"
        : "count");

  return (
    <div>
      <div className="mb-2 flex items-center justify-between gap-3">
        <ViewToggle value={mode} onChange={setMode} />
        <button
          type="button"
          onClick={() => setEnlarged(true)}
          className="text-xs text-muted underline-offset-2 hover:text-accent hover:underline"
        >
          Enlarge ⤢
        </button>
      </div>

      {mode === "chart" ? (
        <BarChartClient
          data={data}
          preserveOrder={preserveOrder}
          xLabel={xLabel}
          yLabel={yLabel}
          valueSuffix={suffix}
          valueFormat={format}
          fill={color}
        />
      ) : (
        <FigureTable
          data={data}
          preserveOrder={preserveOrder}
          labelHeader={yLabel ?? "Category"}
          valueHeader={xLabel ?? "Value"}
          valueFormatter={tableFormat}
          valueKind={valueKind}
          hoveredGeoCode={hoveredGeoCode}
          onHoverGeoCode={onHoverGeoCode}
        />
      )}

      <Modal open={enlarged} onClose={() => setEnlarged(false)} title={title} caption={caption}>
        <div className="mb-3 flex shrink-0 items-center justify-between gap-3">
          <ViewToggle value={mode} onChange={setMode} />
          {mode === "chart" && <ColorSwatches value={color} onChange={setOverride} />}
        </div>
        {mode === "chart" ? (
          <div className="flex flex-1 items-center justify-center">
            <BarChartClient
              data={data}
              preserveOrder={preserveOrder}
              xLabel={xLabel}
              yLabel={yLabel}
              valueSuffix={suffix}
              valueFormat={format}
              barHeight={56}
              fill={color}
            />
          </div>
        ) : (
          <FigureTable
            data={data}
            preserveOrder={preserveOrder}
            labelHeader={yLabel ?? "Category"}
            valueHeader={xLabel ?? "Value"}
            valueFormatter={tableFormat}
            valueKind={valueKind}
          />
        )}
      </Modal>
    </div>
  );
}
