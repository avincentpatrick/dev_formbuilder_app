import { counted } from "./format";
import { LHS_CHARACTERISTICS, LHS_LEVELS, LHS_YEAR } from "./lhs-ml";
import type { CardFigure, CardMap, CardReading } from "./types";

export type LhsSystem = {
  id: number;
  system_name: string;
  system_type: "province" | "city";
  geo_code: string | null;
  node_code: string | null;
  region_code: string;
  form_status: "level" | "not_stated" | "no_form";
  maturity_level: "functional" | "organizational" | "preparatory" | "ongoing" | null;
  boundary_note: string | null;
};
export type LhsStep = {
  characteristic_no: number;
  preparatory: boolean;
  organizational: boolean;
  functional: boolean;
};
export type LhsStepCount = {
  characteristic_no: number;
  n_systems: number;
  n_preparatory: number;
  n_organizational: number;
  n_functional: number;
};
type Reading = Omit<CardReading, "source">;

const groupOf = (s: LhsSystem) =>
  LHS_LEVELS.find((level) => level.key === (s.maturity_level ?? s.form_status))!;
const systemsWord = (n: number) => counted(n, "system", "systems");
const DEFINITION =
  "A system is a whole province, or a highly urbanized or independent component city, registered as a Universal Health Care integration site.";
const WEAKEST = "The weakest of ten characteristics decides the level.";

function levelFigure(systems: readonly LhsSystem[], areaText: string): CardFigure {
  const top = LHS_LEVELS.slice(0, 4)
    .map((level) => ({ level, n: systems.filter((s) => groupOf(s) === level).length }))
    .sort((a, b) => b.n - a.n)[0];
  return {
    id: "levels",
    question: "How many local health systems are at each level?",
    caption: `Registered province-wide and city-wide health systems · fiscal year ${LHS_YEAR}`,
    takeaway: top.n
      ? `The largest group ${areaText} is “${top.level.label}”, with ${systemsWord(top.n)} of ${systems.length}.`
      : `No registered system ${areaText} has a level for ${LHS_YEAR}.`,
    columns: [
      { key: "n", label: "Systems" },
      { key: "share", label: "Share of registered systems", unit: "%" },
    ],
    rows: LHS_LEVELS.map((level) => {
      const n = systems.filter((s) => groupOf(s) === level).length;
      const share = (n / systems.length) * 100;
      return {
        id: level.key,
        label: level.label,
        tone: level.tone,
        cells: { n, share },
        bar: { share },
      };
    }),
    notes: [
      DEFINITION,
      WEAKEST,
      "“No form” means that no form was recorded for the year, never the lowest level.",
    ],
  };
}

function listFigure(
  systems: readonly LhsSystem[],
  regions: ReadonlyMap<string, string>,
  here?: string,
): CardFigure {
  const ordered = [...systems].sort(
    (a, b) =>
      a.region_code.localeCompare(b.region_code) ||
      a.system_type.localeCompare(b.system_type) * -1 ||
      a.system_name.localeCompare(b.system_name),
  );
  const withLevel = systems.filter((s) => s.form_status === "level").length;
  return {
    id: "systems",
    question: here
      ? "How do the other systems in this region compare?"
      : "What level is each system at?",
    caption: `Listed by region, then name, not by result · fiscal year ${LHS_YEAR}`,
    takeaway: `${withLevel} of ${systemsWord(systems.length)} ${systems.length === 1 ? "has" : "have"} a level for ${LHS_YEAR}.`,
    columns: [
      { key: "type", label: "System" },
      { key: "level", label: "Level" },
    ],
    rows: ordered.map((s) => ({
      id: String(s.id),
      label:
        s.geo_code !== null && s.geo_code === here
          ? `${s.system_name} (this place)`
          : s.system_name,
      group: regions.get(s.region_code),
      tone: groupOf(s).tone,
      cells: {
        type: s.system_type === "province" ? "Province-wide" : "City-wide",
        level: groupOf(s).label,
      },
      note: s.boundary_note ?? undefined,
    })),
    notes: [DEFINITION, "Systems are not ranked."],
  };
}

