import type { CardDescriptor } from "./types";

/** The first year is the one whose items the DOH regional offices have checked. */
export const LIPH_YEARS = [2026, 2027, 2028] as const;

export const LIPH: CardDescriptor = {
  id: "liph",
  title: "Local Investment Plan for Health",
  category: "Health system",
  release: "liph-2026-2028",
  about:
    "What provinces and independent cities plan to fund for health, and who is expected to pay, 2026 to 2028.",
  question: "What does this area plan to invest in for health, and who is expected to pay?",
  levels: ["national", "region", "province", "citymun"],
  unsupported:
    "Investment plans are made by provinces and independent cities. A barangay has no plan of its own.",
  district:
    "Investment plans are made by provinces and independent cities. A congressional district has no plan, and none is calculated.",
  methodology: [
    {
      heading: "What is counted",
      body: [
        "Each province and independent city prepares a three-year Local Investment Plan for Health, with a yearly operational plan. The counts come from LIPHIS, the DOH system where the plans are encoded, as of October 29, 2026.",
        "An item is one thing to be funded in one year, such as a medicine, a training or a building. Each item names its program, its type of expense and who is expected to pay.",
        "Independent cities are highly urbanized and independent component cities. Pateros and the Special Geographic Area of the Bangsamoro region also have their own plan records.",
      ],
    },
    {
      heading: "Why no peso amounts are shown",
      body: [
        "Some costs in the source were typed wrongly and are far too large to be real. They make any total misleading, so peso amounts are held back until the source is corrected. Counts of items are not affected by these errors.",
      ],
    },
    {
      heading: "Limits",
      body: [
        "These are plans, not spending. An item in a plan may still not be funded or carried out.",
        "More items does not mean more money or a better plan. One office lists every medicine, and another lists them as one item. Places are not ranked.",
        "“No items” means that the source had no items for that year on that date. It does not mean that the place has no plan or no health budget. Some of these plans, the whole of Caraga included, carry the same review status as plans that have items, so their items may be missing from the source.",
        "Almost all 2026 items were verified by a DOH regional office. Almost all 2027 and 2028 items were validated by a DOH representative only, and fewer plans have items for those years.",
        "Municipalities and component cities plan inside their province’s plan, so they are not shown separately.",
        "A small number of items filed under a former code of Negros Oriental are left out, because they may repeat items in its current plan.",
      ],
    },
  ],
  related: [
    { id: "lhs-ml", prompt: "How mature is the local health system here?" },
    { id: "lgu-hsc", prompt: "How is this area doing against the national health targets?" },
  ],
  searchLevels: ["region", "province"],
};
