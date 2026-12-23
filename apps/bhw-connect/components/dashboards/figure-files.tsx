import type { ReactNode } from "react";
import { PresentationSlide } from "@/components/present/presentation-slide";
import { withBasePath } from "@/lib/base-path";
import {
  DASHBOARD_FORMATS,
  dashboardExportPath,
  type DashboardFigureRef,
} from "@/lib/exports/dashboard-links";

/** Under a figure: what it shows, in words that stay with it on a slide, and its files. */
export function FigureFiles({
  figure,
  name,
  caption,
  note,
}: {
  figure: DashboardFigureRef;
  /** Tells one figure's files from another's to someone hearing the links. */
  name: string;
  caption: string;
  note?: string | false;
}) {
  return (
    <div className="mt-3 space-y-1 text-sm text-muted">
      <p>{caption}</p>
      {note && <p>{note}</p>}
      <ul aria-label={`Download ${name}`} className="flex flex-wrap items-center gap-x-4 gap-y-2">
        <li aria-hidden="true">Download</li>
        {DASHBOARD_FORMATS.map((format) => (
          <li key={format}>
            <a
              className="inline-block py-1 underline underline-offset-4 hover:text-accent"
              href={withBasePath(dashboardExportPath(figure, format))}
            >
              {format.toUpperCase()}
            </a>
          </li>
        ))}
      </ul>
    </div>
  );
}

/** A slide while the switch is on; exactly its children while it is off. */
export function VisualSlide({
  on,
  id,
  title,
  children,
}: {
  on: boolean;
  id: string;
  title: string;
  children: ReactNode;
}) {
  return on ? (
    <PresentationSlide id={id} title={title}>
      {children}
    </PresentationSlide>
  ) : (
    children
  );
}
