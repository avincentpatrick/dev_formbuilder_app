/** The new layout moves the cautions of the Health services page. It must not lose or reword one. */
import { PLACES } from "./made-up-fhsis";
import type { ReactNode } from "react";
import { prerender } from "react-dom/static";
import { expect, it } from "vitest";
import { FHSIS_PROGRAMS } from "@/lib/db/fhsis";
import { FHSIS_CAVEATS } from "@/lib/health-services/caveats";
import { AnalyticsDashboard } from "./analytics-dashboard";
import { AreaDashboard } from "./area-dashboard";

const html = async (node: ReactNode) => new Response((await prerender(node)).prelude).text();
const text = (markup: string) =>
  markup
    .replace(/<[^>]*>/g, "")
    .replaceAll("&amp;", "&")
    .replaceAll("&lt;", "<")
    .replaceAll("&gt;", ">")
    .replaceAll("&#x27;", "'")
    .replace(/\s+/g, " ");
const sentences = (words: string) => words.split(/(?<=\.) (?=[A-Z])/).map((s) => s.trim());
/** Said another way by the new layout: tiles and captions, never a caution. */
const RESAID: [RegExp, string][] = [
  [/^Numerator: (\S+) · Denominator: (\S+)$/, "$1 of $2"],
  [/^.* · ((Annual|Q\d|Q\d–Q\d) 2025)$/, "$1"],
  [/^FHSIS 2025 \(partial release\) · /, ""],
  [/^Periods differ by indicator; see the table\.$/, "Periods differ by indicator."],
];
const resaid = (sentence: string) =>
  RESAID.reduce((words, [from, to]) => words.replace(from, to), sentence);
const everyProgram = async (page: (program: string) => ReactNode) =>
  Promise.all(FHSIS_PROGRAMS.map(async ({ key }) => ({ key, page: await html(page(key)) })));
const region = PLACES.find((p) => p.geoCode === "01")!;

it("holds the old page's words, unchanged", async () => {
  const old = text(
    (await everyProgram((program) => <AreaDashboard geo={region} program={program} />))
      .map(({ page }) => page)
      .join(" "),
  );
  for (const sentence of FHSIS_CAVEATS.flatMap((c) => c.text.flatMap(sentences)))
    expect(old).toContain(sentence);
});

it.each(["PH", "01", "0102801"])("keeps every sentence of the old page at %s", async (code) => {
  const geo = PLACES.find((p) => p.geoCode === code)!;
  const [before, after] = await Promise.all([
    everyProgram((program) => <AreaDashboard geo={geo} program={program} />),
    everyProgram((program) => <AnalyticsDashboard geo={geo} program={program} />),
  ]);
  const lost = before.flatMap(({ key, page }, i) => {
    const now = text(after[i].page);
    return [...page.matchAll(/<p[ >][\s\S]*?<\/p>/g)]
      .flatMap(([paragraph]) => sentences(text(paragraph)))
      .filter((sentence) => sentence && !now.includes(resaid(sentence)))
      .map((sentence) => `${key}: ${sentence}`);
  });
  expect(lost).toEqual([]);
});