export function lhsMap(systems: readonly LhsSystem[], shapes: string[]): CardMap {
  const placed = systems.filter((s) => s.geo_code);
  const functional = placed.filter((s) => s.maturity_level === "functional").length;
  return {
    question: "Where is each level found?",
    places: [...placed]
      .sort((a, b) => a.system_name.localeCompare(b.system_name))
      .map((s) => ({ code: s.geo_code!, name: s.system_name, shape: s.node_code ?? undefined })),
    layers: [
      {
        key: "level",
        label: "Level",
        takeaway: `${functional} of the ${systemsWord(placed.length)} listed here ${functional === 1 ? "is" : "are"} at the Functional level.`,
        groups: LHS_LEVELS,
        results: Object.fromEntries(placed.map((s) => [s.geo_code, { group: groupOf(s).key }])),
      },
    ],
    shapes,
    notes: [
      "Some independent cities have no boundary of their own at this scale. Their results are in the list only.",
      ...systems.flatMap((s) =>
        s.boundary_note ? [`${s.system_name} is not drawn. ${s.boundary_note}`] : [],
      ),
    ],
  };
}

/** The country or one region: systems are counted, and no average level is ever made. */
export function lhsAreaReading(input: {
  systems: readonly LhsSystem[];
  steps?: readonly LhsStepCount[];
  regions?: ReadonlyMap<string, string>;
  shapes: string[];
  national: boolean;
}): Reading {
  const { systems, steps, regions, shapes, national } = input;
  const areaText = national ? "in the country" : "in this region";
  const withForm = systems.filter((s) => s.form_status !== "no_form").length;
  const functional = systems.filter((s) => s.maturity_level === "functional").length;
  const organizational = systems.filter((s) => s.maturity_level === "organizational").length;
  const figures: CardFigure[] = [];
  if (steps?.length) {
    const least = [...steps].sort((a, b) => a.n_functional - b.n_functional)[0];
    const tied = steps.filter((s) => s.n_functional === least.n_functional);
    figures.push(levelFigure(systems, areaText), {
      id: "characteristics",
      question: "Which characteristics are furthest behind?",
      caption: `Systems that achieved each step, of those with a form · fiscal year ${LHS_YEAR}`,
      takeaway:
        tied.length === 1
          ? `“${LHS_CHARACTERISTICS[least.characteristic_no - 1][0]}” is functional in the fewest systems: ${least.n_functional} of ${least.n_systems}.`
          : `${tied.length} characteristics share the lowest count: functional in ${least.n_functional} of ${least.n_systems} systems.`,
      columns: [
        { key: "preparatory", label: "Preparatory" },
        { key: "organizational", label: "Organizational" },
        { key: "functional", label: "Functional" },
        { key: "systems", label: "Systems with a form" },
      ],
      rows: [...steps]
        .sort((a, b) => a.characteristic_no - b.characteristic_no)
        .map((s) => ({
          id: String(s.characteristic_no),
          label: LHS_CHARACTERISTICS[s.characteristic_no - 1][0],
          group: LHS_CHARACTERISTICS[s.characteristic_no - 1][1],
          tone: "good" as const,
          bar: { share: (s.n_functional / s.n_systems) * 100 },
          cells: {
            preparatory: s.n_preparatory,
            organizational: s.n_organizational,
            functional: s.n_functional,
            systems: s.n_systems,
          },
        })),
      notes: [
        "The bar shows the share of systems that achieved the functional step.",
        "Steps are recorded one by one, so a later step can be achieved before an earlier one.",
        "Characteristics follow the source’s order and grouping. The source has no result for a whole group.",
      ],
    });
  }
  if (regions) figures.push(listFigure(systems, regions));
  return {
    state: "available",
    reason: null,
    sentence: withForm
      ? `${functional} of the ${systemsWord(withForm)} ${areaText} with a ${LHS_YEAR} form ${functional === 1 ? "is" : "are"} at the Functional level, the highest.`
      : `No system ${areaText} has a form for ${LHS_YEAR}.`,
    headlines: [
      { label: "Functional", value: systemsWord(functional) },
      { label: "Organizational", value: systemsWord(organizational) },
      { label: "With a form for the year", value: `${withForm} of ${systems.length}` },
    ],
    figures,
    map: regions ? lhsMap(systems, shapes) : null,
    hasMap: true,
    measures: { available: 1, total: 1 },
  };
}

