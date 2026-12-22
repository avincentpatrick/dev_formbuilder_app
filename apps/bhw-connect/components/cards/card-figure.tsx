"use client";

import { useState } from "react";
import { Modal } from "@/components/ui/modal";
import { withBasePath } from "@/lib/base-path";
import type { CatalogSelection } from "@/lib/catalog/types";
import { cellText, TONE_COLORS } from "@/lib/cards/format";
import { CARD_EXPORT_FORMATS, cardExportPath } from "@/lib/cards/links";
import type { CardFigure, CardId } from "@/lib/cards/types";

export const BUTTON =
  "rounded-md border border-border px-3 py-1.5 text-sm font-medium hover:border-accent focus-visible:outline-2 focus-visible:outline-accent";

function Bar({ row }: { row: CardFigure["rows"][number] }) {
  if (!row.bar) return null;
  const clamp = (n: number) => Math.min(100, Math.max(0, n));
  return (
    <span aria-hidden="true" className="relative mt-2 block h-3 rounded-sm bg-surface">
      <span
        className="block h-3 rounded-sm"
        style={{ width: `${clamp(row.bar.share)}%`, background: TONE_COLORS[row.tone ?? "good"] }}
      />
      {row.bar.target !== undefined && (
        <span
          className="absolute -top-1 h-5 w-0.5 bg-foreground"
          style={{ left: `calc(${clamp(row.bar.target)}% - 1px)` }}
        />
      )}
    </span>
  );
}

/** A real table at every size; the bars repeat what the cells already say. */
export function FigureTable({
  figure,
  focusable = true,
}: {
  figure: CardFigure;
  /** False where only a screen reader meets the table, so the keyboard never stops on it unseen. */
  focusable?: boolean;
}) {
  const columns = figure.columns.filter((column) => !column.exportOnly);
  const groups = [...new Set(figure.rows.map((row) => row.group ?? ""))];
  return (
    <div
      className={focusable ? "overflow-x-auto" : undefined}
      role="region"
      aria-label={`${figure.question} Table`}
      tabIndex={focusable ? 0 : undefined}
    >
      <table className="w-full text-left text-sm">
        <caption className="sr-only">
          {figure.question} {figure.caption}
        </caption>
        <thead>
          <tr className="border-b border-border">
            <th scope="col" className="py-2 pr-4 font-medium">
              <span className="sr-only">Item</span>
            </th>
            {columns.map((column) => (
              <th key={column.key} scope="col" className="px-2 py-2 font-medium sm:px-3">
                {column.label}
              </th>
            ))}
          </tr>
        </thead>
        {groups.map((group) => (
          <tbody key={group}>
            {group && (
              <tr>
                <th
                  scope="colgroup"
                  colSpan={columns.length + 1}
                  className="pt-5 pb-1 text-sm font-semibold"
                >
                  {group}
                </th>
              </tr>
            )}
            {figure.rows
              .filter((row) => (row.group ?? "") === group)
              .map((row) => (
                <tr key={row.id} className="border-b border-border align-top">
                  <th scope="row" className="min-w-32 py-3 pr-2 sm:min-w-48 sm:pr-4 font-medium">
                    {row.label}
                    <Bar row={row} />
                    {row.note && (
                      <span className="mt-1 block text-xs font-normal text-muted">{row.note}</span>
                    )}
                  </th>
                  {columns.map((column) => (
                    <td key={column.key} className="px-2 py-3 tabular-nums sm:px-3">
                      {cellText(row.cells[column.key], column)}
                    </td>
                  ))}
                </tr>
              ))}
          </tbody>
        ))}
      </table>
    </div>
  );
}

export function CardFigureView({
  figure,
  card,
  selection,
}: {
  figure: CardFigure;
  card: CardId;
  selection: CatalogSelection;
}) {
  const [mode, setMode] = useState<"inline" | "maximize" | "present">("inline");
  const table = <FigureTable figure={figure} />;
  const long = figure.rows.length > 40;
  const takeaway = <p className="text-base font-semibold">{figure.takeaway}</p>;
  const body = (
    <>
      {takeaway}
      <div className="mt-4">{table}</div>
    </>
  );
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
      {long ? (
        <>
          {takeaway}
          <details className="mt-4 text-sm">
            <summary className="cursor-pointer font-medium">
              Show all {figure.rows.length.toLocaleString("en-PH")} rows
            </summary>
            <div className="mt-3">{table}</div>
          </details>
        </>
      ) : (
        body
      )}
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
                  href={withBasePath(cardExportPath(selection, card, figure.id, format))}
                >
                  {format.toUpperCase()}
                </a>
              </li>
            ))}
          </ul>
        </details>
      </div>
      {figure.notes.length > 0 && (
        <details className="mt-4 text-sm text-muted">
          <summary className="cursor-pointer font-medium">About this figure</summary>
          <div className="mt-2 space-y-2">
            {figure.notes.map((note) => (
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
