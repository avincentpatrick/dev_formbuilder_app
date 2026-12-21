import { formatPct } from "@/lib/format";
import { counted } from "./format";
import { HSC_YEAR } from "./lgu-hsc";
import type { CardColumn, CardFigure, CardMap, CardReading, CardRow, CardTone } from "./types";

export type HscType = "province" | "city" | "municipality";
export type HscIndicator = {
  id: number;
  indicator_no: number;
  label: string;
  category: string;
  unit: "percent" | "yes_no" | "count" | "per_100k";
  target_value: number | null;
  value_only_reason: string | null;
  supplied_by: string;
};
export type HscCount = {
  indicator_no: number;
  lgu_type: HscType;
  n_lgus: number;
  n_reported: number;
  n_not_reported: number;
  n_not_applicable: number;
  n_met: number | null;
};
export type HscResult = {
  indicator_id: number;
  result_status: "reported" | "not_reported" | "not_applicable";
  result_value: number | null;
};
export type HscLgu = {
  id: number;
  geo_code: string;
  node_code: string | null;
  name: string;
  lgu_type: HscType;
  region_code: string;
  province_code: string | null;
  results: readonly HscResult[];
};
type Reading = Omit<CardReading, "source">;

export const HSC_TYPES: Record<HscType, { one: string; many: string }> = {
  province: { one: "province", many: "provinces" },
  city: { one: "independent city", many: "independent cities" },
  municipality: {
    one: "municipality or component city",
    many: "municipalities and component cities",
  },
};
const ORDER: readonly HscType[] = ["province", "city", "municipality"];
const typed = (n: number, type: HscType) => counted(n, HSC_TYPES[type].one, HSC_TYPES[type].many);
const capital = (text: string) => text[0].toUpperCase() + text.slice(1);

const NOT_A_SCORE = `“Met” counts are made by this site from reported indicators with a target. They are not an official score.`;
const NOT_REPORTED = "“Not reported” does not mean that the target was missed.";
const SGA =
  "The source lists the Special Geographic Area of the Bangsamoro region with the provinces, so it is counted there.";

export function hscValue(
  value: number | null,
  unit: HscIndicator["unit"],
  status: HscResult["result_status"] = "reported",
): string {
  if (status === "not_applicable") return "Not applicable";
  if (value === null) return "Not reported";
  if (unit === "yes_no") return value >= 100 ? "Yes" : "No";
  if (unit === "percent") return formatPct(value);
  const number = value.toLocaleString("en-PH", { maximumFractionDigits: 1 });
  return unit === "per_100k" ? `${number} per 100,000 people` : number;
}
const targetText = (i: HscIndicator) =>
  i.target_value === null ? "No target" : hscValue(i.target_value, i.unit);

type Verdict = { key: string; label: string; tone: CardTone };
const VERDICTS = [
  { key: "met", label: "Target met", tone: "good" },
  { key: "not_met", label: "Target not met", tone: "low" },
  { key: "not_reported", label: "Not reported", tone: "none" },
  { key: "not_applicable", label: "Not applicable", tone: "none" },
] as const satisfies readonly Verdict[];
export function hscVerdict(indicator: HscIndicator, result: HscResult): Verdict {
  if (result.result_status === "not_applicable") return VERDICTS[3];
  if (result.result_status === "not_reported" || result.result_value === null) return VERDICTS[2];
  if (indicator.target_value === null) return { key: "none", label: "No verdict", tone: "fair" };
  return result.result_value >= indicator.target_value ? VERDICTS[0] : VERDICTS[1];
}

/** Our count for one LGU: how many reported indicators with a target met it. */
export function hscTally(indicators: readonly HscIndicator[], results: readonly HscResult[]) {
  const byId = new Map(indicators.map((i) => [i.id, i]));
  const keys = results.flatMap((r) => {
    const indicator = byId.get(r.indicator_id);
    return indicator && indicator.target_value !== null ? [hscVerdict(indicator, r).key] : [];
  });
  const n = (key: string) => keys.filter((k) => k === key).length;
  return { met: n("met"), rated: n("met") + n("not_met"), notReported: n("not_reported") };
}

function valueOnlyNotes(indicators: readonly HscIndicator[]): string[] {
  return [
    ...new Set(
      indicators.flatMap((i) =>
        i.value_only_reason ? [`${i.label}: no verdict. ${i.value_only_reason}`] : [],
      ),
    ),
  ];
}

