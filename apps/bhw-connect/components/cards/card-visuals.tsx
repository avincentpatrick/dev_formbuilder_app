"use client";

import { useEffect, useState } from "react";
import { Modal } from "@/components/ui/modal";
import { withBasePath } from "@/lib/base-path";
import type { DrawnChart } from "@/lib/cards/draw";
import { CARD_EXPORT_FORMATS, cardExportPath } from "@/lib/cards/links";
import type { CardFigure, CardId, CardReading } from "@/lib/cards/types";
import type { CatalogSelection } from "@/lib/catalog/types";
import { BUTTON, FigureTable } from "./card-figure";

type View = "chart" | "table";
const LONG = 40;

/**
 * The drawing is hidden from a screen reader, which reads the figure's table instead: the same numbers,
 * with their headings. The markup is made by lib/cards/chart-svg.ts, which escapes every word.
 */
function Chart({ chart, figure }: { chart: DrawnChart; figure: CardFigure }) {
  return (
    <>
      <p className="text-sm text-muted">{chart.about}</p>
      <div
        aria-hidden="true"
        data-testid="card-chart"
        className="mt-4 text-foreground [&_svg]:font-sans"
      >
        <div className="hidden lg:block" dangerouslySetInnerHTML={{ __html: chart.wide }} />
        <div className="max-w-md lg:hidden" dangerouslySetInnerHTML={{ __html: chart.narrow }} />
      </div>
      {figure.rows.length <= LONG && (
        <div className="sr-only">
          <FigureTable figure={figure} focusable={false} />
        </div>
      )}
    </>
  );
}

/** A long list stays folded on the page, in both views. */
function Rows({ figure }: { figure: CardFigure }) {
  return figure.rows.length > LONG ? (
    <details className="mt-4 text-sm">
      <summary className="cursor-pointer font-medium">
        Show all {figure.rows.length.toLocaleString("en-PH")} rows
      </summary>
      <div className="mt-3">
        <FigureTable figure={figure} />
      </div>
    </details>
  ) : (
    <FigureTable figure={figure} />
  );
}

function Body({ figure, chart, view }: { figure: CardFigure; chart?: DrawnChart; view: View }) {
  const drawn = view === "chart" ? chart : undefined;
  return (
    <>
      <p className="text-base font-semibold">{figure.takeaway}</p>
      <div className="relative mt-3">
        {drawn && <Chart chart={drawn} figure={figure} />}
        {(!drawn || figure.rows.length > LONG) && <Rows figure={figure} />}
      </div>
    </>
  );
}

function FigureCard({
  figure,
  chart,
  card,
  selection,
}: {
  figure: CardFigure;
  chart?: DrawnChart;
  card: CardId;
  selection: CatalogSelection;
}) {
  const [mode, setMode] = useState<"inline" | "maximize" | "present">("inline");
  const [view, setView] = useState<View>(chart ? "chart" : "table");
  const body = <Body figure={figure} chart={chart} view={view} />;
  const notes = chart && view === "chart" ? chart.notes : figure.notes;
  return (
    <section
      aria-labelledby={`${card}-${figure.id}`}
      data-testid={`card-figure-${figure.id}`}
      className="min-w-0 rounded-lg border border-border bg-background p-4 sm:p-6"
    >
      <h3 id={`${card}-${figure.id}`} className="text-lg font-semibold tracking-tight">
        {figure.question}
      </h3>
      <p className="mb-4 text-xs text-muted">{figure.caption}</p>
      {chart && (
        <div role="group" aria-label={`View: ${figure.question}`} className="mb-4 flex gap-2">
          {(["chart", "table"] as const).map((v) => (
            <button
              key={v}
              type="button"
              aria-pressed={view === v}
              className={`${BUTTON} ${view === v ? "border-accent bg-surface" : ""}`}
              onClick={() => setView(v)}
            >
              {v === "chart" ? "Chart" : "Table"}
            </button>
          ))}
        </div>
      )}
      {body}
      <div className="mt-4 flex flex-wrap items-center gap-2">
        <button type="button" className={BUTTON} onClick={() => setMode("maximize")}>
          Maximize
        </button>
        <button type="button" className={BUTTON} onClick={() => setMode("present")}>
          Present
        </button>
        <details className="text-sm">
          <summary className={`${BUTTON} cursor-pointer`}>Export</summary>
          <ul className="mt-2 flex flex-wrap gap-3">
            {CARD_EXPORT_FORMATS.map((format) => (
              <li key={format}>
                <a
                  className="underline underline-offset-4"
                  href={withBasePath(
                    cardExportPath(
                      selection,
                      card,
                      figure.id,
                      format,
                      view === "chart" ? "chart" : undefined,
                    ),
                  )}
                >
                  {format.toUpperCase()}
                </a>
              </li>
            ))}
          </ul>
        </details>
      </div>
      {notes.length > 0 && (
        <details className="mt-4 text-sm text-muted">
          <summary className="cursor-pointer font-medium">About this figure</summary>
          <div className="mt-2 space-y-2">
            {notes.map((note) => (
              <p key={note}>{note}</p>
            ))}
          </div>
        </details>
      )}
      <Modal
        open={mode !== "inline"}
        onClose={() => setMode("inline")}
        title={figure.question}
        caption={figure.caption}
        fullScreen={mode === "present"}
      >
        {mode !== "inline" && (
          <div className={mode === "present" ? "mx-auto my-auto w-full max-w-6xl text-lg" : ""}>
            {body}
          </div>
        )}
      </Modal>
    </section>
  );
}

