/**
 * The cautions of the Health services page, word for word from `area-dashboard.tsx`, for the layout that
 * keeps them behind "About these figures". `caveats.test.tsx` compares the two. Change both or neither:
 * these are the dataset owner's words.
 */
export type Caveat = { id: string; title: string; text: string[] };

export const FHSIS_CAVEATS: readonly Caveat[] = [
  {
    id: "rates",
    title: "Rates and periods",
    text: [
      "Source-reported rates and their own denominators; rates are never averaged across places.",
      "Eight-visit antenatal care covers Q3–Q4 only; it is not directly comparable with the full-year four-visit figure. Water and sanitation are Q4 snapshots.",
    ],
  },
  {
    id: "indicators",
    title: "What the indicators cover",
    text: [
      "TB notification and leprosy detection rates are cases per 100,000; leprosy prevalence is per 10,000. These are not percentages. Additional prenatal and postnatal care, delivery/newborn care, nutrition, school vaccination and childhood illness sources cover provinces/HUCs and selected separately listed cities; they do not provide every municipality separately.",
    ],
  },
  {
    id: "family-planning",
    title: "Family planning",
    text: [
      "Family-planning beginning and ending users are snapshots. New acceptors, other acceptors and dropouts are separate annual flows; do not add them to user totals. Method totals already include their age groups. Source fractional counts are retained and are not presented as unique people. Demand satisfied is a Q4 measure for ages 15–49 and uses the denominator published in that table.",
    ],
  },
  {
    id: "ncd",
    title: "Chronic disease",
    text: [
      "NCD medicine access is a December 2025 snapshot. Other included NCD measures are annual. Risk factors and cancer screening pathways can overlap; do not add them as unique people. Suspicious or significant screening findings are not confirmed cancer diagnoses. Most NCD sources report provinces/HUCs and selected cities; adult and senior annual PhilPEN reporting also includes municipalities. The cervical precancerous-lesion denominator includes VIA, Pap smear and HPV DNA screenings, excluding assessed-only women.",
      "Senior PhilPEN annual figures are corroborated by the 2025 annual report despite a conflicting 2024 workbook heading. Published annual totals are retained; they differ from quarter sums in Region V and the national rollup. Sex breakdowns are counts only.",
    ],
  },
  {
    id: "infectious",
    title: "Schistosomiasis",
    text: [
      "Schistosomiasis treatment uses confirmed acute plus chronic cases as its denominator. Rates with zero denominators are undefined; reported treatment counts remain visible.",
    ],
  },
  {
    id: "oral",
    title: "Oral health",
    text: [
      "Oral-health first visits and completed two visits are separate measures. Facility and non-facility reports may overlap; do not add them as unique people. For ages 5 and above, annual rates are withheld because the source adds quarterly populations into the annual denominator. Visit counts are retained. These sources cover provinces/HUCs and selected cities, not every municipality.",
      "Pregnant-women oral-health counts use the cohort confirmed in the 2025 annual report, despite a conflicting senior-citizen workbook heading. Ages 10–14, 15–19 and 20–49 are reported separately. Coverage rates are withheld because the annual denominator sums quarterly population estimates. Missing quarterly entries mean annual counts do not establish complete reporting in every quarter.",
    ],
  },
  {
    id: "vital",
    title: "Births and deaths",
    text: [
      "Vital statistics distinguish live births from deliveries. Adolescent birth rates are per 1,000 source estimated population in the stated age group; infant mortality is per 1,000 live births, and maternal mortality ratios are per 100,000 live births. The workbook’s percent headings do not describe these scales. Direct/indirect and resident/nonresident maternal deaths are separate source groups.",
    ],
  },
  {
    id: "morbidity",
    title: "Diseases reported",
    text: [
      "Morbidity covers cumulative January–December case reports, not unique patients. Region XII’s May report is missing. The source counts blank submitted cells as zero; a zero does not prove complete reporting. Do not add overlapping ICD categories. Rates are per 100,000 population; regional and national population denominators were not supplied. Provincial rows use the companion Province workbook. Open a disease’s age and sex link for its detailed counts.",
    ],
  },
  {
    id: "demographics",
    title: "Population and facilities",
    text: [
      "FHSIS demographic summaries report population, household estimates and counts of barangays, rural health units and barangay health stations. Population per unit is a ratio, not a percentage or a staffing target; it is undefined where the source reports zero units. Facility and barangay summaries cover provinces/HUCs and selected cities, not every municipality. These source totals are separate from the facility registry, the BHW census and the population figures used elsewhere on this site.",
    ],
  },
  {
    id: "breakdowns",
    title: "Age and sex breakdowns",
    text: [
      "These are the source’s reported groups. Age groups and sexes are separate views of the same services; do not add them together. Sex-specific counts have no rate where the source supplies no matching denominator. Some maternal age rates use the same all-age estimated population and represent shares of that population; screening-positive rates use the matching age group tested. Check each indicator’s denominator definition.",
    ],
  },
  {
    id: "workforce",
    title: "Workforce",
    text: [
      "LGU- and DOH-hired staff. Ratios use profiled BHWs from BHW Profiles 2025, not a FHSIS BHW count.",
      "Ratios are unavailable when the census count is unavailable or suppressed, or the staff denominator is missing or zero. FHSIS projections do not replace the population used elsewhere on this site.",
    ],
  },
];

/** The caution that governs a program, or the general one. */
const BY_PROGRAM: Record<string, string> = {
  family_planning: "family-planning",
  ncd: "ncd",
  infectious: "infectious",
  oral_health: "oral",
  vital_statistics: "vital",
  morbidity: "morbidity",
  demographics: "demographics",
};
export const caveatOf = (program: string) => BY_PROGRAM[program] ?? "indicators";
export const caveatAnchor = (id: string) => `about-${id}`;
