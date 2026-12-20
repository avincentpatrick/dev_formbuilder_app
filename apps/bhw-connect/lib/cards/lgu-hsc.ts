import type { CardDescriptor } from "./types";

export const HSC_YEAR = 2024;

export const LGU_HSC: CardDescriptor = {
  id: "lgu-hsc",
  title: "LGU Health Scorecard",
  category: "Health system",
  release: "lgu-hsc-2024",
  about:
    "What each province, city and municipality reported against the national health targets, 2024.",
  question: "How is this LGU doing against the national health targets?",
  levels: ["national", "region", "province", "citymun"],
  unsupported:
    "The scorecard covers provinces, cities and municipalities. A barangay has no scorecard of its own.",
  district:
    "The scorecard covers provinces, cities and municipalities. A congressional district has no scorecard, and none is calculated.",
  methodology: [
    {
      heading: "What is measured",
      body: [
        "The DOH LGU Health Scorecard follows how local governments carry out health reforms. Each indicator has its own unit, and most have a national target for the year.",
        "Some indicators apply to one type of LGU only, so provinces, independent cities and municipalities are always counted separately. Here, independent cities are highly urbanized and independent component cities; component cities are counted with municipalities.",
      ],
    },
    {
      heading: "How a result is read",
      body: [
        "Met means that the reported value is equal to or higher than the national target. “Met 10 of 15” is this site’s count of reported indicators with a target. It is not an official score, and no LGU is ranked.",
        "The source supplies no rating bands, so none are shown. Indicators without a usable target show the value only.",
      ],
    },
    {
      heading: "Limits",
      body: [
        "“Not reported” means that the source has no value. It does not mean that the target was missed.",
        "Some percentages are over 100. This comes from estimated population figures or entry errors. They are shown as reported, with a warning.",
        "Part of the results comes from the Field Health Services Information System. They can differ from the health services pages of this site, which may use another release.",
        "Regions and the country have no scorecard. For those areas the page counts LGUs and never averages their values.",
        "Electronic medical record use is left out until its values are confirmed with the DOH.",
      ],
    },
  ],
  related: [
    { id: "lhs-ml", prompt: "How mature is the local health system here?" },
    { id: "liph", prompt: "What does this area plan to invest in health?" },
  ],
  searchLevels: ["region", "province", "citymun"],
};