/** Least often met, among indicators that at least one LGU of this type reported. */
function hardest(indicators: readonly HscIndicator[], counts: readonly HscCount[]) {
  const rated = counts.flatMap((c) => {
    const indicator = indicators.find((i) => i.indicator_no === c.indicator_no);
    return indicator && c.n_met !== null && c.n_reported
      ? [{ indicator, met: c.n_met, reported: c.n_reported, share: c.n_met / c.n_reported }]
      : [];
  });
  const low = Math.min(...rated.map((r) => r.share));
  return { all: rated, lowest: rated.filter((r) => r.share === low) };
}

function targetFigure(
  type: HscType,
  indicators: readonly HscIndicator[],
  all: readonly HscCount[],
  areaText: string,
  sga: boolean,
): CardFigure {
  const counts = all.filter((c) => c.lgu_type === type);
  const { lowest } = hardest(indicators, counts);
  const shown = indicators.filter((i) => counts.some((c) => c.indicator_no === i.indicator_no));
  const n = Math.max(...counts.map((c) => c.n_lgus));
  return {
    id: `targets-${type}`,
    question: `Which national targets did ${HSC_TYPES[type].many} meet?`,
    caption: `${typed(n, type)} ${areaText} with a scorecard · ${HSC_YEAR}`,
    takeaway: !lowest.length
      ? "No indicator with a target was reported."
      : lowest.length === 1
        ? `“${lowest[0].indicator.label}” was met least often: ${lowest[0].met} of the ${lowest[0].reported} that reported it.`
        : `${lowest.length} indicators share the lowest result: ${formatPct(lowest[0].share * 100)} of those that reported met the target.`,
    columns: [
      { key: "target", label: "National target" },
      { key: "met", label: "Met the target", empty: "No verdict" },
      { key: "reported", label: "Reported" },
      { key: "missing", label: "Not reported" },
      { key: "na", label: "Not applicable" },
    ],
    rows: shown.map((i) => {
      const c = counts.find((count) => count.indicator_no === i.indicator_no)!;
      return {
        id: String(i.indicator_no),
        label: i.label,
        group: i.category,
        tone: "good" as const,
        cells: {
          target: targetText(i),
          met: c.n_met,
          reported: c.n_reported,
          missing: c.n_not_reported,
          na: c.n_not_applicable,
        },
        bar:
          c.n_met !== null && c.n_reported ? { share: (c.n_met / c.n_reported) * 100 } : undefined,
      };
    }),
    notes: [
      "The bar shows the share of LGUs that met the target, among those that reported.",
      NOT_REPORTED,
      ...(sga && type === "province" ? [SGA] : []),
      ...valueOnlyNotes(shown),
    ],
  };
}

function listFigure(
  id: string,
  question: string,
  caption: string,
  lgus: readonly HscLgu[],
  indicators: readonly HscIndicator[],
  regions?: ReadonlyMap<string, string>,
  here?: string,
): CardFigure {
  const rows = lgus.map((lgu) => ({ lgu, tally: hscTally(indicators, lgu.results) }));
  const all = rows.filter((r) => r.tally.rated > 0 && r.tally.met === r.tally.rated).length;
  return {
    id,
    question,
    caption: `${caption} · listed by name, not by result · ${HSC_YEAR}`,
    takeaway: `${all} of ${rows.length} met every target ${all === 1 ? "it" : "they"} reported.`,
    columns: [
      { key: "met", label: "Targets met" },
      { key: "missing", label: "Not reported" },
    ],
    rows: [...rows]
      .sort(
        (a, b) =>
          (regions ? a.lgu.region_code.localeCompare(b.lgu.region_code) : 0) ||
          a.lgu.name.localeCompare(b.lgu.name),
      )
      .map(({ lgu, tally }) => ({
        id: lgu.geo_code,
        label: lgu.geo_code === here ? `${lgu.name} (this place)` : lgu.name,
        group: regions?.get(lgu.region_code),
        cells: {
          met: tally.rated ? `${tally.met} of ${tally.rated}` : "None reported",
          missing: tally.notReported,
        },
      })),
    notes: [
      NOT_A_SCORE,
      "The number of indicators differs between LGUs, because some did not report or do not apply.",
      NOT_REPORTED,
    ],
  };
}