const NEXT = {
  ongoing: ["preparatory", "Preparatory"],
  preparatory: ["organizational", "Organizational"],
  organizational: ["functional", "Functional"],
} as const;

export function lhsPlaceReading(input: {
  system: LhsSystem;
  steps: readonly LhsStep[];
  peers?: readonly LhsSystem[];
  regions?: ReadonlyMap<string, string>;
  shapes: string[];
}): Reading {
  const { system, steps, peers, regions, shapes } = input;
  const name = system.system_name;
  const level = groupOf(system);
  const done = (key: "preparatory" | "organizational" | "functional") =>
    steps.filter((s) => s[key]).length;
  const figures: CardFigure[] = [];
  const next =
    system.maturity_level && system.maturity_level !== "functional"
      ? NEXT[system.maturity_level]
      : null;
  const missing = next ? steps.filter((s) => !s[next[0]]).length : 0;
  if (steps.length)
    figures.push({
      id: "steps",
      question: "Which characteristics hold the level back?",
      caption: `${name} · ten characteristics · fiscal year ${LHS_YEAR}`,
      takeaway: next
        ? `${missing} of 10 characteristics still ${missing === 1 ? "needs" : "need"} the ${next[1]} step before the system can reach the ${next[1]} level.`
        : system.maturity_level === "functional"
          ? "All ten characteristics achieved all three steps."
          : "The source states no level here because a step was achieved out of order.",
      columns: [
        { key: "preparatory", label: "Preparatory" },
        { key: "organizational", label: "Organizational" },
        { key: "functional", label: "Functional" },
      ],
      rows: steps.map((s) => ({
        id: String(s.characteristic_no),
        label: LHS_CHARACTERISTICS[s.characteristic_no - 1][0],
        group: LHS_CHARACTERISTICS[s.characteristic_no - 1][1],
        cells: {
          preparatory: s.preparatory ? "Achieved" : "Not yet",
          organizational: s.organizational ? "Achieved" : "Not yet",
          functional: s.functional ? "Achieved" : "Not yet",
        },
      })),
      notes: [
        WEAKEST,
        "Steps are recorded one by one, so a later step can be achieved before an earlier one.",
      ],
    });
  if (peers && regions) figures.push(listFigure(peers, regions, system.geo_code!));
  const others = peers?.filter((p) => p.id !== system.id && p.form_status === "level") ?? [];
  const same = others.filter((p) => p.maturity_level === system.maturity_level).length;
  return {
    state: system.form_status === "level" ? "available" : "partial",
    reason:
      system.form_status === "no_form"
        ? "This place is registered for integration, but the source has no form for the year."
        : system.form_status === "not_stated"
          ? "The source records the ten characteristics but gives no overall level."
          : null,
    sentence:
      system.form_status === "no_form"
        ? `${name} has no maturity form for ${LHS_YEAR}.`
        : system.form_status === "not_stated"
          ? `The source states no maturity level for ${name} in ${LHS_YEAR}.`
          : system.maturity_level === "ongoing"
            ? `${name} had not yet completed the Preparatory level in ${LHS_YEAR}.`
            : `${name} was at the ${level.label} level in ${LHS_YEAR}.`,
    headlines: [
      ...(system.form_status === "level" ? [{ label: "Level", value: level.label }] : []),
      ...(steps.length
        ? [
            {
              label: "Characteristics at the functional step",
              value: `${done("functional")} of 10`,
            },
          ]
        : []),
      ...(system.form_status === "level" && others.length
        ? [
            {
              label: "Other systems in the region at the same level",
              value: `${same} of ${others.length}`,
            },
          ]
        : []),
    ],
    figures,
    map: peers ? lhsMap(peers, shapes) : null,
    hasMap: true,
    measures: { available: system.form_status === "level" ? 1 : 0, total: 1 },
  };
}
