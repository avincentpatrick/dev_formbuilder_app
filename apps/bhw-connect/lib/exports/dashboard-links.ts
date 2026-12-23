import type { GeoLevel } from "@/lib/filters/schema";

export const DASHBOARD_FORMATS = ["csv", "xlsx", "png", "svg", "pdf", "pptx"] as const;
export type DashboardFormat = (typeof DASHBOARD_FORMATS)[number];

/** Which figure of which page, read again from the address when its file is asked for. */
export type DashboardFigureRef =
  | { figure: "fhsis-areas"; geoLevel: GeoLevel; geoCode: string; indicator: string }
  | { figure: "fhsis-breakdown"; geoLevel: GeoLevel; geoCode: string; indicator: string }
  | { figure: "fhsis-program"; geoLevel: GeoLevel; geoCode: string; program: string; unit: string }
  | { figure: "fhsis-workforce"; geoLevel: GeoLevel; geoCode: string }
  | { figure: "uuc-regions"; edition: string }
  | FhsisAnalyticsRef;
/** The figures of the Health services layout behind BHW_ANALYTICS_FHSIS (docs/ANALYTICS_VISUALS.md). */
export type FhsisAnalyticsRef =
  | { figure: "fhsis-headlines"; geoLevel: GeoLevel; geoCode: string }
  | { figure: "fhsis-scorecard"; geoLevel: GeoLevel; geoCode: string; indicator: string }
  | { figure: "fhsis-dots"; geoLevel: GeoLevel; geoCode: string; program: string }
  | { figure: "fhsis-counts"; geoLevel: GeoLevel; geoCode: string; program: string }
  | { figure: "fhsis-causes"; geoLevel: GeoLevel; geoCode: string }
  | { figure: "fhsis-ages"; geoLevel: GeoLevel; geoCode: string; indicator: string }
  | { figure: "fhsis-groups"; geoLevel: GeoLevel; geoCode: string; indicator: string }
  | { figure: "fhsis-spread"; geoLevel: GeoLevel; geoCode: string; indicator: string }
  | { figure: "fhsis-staff"; geoLevel: GeoLevel; geoCode: string };

export const dashboardExportPath = (ref: DashboardFigureRef, format: DashboardFormat) =>
  `/api/export/dashboard?${new URLSearchParams({ ...ref, format })}`;