export function hscMap(
  lgus: readonly HscLgu[],
  indicators: readonly HscIndicator[],
  shapes: string[],
  sga = false,
): CardMap {
  const rated = indicators.filter((i) => i.target_value !== null);
  // One scorecard line may have a number for each LGU type; readers see one line.
  const lines = [...new Set(rated.map((i) => i.label))].map((label) =>
    rated.filter((i) => i.label === label),
  );
  return {
    question: "Where was each target met?",
    places: [...lgus]
      .sort((a, b) => a.name.localeCompare(b.name))
      .map((l) => ({ code: l.geo_code, name: l.name, shape: l.node_code ?? undefined })),
    layers: lines.flatMap((line) => {
      const found = lgus.flatMap((lgu) => {
        const result = lgu.results.find((r) => line.some((i) => i.id === r.indicator_id));
        const indicator = line.find((i) => i.id === result?.indicator_id);
        return result && indicator
          ? [{ lgu, verdict: hscVerdict(indicator, result), indicator, result }]
          : [];
      });
      if (!found.length) return [];
      const by = ORDER.flatMap((type) => {
        const of = found.filter((f) => f.lgu.lgu_type === type);
        const met = of.filter((f) => f.verdict.key === "met").length;
        const reported = met + of.filter((f) => f.verdict.key === "not_met").length;
        return reported ? [`${met} of ${typed(reported, type)}`] : [];
      });
      return [
        {
          key: String(line[0].indicator_no),
          label: line[0].label,
          takeaway: by.length
            ? `Target${line[0].unit === "yes_no" ? "" : ` of ${targetText(line[0])}`} met by ${by.join(" and ")} that reported.`
            : "No LGU here reported this indicator.",
          groups: VERDICTS,
          results: Object.fromEntries(
            found.map((f) => [
              f.lgu.geo_code,
              {
                group: f.verdict.key,
                text:
                  f.result.result_status === "reported"
                    ? `${f.verdict.label} (${hscValue(f.result.result_value, f.indicator.unit)})`
                    : undefined,
              },
            ]),
          ),
        },
      ];
    }),
    shapes,
    notes: [
      "White areas have no scorecard in this view, or are counted elsewhere. Some independent cities have no boundary of their own at this scale; their results are in the list only.",
      ...(sga ? [SGA] : []),
    ],
  };
}

/** The country or one region: LGUs are counted by type, and values are never averaged. */
export function hscAreaReading(input: {
  indicators: readonly HscIndicator[];
  counts: readonly HscCount[];
  lgus?: readonly HscLgu[];
  regions?: ReadonlyMap<string, string>;
  shapes: string[];
  national: boolean;
  sga: boolean;
}): Reading {
  const { indicators, counts, lgus, regions, shapes, national, sga } = input;
  const areaText = national ? "in the country" : "in this region";
  const types = ORDER.filter((type) => counts.some((c) => c.lgu_type === type));
  const main = types[0];
  const { lowest } = hardest(
    indicators,
    counts.filter((c) => c.lgu_type === main),
  );
  const listed = lgus?.filter((l) => l.lgu_type !== "municipality") ?? [];
  return {
    state: "available",
    reason: null,
    sentence: lowest.length
      ? `“${lowest[0].indicator.label}” was ${lowest.length > 1 ? "among the targets" : "the target"} met least often by ${HSC_TYPES[main].many} ${areaText}: ${lowest[0].met} of the ${lowest[0].reported} that reported it.`
      : `No target was reported ${areaText} for ${HSC_YEAR}.`,
    headlines: types.map((type) => ({
      label: `${capital(HSC_TYPES[type].many)} with a scorecard`,
      value: Math.max(
        ...counts.filter((c) => c.lgu_type === type).map((c) => c.n_lgus),
      ).toLocaleString("en-PH"),
    })),
    figures: lgus
      ? [
          ...types.map((type) => targetFigure(type, indicators, counts, areaText, sga)),
          ...(["province", "city"] as const).flatMap((type) => {
            const some = listed.filter((l) => l.lgu_type === type);
            return some.length
              ? [
                  listFigure(
                    `lgus-${type}`,
                    `How many targets did each ${HSC_TYPES[type].one} meet?`,
                    typed(some.length, type),
                    some,
                    indicators,
                    regions,
                  ),
                ]
              : [];
          }),
        ]
      : [],
    map: lgus && listed.length ? hscMap(listed, indicators, shapes, sga) : null,
    hasMap: true,
    measures: {
      available: new Set(counts.filter((c) => c.n_reported).map((c) => c.indicator_no)).size,
      total: indicators.length,
    },
  };
}

