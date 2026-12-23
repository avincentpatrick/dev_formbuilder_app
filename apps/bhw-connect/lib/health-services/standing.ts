import "server-only";
import { cache } from "react";
import {
  getFhsisArea,
  getFhsisScorecard,
  type FhsisArea,
  type FhsisAreaRow,
  type FhsisIndicator,
} from "@/lib/db/fhsis";
import { getGeoAncestors, type GeoOption } from "@/lib/db/geo";
import { NATIONAL_GEO_CODE, type GeoLevel } from "@/lib/filters/schema";

export type LargerArea = GeoOption & { area: FhsisArea | null };
export type FhsisStanding = {
  /** The areas this one sits in, nearest first; the Philippines is always the last. None at the top. */
  larger: LargerArea[];
  /** The areas beside this one under the nearest larger area, itself included; at the top, the regions. */
  siblings: FhsisAreaRow[] | null;
};

const philippines: GeoOption = {
  geoCode: NATIONAL_GEO_CODE,
  geoLevel: "national",
  geoName: "Philippines",
  incomeClass: null,
};

/** What the page and its files compare an area with, read once in a request. */
export const getFhsisStanding = cache(
  async (geoCode: string, geoLevel: GeoLevel): Promise<FhsisStanding> => {
    if (geoLevel === "national")
      return { larger: [], siblings: await getFhsisScorecard(geoCode, geoLevel) };
    const ancestors = await getGeoAncestors(geoCode, geoLevel);
    const geos = [ancestors.province, ancestors.region].filter(
      (geo): geo is GeoOption => !!geo && geo.geoCode !== geoCode,
    );
    geos.push(philippines);
    const [siblings, ...areas] = await Promise.all([
      getFhsisScorecard(geos[0].geoCode, geos[0].geoLevel),
      ...geos.map((geo) => getFhsisArea(geo.geoCode, geo.geoLevel)),
    ]);
    return { larger: geos.map((geo, i) => ({ ...geo, area: areas[i] })), siblings };
  },
);

export const measureOf = (
  area: { indicators: FhsisIndicator[] } | null,
  key: string,
): FhsisIndicator | undefined => area?.indicators.find((i) => i.indicator_key === key);
