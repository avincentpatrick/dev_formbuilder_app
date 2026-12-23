import type { ReactNode } from "react";
import { prerender } from "react-dom/static";

/** A page as text a person can compare: one tag per line. */
export async function goldenHtml(node: ReactNode): Promise<string> {
  const { prelude } = await prerender(node);
  // React's generated ids name a place in the component tree, which nobody sees. They are numbered as met,
  // so a label must still point at the same thing.
  const ids = new Map<string, string>();
  const numbered = (id: string) => ids.get(id) ?? (ids.set(id, `id-${ids.size + 1}`), ids.get(id)!);
  const text = (await new Response(prelude).text()).replace(/_R_[0-9a-zA-Z]*_/g, numbered);
  return text.replace(/></g, ">\n<") + "\n";
}
