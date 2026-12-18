import { describe, expect, it } from "vitest";
import { meridianPublicUrl, meridianUrl } from "./meridian-url";

describe("meridianUrl", () => {
  it("is Meridian's page on the origin this app is served from, with no base path", () => {
    expect(meridianUrl("/login", "https://staging.pitahc.gov.ph/bhw-connect")).toBe(
      "https://staging.pitahc.gov.ph/login",
    );
    expect(meridianUrl("/", "https://staging.pitahc.gov.ph/bhw-connect/")).toBe(
      "https://staging.pitahc.gov.ph/",
    );
  });

  it("is null where no Meridian runs beside this app", () => {
    expect(meridianUrl("/login", undefined)).toBeNull();
    expect(meridianUrl("/login", "  ")).toBeNull();
    expect(meridianUrl("/login", "not a url")).toBeNull();
  });
});

describe("meridianPublicUrl", () => {
  const site = "https://analytics.iconnect.com.de";
  it("links to Meridian's own host once it has one, not this app's", () => {
    expect(meridianPublicUrl("/login", "https://collection.iconnect.com.de", site)).toBe(
      "https://collection.iconnect.com.de/login",
    );
    expect(meridianPublicUrl("/", "https://collection.iconnect.com.de/", site)).toBe(
      "https://collection.iconnect.com.de/",
    );
  });

  it("falls back to this app's origin for a loopback, plain-http, unset or broken setting", () => {
    for (const meridian of [
      "http://127.0.0.1:8000",
      "https://localhost",
      "http://collection.example",
      undefined,
      " ",
      "nope",
    ]) {
      expect(meridianPublicUrl("/login", meridian, site)).toBe(`${site}/login`);
    }
    expect(meridianPublicUrl("/login", undefined, undefined)).toBeNull();
  });
});
