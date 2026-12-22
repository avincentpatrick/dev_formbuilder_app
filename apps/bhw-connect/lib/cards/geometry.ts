/** Small static maps from the site's own boundary files. No map library, no tiles, no outside request. */
type Ring = number[][];
export type ShapeFeature = {
  properties: { geo_code?: string } | null;
  geometry: { type: string; coordinates: unknown } | null;
};
export type DrawnShape = { code: string; d: string };
export type Drawing = { width: number; height: number; shapes: DrawnShape[] };

function rings(feature: ShapeFeature): Ring[] {
  const geometry = feature.geometry;
  if (geometry?.type === "Polygon") return geometry.coordinates as Ring[];
  if (geometry?.type === "MultiPolygon") return (geometry.coordinates as Ring[][]).flat();
  return [];
}

/** Equirectangular, scaled at the middle latitude: true enough for a country this close to the equator. */
export function drawShapes(features: readonly ShapeFeature[], width = 600): Drawing {
  const drawn = features.flatMap((feature) => {
    const code = feature.properties?.geo_code;
    const parts = rings(feature);
    return code && parts.length ? [{ code, parts }] : [];
  });
  let [west, south, east, north] = [Infinity, Infinity, -Infinity, -Infinity];
  for (const { parts } of drawn)
    for (const ring of parts)
      for (const [x, y] of ring) {
        west = Math.min(west, x);
        east = Math.max(east, x);
        south = Math.min(south, y);
        north = Math.max(north, y);
      }
  if (!drawn.length || east <= west || north <= south) return { width, height: 0, shapes: [] };
  const squeeze = Math.cos((((south + north) / 2) * Math.PI) / 180);
  const scale = width / ((east - west) * squeeze);
  const at = ([x, y]: number[]) =>
    `${((x - west) * squeeze * scale).toFixed(1)} ${((north - y) * scale).toFixed(1)}`;
  return {
    width,
    height: Math.ceil((north - south) * scale),
    shapes: drawn.map(({ code, parts }) => ({
      code,
      d: parts.map((ring) => `M${ring.map(at).join("L")}Z`).join(""),
    })),
  };
}
