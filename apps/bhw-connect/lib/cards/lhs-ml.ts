import type { CardDescriptor } from "./types";

export const LHS_ML: CardDescriptor = {
  id: "lhs-ml",
  title: "Local health system maturity",
  category: "Health system",
  release: "lhs-ml-2025",
  about:
    "How far each province-wide and city-wide health system has progressed toward integration, fiscal year 2025.",
  question: "How mature is the local health system here?",
  levels: ["national", "region", "province", "citymun"],
  unsupported:
    "The assessment covers whole province-wide and city-wide health systems. A barangay has no level of its own.",
  district:
    "The assessment covers provinces and independent cities. A congressional district has no level, and none is calculated.",
  methodology: [
    {
      heading: "What is measured",
      body: [
        "The DOH Local Health Systems Maturity Level (LHS ML) monitoring assesses provinces and highly urbanized or independent component cities that are integrating their health systems under Universal Health Care. DOH Administrative Order 2020-0037 is the issuance named by the source.",
        "Each system is assessed on ten characteristics. Each characteristic has three steps: preparatory, organizational and functional.",
      ],
    },
    {
      heading: "How the level is decided",
      body: [
        "The weakest characteristic decides the level. Functional means all ten achieved all three steps. Organizational means all ten achieved the first two. Preparatory means all ten achieved the first; the source calls this group “ready to integrate”. Otherwise the preparatory level is not yet completed.",
        "Where the source gives no level, this page says so and does not work one out.",
      ],
    },
    {
      heading: "Limits",
      body: [
        "A level describes how the system is organized in that year. It does not measure health outcomes, and places are not ranked by it.",
        "Only years in which every result is validated are shown. “No form” means that no form was recorded for the year. It does not mean the lowest level.",
        "A province’s level does not describe an independent city inside it, and a city’s level does not describe the province. Municipalities and component cities have no level of their own.",
        "No regional or national level exists. For those areas the page counts systems.",
      ],
    },
  ],
  related: [
    { id: "lgu-hsc", prompt: "How is this area doing against the national health targets?" },
    { id: "liph", prompt: "What does this area plan to invest in health?" },
  ],
  searchLevels: ["region", "province"],
};

export const LHS_YEAR = 2025;
export const LHS_LEVELS = [
  { key: "functional", label: "Functional", tone: "strong" },
  { key: "organizational", label: "Organizational", tone: "good" },
  { key: "preparatory", label: "Preparatory", tone: "fair" },
  { key: "ongoing", label: "Preparatory level not yet completed", tone: "low" },
  { key: "not_stated", label: "Level not stated by the source", tone: "none" },
  { key: "no_form", label: "No form for 2025", tone: "none" },
] as const;

/** Source order and grouping. The source's "Deduction" in the ninth name is corrected here. */
export const LHS_CHARACTERISTICS = [
  ["Unified governance of the local health system", "Leadership and governance"],
  ["Strategic and investment planning", "Leadership and governance"],
  ["Financial management", "Financing"],
  ["Human resources for health management and development", "Health workforce"],
  ["Information system", "Information"],
  ["Epidemiology and surveillance system", "Information"],
  ["Procurement and supply chain management", "Medicines, vaccines and technology"],
  ["Referral system", "Service delivery"],
  ["Disaster risk reduction and management in health", "Service delivery"],
  ["Health promotion programs and campaigns", "Service delivery"],
] as const;
