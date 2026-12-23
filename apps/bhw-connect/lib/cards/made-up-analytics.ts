import { TONE_COLORS } from "./format";
import { PERCENT_BINS, PLACE_GREY, type AnalyticsChart } from "./analytics-svg";

/** Made-up charts, one of each kind, for the tests. No number here is anybody's. */
const teal = TONE_COLORS.good;
const amber = TONE_COLORS.low;
const percent = (value: number | null) => ({
  value,
  text: value === null ? "" : `${value}%${value > 100 ? "†" : ""}`,
});
const spread = (count: number, base: number, wide: number) =>
  Array.from({ length: count }, (_, i) =>
    Math.round(base + wide * Math.sin(i * 1.7) * (i / count)),
  );

export const madeUp = {
  heatmap: {
    kind: "heatmap",
    about: "Each cell is the coverage of one service in one area.",
    legend: [],
    bins: PERCENT_BINS,
    missing: "Not reported",
    columns: [
      "Prenatal visits",
      "Fully immunized children",
      "Exclusive breastfeeding",
      "Postpartum care",
      "Skilled birth attendance",
      "Family planning",
      "Hypertension screening",
    ],
    rows: [
      { label: "Sample City", cells: [12, 34.5, 55, 71, 88, 131.4, null].map(percent) },
      { label: "North Municipality", cells: [0, 20, 40, 60, 80, 100, 100.1].map(percent) },
      {
        label: "A municipality with a remarkably long name (capital)",
        cells: [null, 45, 62.3, 97, 104, 18, 39.9].map(percent),
      },
    ],
  },
  diverging: {
    kind: "diverging",
    about: "Each row is one indicator: areas that went down on the left, up on the right.",
    legend: [
      { label: "Areas that went down", fill: amber, shape: "block" },
      { label: "Areas that went up", fill: teal, shape: "block" },
      { label: "Net", fill: "currentColor", shape: "tick" },
    ],
    sides: ["Went down", "Went up"],
    fills: [amber, teal],
    rows: [
      { label: "Prenatal visits", tip: "12 down, 40 up", left: 12, right: 40 },
      { label: "Fully immunized children", tip: "33 down, 21 up", left: 33, right: 21 },
      { label: "Postpartum care", tip: "0 down, 0 up", left: 0, right: 0 },
      { label: "Family planning", tip: "1 down, 1,204 up", left: 1, right: 1204 },
    ],
  },
  dumbbell: {
    kind: "dumbbell",
    about: "Each row is one measure in two years.",
    legend: [
      { label: "2023", fill: amber, shape: "dot" },
      { label: "2024", fill: teal, shape: "diamond" },
    ],
    scale: { min: 0, max: 100, unit: "%" },
    fills: [amber, teal],
    rows: [
      { label: "Prenatal visits", tip: "41.2% to 63%", first: 41.2, second: 63 },
      { label: "Fully immunized children", tip: "88% to 70%", first: 88, second: 70 },
      { label: "Postpartum care", tip: "55% to 55%", first: 55, second: 55 },
      {
        label: "Hypertension screening",
        tip: "104% to 131.4%",
        first: 104,
        second: 131.4,
        texts: ["104%†", "131.4%†"],
      },
      {
        label: "Family planning",
        tip: "No figure for 2023",
        first: null,
        second: 40,
        note: "Not reported in 2023",
      },
    ],
  },
  pyramid: {
    kind: "pyramid",
    about: "Each row is one age group.",
    legend: [],
    sides: ["Male", "Female"],
    fills: [amber, teal],
    missing: "Not reported",
    rows: [
      { label: "80 and over", tip: "210 male, 390 female", left: 210, right: 390 },
      { label: "60 to 79", tip: "1,900 male, 2,300 female", left: 1900, right: 2300 },
      { label: "20 to 59", tip: "18,204 male, 17,950 female", left: 18204, right: 17950 },
      { label: "5 to 19", tip: "male not reported", left: null, right: 9100 },
      { label: "Under 5", tip: "0 male, 4,100 female", left: 0, right: 4100 },
    ],
  },
  strip: {
    kind: "strip",
    about: "Each dot is one area; the diamond is this one.",
    legend: [
      { label: "One area", fill: PLACE_GREY, shape: "dot" },
      { label: "This area", fill: amber, shape: "diamond" },
      { label: "Its province", fill: "currentColor", shape: "tick" },
      { label: "Philippines", fill: teal, shape: "ring" },
    ],
    scale: { min: 0, max: 100, unit: "%" },
    rows: [
      {
        label: "Prenatal visits",
        tip: "This area 62%, province 50%, Philippines 48%",
        values: spread(40, 50, 45),
        marks: [
          { value: 50, shape: "tick", fill: "currentColor" },
          { value: 41, shape: "ring", fill: teal },
          { value: 62, shape: "diamond", fill: amber },
        ],
        text: "62%",
      },
      {
        label: "Fully immunized children",
        tip: "This area 131.4%",
        values: [...spread(1700, 60, 55), 131.4],
        marks: [{ value: 131.4, shape: "diamond", fill: amber }],
        text: "131.4%†",
      },
      { label: "Postpartum care", tip: "None reported", values: [], marks: [], text: "None" },
    ],
  },
  bars: {
    kind: "bars",
    about: "Each bar is one group.",
    legend: [
      { label: "This area", fill: teal, shape: "block" },
      { label: "Its province", fill: "currentColor", shape: "tick" },
      { label: "Philippines", fill: amber, shape: "ring" },
    ],
    scale: { min: 0, max: 100, unit: "%" },
    rows: [
      { heading: "Sex", label: "Male", tip: "Male 0%", value: 0, text: "0%", fill: teal },
      {
        label: "Female",
        tip: "Female 131.4%",
        value: 131.4,
        text: "131.4%†",
        fill: teal,
        marks: [
          { value: 50, shape: "tick", fill: "currentColor" },
          { value: 41, shape: "ring", fill: amber },
        ],
      },
      {
        heading: "Age group",
        label: "A group with a remarkably long name that takes a second line",
        tip: "Beyond its bar",
        value: 12,
        text: "12%",
        fill: teal,
        marks: [{ value: 120, shape: "ring", fill: amber }],
      },
      {
        label: "20 to 49",
        tip: "No rate",
        value: null,
        text: "1,204 counted, no rate",
        fill: teal,
      },
    ],
  },
  stacked: {
    kind: "stacked",
    about: "Each bar is one kind of staff.",
    legend: [
      { label: "Hired locally", fill: teal, shape: "block" },
      { label: "Hired nationally", fill: amber, shape: "block" },
      { label: "Split not reported", fill: PLACE_GREY, shape: "hatch" },
    ],
    rows: [
      {
        label: "Nurses",
        tip: "18,204 in all",
        parts: [
          { value: 12000, fill: teal },
          { value: 6204, fill: amber },
        ],
        text: "18,204",
      },
      { label: "Doctors", tip: "No split", parts: [{ value: 900, fill: "hatch" }], text: "900" },
      {
        label: "Dentists",
        tip: "3 in all",
        parts: [
          { value: 1, fill: teal },
          { value: 2, fill: amber },
        ],
        text: "3",
      },
      { label: "Midwives", tip: "None", parts: [{ value: 0, fill: teal }], text: "0" },
      { label: "Engineers", tip: "Not reported", parts: [], text: "Not reported" },
    ],
  },
  interval: {
    kind: "interval",
    about: "Each row is one estimate and its 95% confidence interval.",
    legend: [
      { label: "Estimate", fill: teal, shape: "dot" },
      { label: "95% confidence interval", fill: "currentColor", shape: "line" },
    ],
    scale: { min: 0, max: 40, unit: "%" },
    fill: teal,
    rows: [
      { label: "Sample Province", tip: "12.4%", value: 12.4, low: 8.1, high: 16.7, text: "12.4%" },
      { label: "Small Province", tip: "3%", value: 3, low: -2.5, high: 51, text: "3%" },
      { label: "Other Province", tip: "9%", value: 9, low: null, high: null, text: "9%" },
      {
        label: "North Province",
        tip: "Not published",
        value: null,
        low: null,
        high: null,
        text: "No figure",
      },
    ],
  },
} satisfies Record<AnalyticsChart["kind"], AnalyticsChart>;