export const HSC_RESULT_COLUMNS: readonly CardColumn[] = [
  { key: "result", label: "Reported" },
  { key: "target", label: "National target" },
  { key: "verdict", label: "Result" },
  { key: "value", label: "Value as a number", exportOnly: true },
];

export function hscPlaceReading(input: {
  lgu: HscLgu;
  indicators: readonly HscIndicator[];
  peers?: readonly HscLgu[];
  peersText: string;
  inside?: readonly HscCount[];
  mapLgus?: readonly HscLgu[];
  shapes: string[];
  hasMap: boolean;
}): Reading {
  const { lgu, indicators, peers, peersText, inside, mapLgus, shapes, hasMap } = input;
  const own = indicators.flatMap((indicator) => {
    const result = lgu.results.find((r) => r.indicator_id === indicator.id);
    return result ? [{ indicator, result, verdict: hscVerdict(indicator, result) }] : [];
  });
  const tally = hscTally(indicators, lgu.results);
  const figures: CardFigure[] = [];
  if (peers) {
    const missed = own.filter((o) => o.verdict.key === "not_met");
    figures.push({
      id: "results",
      question: "Which national targets did this LGU meet?",
      caption: `${lgu.name} · ${HSC_TYPES[lgu.lgu_type].one} scorecard · ${HSC_YEAR}`,
      takeaway: !tally.rated
        ? "No indicator with a target was reported."
        : missed.length
          ? `${counted(missed.length, "reported target was", "reported targets were")} not met${missed.length <= 3 ? `: ${missed.map((m) => `“${m.indicator.label}”`).join(", ")}` : ""}.`
          : "Every reported target was met.",
      columns: HSC_RESULT_COLUMNS,
      rows: own.map(({ indicator, result, verdict }): CardRow => {
        const value = result.result_value;
        return {
          id: String(indicator.indicator_no),
          label: indicator.label,
          group: indicator.category,
          tone: verdict.tone,
          cells: {
            result: hscValue(value, indicator.unit, result.result_status),
            target: targetText(indicator),
            verdict: verdict.label,
            value: result.result_status === "not_applicable" ? "Not applicable" : value,
          },
          bar:
            indicator.unit === "percent" && value !== null
              ? { share: value, target: indicator.target_value ?? undefined }
              : undefined,
          note:
            indicator.unit === "percent" && value !== null && value > 100
              ? "Over 100%: the population figure may be an estimate, or the entry may be wrong. Shown as reported."
              : undefined,
        };
      }),
      notes: [
        "The bar shows the reported percentage, and the line on it marks the national target.",
        NOT_REPORTED,
        ...valueOnlyNotes(own.map((o) => o.indicator)),
        `Supplied by: ${[...new Set(own.map((o) => o.indicator.supplied_by))].join("; ")}.`,
      ],
    });
    if (inside?.length)
      figures.push(targetFigure("municipality", indicators, inside, "in this province", false));
    if (peers.length > 1)
      figures.push(
        listFigure(
          "peers",
          `How many targets did ${HSC_TYPES[lgu.lgu_type].many} ${peersText} meet?`,
          typed(peers.length, lgu.lgu_type),
          peers,
          indicators,
          undefined,
          lgu.geo_code,
        ),
      );
  }
  return {
    state: tally.rated ? "available" : "partial",
    reason: tally.rated ? null : "The scorecard has no reported indicator with a target.",
    sentence: tally.rated
      ? `${lgu.name} met ${tally.met} of the ${counted(tally.rated, "national target", "national targets")} it reported on in ${HSC_YEAR}.`
      : `${lgu.name} reported no indicator with a national target in ${HSC_YEAR}.`,
    headlines: [
      ...(tally.rated
        ? [
            {
              label: "Targets met",
              value: `${tally.met} of ${tally.rated}`,
              note: "Reported targets",
            },
          ]
        : []),
      { label: "Targets not reported", value: String(tally.notReported) },
    ],
    figures,
    map: mapLgus?.length && hasMap ? hscMap(mapLgus, indicators, shapes) : null,
    hasMap,
    measures: {
      available: own.filter((o) => o.result.result_status === "reported").length,
      total: own.length,
    },
  };
}
