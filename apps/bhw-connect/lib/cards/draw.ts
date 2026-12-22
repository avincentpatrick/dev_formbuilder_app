import { drawChart, NARROW, WIDE } from "./chart-svg";
import { cardChart, chartNotes } from "./charts";
import type { CardFigure, CardId } from "./types";

/** A chart as the page receives it: finished markup in two widths, so no chart code is sent. */
export type DrawnChart = { about: string; notes: string[]; wide: string; narrow: string };

export function drawCard(card: CardId, figures: readonly CardFigure[]): Record<string, DrawnChart> {
  return Object.fromEntries(
    figures.flatMap((figure) => {
      const chart = cardChart(card, figure, figures);
      return chart
        ? [
            [
              figure.id,
              {
                about: chart.about,
                notes: chartNotes(figure),
                wide: drawChart(chart, WIDE).svg,
                narrow: drawChart(chart, NARROW).svg,
              },
            ],
          ]
        : [];
    }),
  );
}
