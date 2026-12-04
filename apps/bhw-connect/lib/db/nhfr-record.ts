import "server-only";
import { cache } from "react";
import { createSupabaseServerClient } from "./supabase";
import { DATASET_SLUGS } from "./dataset";
import type { NhfrFacility } from "./nhfr";
export type NhfrRecord = { facility: NhfrFacility; citymunCode: string; snapshot: string };
export type NhfrRecordRead =
  { state: "available"; value: NhfrRecord } | { state: "missing" | "failed" };

/** Exact accepted snapshot + full code, using the existing public list projection. */
export const readNhfrRecord = cache(
  async (snapshot: string, code: string): Promise<NhfrRecordRead> => {
    if (snapshot !== DATASET_SLUGS.nhfr || !/^[A-Za-z0-9_-]{1,100}$/.test(code))
      return { state: "missing" };
    try {
      const client = createSupabaseServerClient();
      const dataset = await client
        .from("dim_dataset")
        .select("dataset_id")
        .eq("slug", snapshot)
        .eq("status", "published")
        .maybeSingle();
      if (dataset.error) return { state: "failed" };
      if (!dataset.data) return { state: "missing" };
      const { data, error } = await client
        .from("fact_nhfr_facility")
        .select(
          "facility_code, facility_name, facility_type, ownership_major, ownership_sub, geo_code, barangay_geo_code, source_barangay_name, bed_capacity, licensing_status",
        )
        .eq("dataset_id", dataset.data.dataset_id)
        .eq("facility_code", code)
        .maybeSingle();
      if (error) return { state: "failed" };
      if (!data) return { state: "missing" };
      if (data.facility_code !== code || !/^\d{7}$/.test(data.geo_code)) return { state: "failed" };
      return {
        state: "available",
        value: {
          snapshot,
          citymunCode: data.geo_code,
          facility: {
            facilityCode: data.facility_code,
            facilityName: data.facility_name,
            facilityType: data.facility_type,
            ownershipMajor: data.ownership_major,
            ownershipSub: data.ownership_sub,
            barangayName: data.source_barangay_name,
            barangayGeoCode: data.barangay_geo_code,
            bedCapacity: data.bed_capacity,
            licensingStatus: data.licensing_status,
          },
        },
      };
    } catch {
      return { state: "failed" };
    }
  },
);