type Props = {
  title: string;
  place: string;
  sentence: string | null;
  headlines: CardReading["headlines"];
  figures: readonly CardFigure[];
  charts: Readonly<Record<string, DrawnChart>>;
  card: CardId;
  selection: CatalogSelection;
};

/** Every figure of the card in one full-screen run, after an opening slide with its main sentence. */
function Deck({ title, place, sentence, headlines, figures, charts }: Props) {
  const [at, setAt] = useState<number | null>(null);
  const open = at !== null;
  const last = figures.length;
  useEffect(() => {
    if (!open) return;
    const onKey = (event: KeyboardEvent) => {
      const step = event.key === "ArrowRight" ? 1 : event.key === "ArrowLeft" ? -1 : 0;
      const on = event.target as HTMLElement | null;
      // A wide table that has the keyboard keeps its own arrow keys.
      if (
        !step ||
        (on && on.scrollWidth > on.clientWidth && on.tabIndex === 0 && on.tagName === "DIV")
      )
        return;
      setAt((n) => (n === null ? n : Math.min(last, Math.max(0, n + step))));
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [open, last]);
  const figure = at ? figures[at - 1] : undefined;
  const move = (step: number) => setAt((n) => Math.min(last, Math.max(0, (n ?? 0) + step)));
  return (
    <>
      <button type="button" className={BUTTON} onClick={() => setAt(0)}>
        Present all figures
      </button>
      <Modal
        open={open}
        onClose={() => setAt(null)}
        title={figure?.question ?? `${title}: ${place}`}
        caption={
          figure &&
          [title, ...(figure.caption.startsWith(place) ? [] : [place]), figure.caption].join(" · ")
        }
        fullScreen
      >
        {open && (
          <>
            <div
              key={at}
              data-testid="card-slide"
              className="mx-auto my-auto w-full max-w-6xl py-4 text-lg"
            >
              {figure ? (
                <Body
                  figure={figure}
                  chart={charts[figure.id]}
                  view={charts[figure.id] ? "chart" : "table"}
                />
              ) : (
                <>
                  <p className="text-2xl font-semibold sm:text-3xl">{sentence}</p>
                  <dl className="mt-8 grid gap-6 sm:grid-cols-3">
                    {headlines.map((headline) => (
                      <div key={headline.label}>
                        <dt className="text-sm text-muted">{headline.label}</dt>
                        <dd className="mt-1 text-3xl font-semibold">{headline.value}</dd>
                        {headline.note && (
                          <dd className="mt-1 text-sm text-muted">{headline.note}</dd>
                        )}
                      </div>
                    ))}
                  </dl>
                </>
              )}
            </div>
            <div className="mx-auto flex w-full max-w-6xl items-center justify-between gap-3 border-t border-border pt-3">
              <button
                type="button"
                className={`${BUTTON} aria-disabled:opacity-50`}
                aria-disabled={at === 0}
                onClick={() => move(-1)}
              >
                Previous
              </button>
              <p role="status" className="text-sm text-muted">
                {at + 1} of {last + 1}
              </p>
              <button
                type="button"
                className={`${BUTTON} aria-disabled:opacity-50`}
                aria-disabled={at === last}
                onClick={() => move(1)}
              >
                Next
              </button>
            </div>
          </>
        )}
      </Modal>
    </>
  );
}

export function CardVisuals(props: Props) {
  if (!props.figures.length) return null;
  return (
    <>
      <Deck {...props} />
      {props.figures.map((figure) => (
        <FigureCard
          key={figure.id}
          figure={figure}
          chart={props.charts[figure.id]}
          card={props.card}
          selection={props.selection}
        />
      ))}
    </>
  );
}
