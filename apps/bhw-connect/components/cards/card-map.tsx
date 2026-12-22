"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { withBasePath } from "@/lib/base-path";
import { TONE_COLORS } from "@/lib/cards/format";
import { drawShapes, type Drawing, type ShapeFeature } from "@/lib/cards/geometry";
import { CARD_MAP_ANCHOR } from "@/lib/cards/links";
import type { CardMap } from "@/lib/cards/types";
import { BOUNDARY_CREDIT } from "@/lib/maps/boundary-credit";

/** Every place on the map is also in the list, with its result in words. */
export function CardMapView({
  map,
  fullMapHref,
  full = false,
}: {
  map: CardMap;
  fullMapHref?: string;
  /** On a page of its own: a larger drawing, with the list open. */
  full?: boolean;
}) {
  const files = map.shapes.join("|");
  const [loaded, setLoaded] = useState<{ files: string; drawing: Drawing | null } | null>(null);
  useEffect(() => {
    let current = true;
    Promise.all(
      files.split("|").map(async (file) => {
        const response = await fetch(withBasePath(`/geo/${file}`));
        if (!response.ok) throw new Error("Boundaries unavailable");
        return ((await response.json()) as { features: ShapeFeature[] }).features;
      }),
    ).then(
      (sets) => current && setLoaded({ files, drawing: drawShapes(sets.flat()) }),
      () => current && setLoaded({ files, drawing: null }),
    );
    return () => {
      current = false;
    };
  }, [files]);
  const ready = loaded?.files === files ? loaded : null;
  const [chosen, setChosen] = useState(map.layers[0].key);
  const layer = map.layers.find((l) => l.key === chosen) ?? map.layers[0];
  const groups = new Map(layer.groups.map((group) => [group.key, group]));
  const places = map.places.flatMap((place) => {
    const result = layer.results[place.code];
    const group = result && groups.get(result.group);
    return group ? [{ ...place, group, text: result.text ?? group.label }] : [];
  });
  const byShape = new Map(places.map((place) => [place.shape ?? place.code, place]));
  return (
    <section
      id={CARD_MAP_ANCHOR}
      aria-labelledby="card-map-title"
      data-testid="card-map"
      className="min-w-0 scroll-mt-6 rounded-lg border border-border bg-background p-4 sm:p-6"
    >
      <h3 id="card-map-title" className="text-lg font-semibold tracking-tight">
        {map.question}
      </h3>
      {map.layers.length > 1 && (
        <label className="mt-3 block text-sm font-medium">
          Show on the map
          <select
            value={layer.key}
            onChange={(event) => setChosen(event.target.value)}
            className="mt-1 block w-full max-w-xl rounded-md border border-border bg-background px-3 py-2"
          >
            {map.layers.map((l) => (
              <option key={l.key} value={l.key}>
                {l.label}
              </option>
            ))}
          </select>
        </label>
      )}
      <p className="mt-2 text-base font-semibold" aria-live="polite">
        {layer.takeaway}
      </p>
      <div className={`mt-4 grid gap-6 ${full ? "lg:grid-cols-[2fr_1fr]" : "lg:grid-cols-2"}`}>
        <div className="min-w-0">
          {ready?.drawing?.height ? (
            <svg
              viewBox={`0 0 ${ready.drawing.width} ${ready.drawing.height}`}
              role="img"
              aria-label={`${map.question} ${layer.takeaway} The list beside the map gives every place.`}
              className={`${full ? "max-h-[80vh]" : "max-h-[36rem]"} w-full`}
            >
              {ready.drawing.shapes.map((shape, i) => (
                <path
                  key={`${shape.code}-${i}`}
                  d={shape.d}
                  fill={
                    byShape.has(shape.code)
                      ? TONE_COLORS[byShape.get(shape.code)!.group.tone]
                      : "#ffffff"
                  }
                  stroke="#57616a"
                  strokeWidth={0.6}
                  fillRule="evenodd"
                >
                  <title>
                    {byShape.has(shape.code)
                      ? `${byShape.get(shape.code)!.name}: ${byShape.get(shape.code)!.text}`
                      : "No result is shown for this area"}
                  </title>
                </path>
              ))}
            </svg>
          ) : (
            <p role="status" className="rounded border border-border bg-surface p-4 text-sm">
              {ready
                ? "The boundaries could not be drawn. The list has every result."
                : "Loading the boundaries. The list has every result."}
            </p>
          )}
          {fullMapHref && (
            <Link
              prefetch={false}
              href={fullMapHref}
              className="mt-2 block text-sm font-semibold text-accent underline underline-offset-4"
            >
              Open full map →
            </Link>
          )}
          <p className="mt-2 text-xs text-muted">
            Boundaries: {BOUNDARY_CREDIT.attribution},{" "}
            <a href={BOUNDARY_CREDIT.licenseUrl} className="underline">
              {BOUNDARY_CREDIT.license}
            </a>
          </p>
        </div>
        <div className="min-w-0">
          <h4 className="text-sm font-semibold">What the colours mean</h4>
          <ul className="mt-2 space-y-2 text-sm">
            {layer.groups.map((group) => {
              const n = places.filter((place) => place.group === group).length;
              return (
                <li key={group.key} className="flex items-start gap-2">
                  <span
                    aria-hidden="true"
                    className="mt-1 h-4 w-4 shrink-0 rounded-sm border border-border"
                    style={{ background: TONE_COLORS[group.tone] }}
                  />
                  <span>
                    {group.label}: {n.toLocaleString("en-PH")}
                  </span>
                </li>
              );
            })}
          </ul>
          <details className="mt-4 text-sm" open={full || undefined}>
            <summary className="cursor-pointer font-medium">List every place</summary>
            <ul
              className="mt-2 max-h-96 space-y-1 overflow-y-auto"
              tabIndex={0}
              aria-label="Every place on the map"
            >
              {places.map((place) => (
                <li key={place.code}>
                  <strong className="font-medium">{place.name}</strong>: {place.text}
                </li>
              ))}
            </ul>
          </details>
          {map.notes.map((note) => (
            <p key={note} className="mt-3 text-xs text-muted">
              {note}
            </p>
          ))}
        </div>
      </div>
    </section>
  );
}
