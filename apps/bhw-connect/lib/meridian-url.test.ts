import { afterEach, describe, expect, it, vi } from "vitest";
import { meridianUrl } from "./meridian-url";

afterEach(() => vi.unstubAllEnvs());

describe("meridianUrl", () => {
  it("prefers the Collection origin for its pages", () => {
    vi.stubEnv("NEXT_PUBLIC_COLLECTION_URL", "https://collection.iconnect.com.de");
    vi.stubEnv("NEXT_PUBLIC_SITE_URL", "https://analytics.iconnect.com.de");
    expect(meridianUrl("/login")).toBe("https://collection.iconnect.com.de/login");
  });

  it.each([undefined, "", "  "])("uses the site origin when the Collection setting is %s", (value) => {
    vi.stubEnv("NEXT_PUBLIC_COLLECTION_URL", value);
    vi.stubEnv("NEXT_PUBLIC_SITE_URL", "https://iconnect.com.de/bhw-connect/");
    expect(meridianUrl("/")).toBe("https://iconnect.com.de/");
    expect(meridianUrl("/login")).toBe("https://iconnect.com.de/login");
  });

  it.each([undefined, "  ", "not a url"])("returns null without a usable origin (%s)", (value) => {
    vi.stubEnv("NEXT_PUBLIC_COLLECTION_URL", undefined);
    vi.stubEnv("NEXT_PUBLIC_SITE_URL", value);
    expect(meridianUrl("/login")).toBeNull();
  });
});
