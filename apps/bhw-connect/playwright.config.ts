import { defineConfig } from "@playwright/test";

// Set by CI's bhw-connect job, which has already built the app under /bhw-connect, started it against
// the seeded database and rendered five pages. It ends in a slash, and the specs navigate with relative
// paths ("explore", not "/explore"), because a leading slash would drop the /bhw-connect prefix.
const externalBaseURL = process.env.BHW_E2E_BASE_URL;

// The FHSIS and UUC for PHC pages' additions are off unless the server is told otherwise
// (docs/DASHBOARD_VISUALS.md). Beside the server CI started, a second copy of the same build runs with
// them on, so both positions are tested.
const DASHBOARDS_PORT = 3102;
const DATA_URL = process.env.SUPABASE_REST_URL ?? "http://127.0.0.1:3001";
const prefix = externalBaseURL ? new URL(externalBaseURL).pathname : "/";
const dashboardsURL = `http://127.0.0.1:${DASHBOARDS_PORT}${prefix}`;
const ON_ONLY = /dashboard-visuals\.spec\.ts/;

export default defineConfig({
  testDir: "./e2e",
  timeout: 30_000,
  fullyParallel: true,
  retries: process.env.CI ? 1 : 0,
  reporter: process.env.CI ? "github" : "list",
  use: {
    baseURL: externalBaseURL ?? "http://localhost:3100/",
    trace: "retain-on-failure",
    // Use the browser pre-installed in this environment rather than downloading
    // the default headless-shell variant. CI has its own browsers via the
    // official Playwright GitHub Action instead (see .github/workflows/ci.yml).
    launchOptions: process.env.CI ? {} : { executablePath: "/opt/pw-browsers/chromium" },
  },
  projects: externalBaseURL
    ? [
        { name: "default", testIgnore: ON_ONLY },
        {
          name: "dashboard-visuals",
          testMatch: [ON_ONLY, /health-services\.spec\.ts/],
          use: { baseURL: dashboardsURL },
        },
      ]
    : [{ name: "default", testIgnore: ON_ONLY }],
  webServer: externalBaseURL
    ? {
        command: "node .next/standalone/server.js",
        url: dashboardsURL,
        timeout: 60_000,
        env: {
          BHW_VISUALS_DASHBOARDS: "on",
          PORT: String(DASHBOARDS_PORT),
          HOSTNAME: "127.0.0.1",
          // Both are read when the server runs (lib/db/data-plane.ts), and must be what the build was
          // given: by default the address CI's PostgREST answers on.
          NEXT_PUBLIC_SUPABASE_URL: DATA_URL,
          SUPABASE_REST_URL: DATA_URL,
        },
      }
    : {
        command: "npm run build && npm run start -- -p 3100",
        url: "http://localhost:3100",
        reuseExistingServer: !process.env.CI,
        timeout: 180_000,
      },
});
