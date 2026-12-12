import { renderToStaticMarkup } from "react-dom/server";
import { parseHTML } from "linkedom";
import { afterEach, expect, it, vi } from "vitest";
import { SignOutButton } from "./sign-out-button";

afterEach(() => vi.unstubAllEnvs());

it.each([
  ["https://collection.iconnect.com.de", "https://collection.iconnect.com.de/logout"],
  [undefined, "https://iconnect.com.de/logout"],
])("links to the logout page when NEXT_PUBLIC_COLLECTION_URL is %s", (collectionUrl, expected) => {
  vi.stubEnv("NEXT_PUBLIC_COLLECTION_URL", collectionUrl);
  vi.stubEnv("NEXT_PUBLIC_SITE_URL", "https://iconnect.com.de/bhw-connect");
  const { document } = parseHTML(renderToStaticMarkup(<SignOutButton />));
  expect(document.querySelector("a")?.getAttribute("href")).toBe(expected);
});

it("hides sign-out when no origin is configured", () => {
  vi.stubEnv("NEXT_PUBLIC_COLLECTION_URL", undefined);
  vi.stubEnv("NEXT_PUBLIC_SITE_URL", undefined);
  expect(renderToStaticMarkup(<SignOutButton />)).toBe("");
});
