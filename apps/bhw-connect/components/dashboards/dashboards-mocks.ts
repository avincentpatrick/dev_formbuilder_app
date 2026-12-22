/** The readers both dashboard tests replace: made-up data in, the real pages out. */
import { vi } from "vitest";
import {
  DEFINITIONS,
  madeUpArea,
  madeUpBreakdowns,
  madeUpChildren,
  madeUpReconciliation,
  madeUpUucChildren,
  madeUpUucCounts,
} from "./made-up-dashboards";
import type { GeoLevel } from "@/lib/filters/schema";
import { UUC_EDITIONS } from "@/lib/uuc-phc/editions";

vi.mock("next/navigation", () => ({
  usePathname: () => "/",
  useRouter: () => ({ push: () => undefined }),
  useSearchParams: () => new URLSearchParams(),
}));
vi.mock("@/lib/db/fhsis", async (original) => ({
  ...(await original<object>()),
  getFhsisDefinitions: async () => DEFINITIONS,
  getFhsisArea: async (code: string, level: GeoLevel) => madeUpArea(code, level),
  getFhsisChildren: async (_: string, level: GeoLevel, key = "fic") => madeUpChildren(level, key),
  getFhsisReconciliation: async () => madeUpReconciliation(),
  getFhsisBreakdowns: async () => madeUpBreakdowns(),
}));
vi.mock("@/lib/db/indicators", async (original) => ({
  ...(await original<object>()),
  getBhwCounts: async () => ({ nTotal: 300 }),
}));
vi.mock("@/lib/db/uuc-phc", async (original) => ({
  ...(await original<object>()),
  getUucPhcCounts: async () => madeUpUucCounts(),
  getUucPhcChildren: async () => madeUpUucChildren(),
}));
vi.mock("@/lib/db/uuc-phc-edition", () => ({
  getAvailableUucEditions: async () => UUC_EDITIONS,
  resolveUucEdition: async (params?: Promise<{ edition?: string }>) => {
    const year = (await params)?.edition;
    return {
      edition: UUC_EDITIONS.find((e) => e.year === year) ?? UUC_EDITIONS[0],
      defaultEdition: UUC_EDITIONS[0],
      available: UUC_EDITIONS,
    };
  },
}));
