import { readFileSync } from "node:fs";
import { createRequire } from "node:module";
import { expect, type Page } from "@playwright/test";

/** axe-core comes with the lint rules; run through the debugger so the page's own policy stays as it is. */
const AXE = readFileSync(createRequire(__filename).resolve("axe-core/axe.min.js"), "utf8");

export async function expectAccessible(page: Page, selector: string): Promise<void> {
  await page.evaluate(AXE);
  const violations = await page.evaluate(async (within) => {
    const axe = (
      window as unknown as {
        axe: {
          run: (
            on: string,
            o: object,
          ) => Promise<{ violations: { id: string; nodes: { html: string }[] }[] }>;
        };
      }
    ).axe;
    const result = await axe.run(within, {
      runOnly: ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa"],
    });
    return result.violations.map((v) => `${v.id}: ${v.nodes[0].html.slice(0, 160)}`);
  }, selector);
  expect(violations).toEqual([]);
}

export async function expectNoSidewaysScroll(page: Page): Promise<void> {
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
}
