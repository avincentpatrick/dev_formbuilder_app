// BHW_BENCH_URL is the full approved chat endpoint, including any /bhw-connect prefix.
// BHW_BENCH_COOKIE holds an approved user's Cookie header. Run on each revision against the
// same data snapshot. Redirects are refused so the credential stays at the specified endpoint.
// Output is JSON lines for side-by-side review. A failed check sets a non-zero exit code.
import { pathToFileURL } from "node:url";

// Numerical anchors come from the dashboard fixtures in the August 28 and September 5
// regression migrations. Review the source snapshot before refreshing an expected value.
export const cases = [
  [
    "accreditation",
    "What share of validated BHW profiles nationally are accredited?",
    [/71\.57/, /accredit/i],
  ],
  [
    "region",
    "What is the accreditation rate in Region VII?",
    [/66\.72/, /region|Central Visayas/i],
  ],
  [
    "coverage",
    "How many barangays are on the 2025 UUC for PHC list, and out of how many?",
    [/\b5991\b/, /\b41958\b/],
  ],
  ["listed", "How many barangays are on the UUC for PHC list in total?", [/\b5991\b/]],
  [
    "criteria",
    "Which routes carried barangays onto the 2025 UUC for PHC list?",
    [/conflict/i, /health/i, /4ps|four.ps/i, /indigenous|route.ip/i],
  ],
  ["workers", "How many BHWs serve the barangays on the UUC for PHC list?", [/\b48485\b/]],
  ["profiling", "How many BHWs are there to profile nationally?", [/\b310493\b/]],
  ["certification", "What share of BHWs hold TESDA BHS NC II certification?", [/2\.84/, /tesda/i]],
  [
    "honorarium",
    "What is the median honorarium in 4th-class municipalities?",
    [/541\.67/, /median/i],
  ],
  ["workload", "How many households does a typical BHW cover?", [/\b52\b/, /household/i]],
  [
    "geographic comparison",
    "Compare the validated BHW counts in Leyte's 1st and Quezon City's 3rd congressional districts.",
    [/leyte/i, /\b1495\b/, /quezon/i, /\b37\b/],
  ],
  [
    "upstream",
    "What feeds table:agg_honorarium? Cite a derived-from path.",
    [/fact_honorarium/, /derived-from/, /\[.+?\]/],
    "out",
  ],
  [
    "downstream",
    "What depends on table:fact_honorarium? Cite a derived-from path.",
    [/agg_honorarium/, /derived-from/, /\[.+?\]/],
    "in",
  ],
  [
    "supersession",
    "Which circular was in force for the 2025 UUC for PHC list? Check the superseded GIDA list.",
    [/2025-0549/i, /supersed|replac/i],
    "supersedes",
  ],
  [
    "missing coverage",
    "How many BHWs are in Cavite's 3rd congressional district?",
    [/gap|unavailable|no (?:matching |live )?(?:data|rows)|uncovered|missing/i],
  ],
  [
    "follow-up",
    [
      "What is the accreditation rate in Region VII?",
      "And for the previous year in the same region?",
    ],
    [/region|central visayas/i, /previous|2024|earlier|prior/i],
  ],
];

export async function benchmark(endpoint, cookie, report = console.log) {
  let failed = 0;
  for (const [category, question, anchors, direction] of cases) {
    const messages = [];
    let scope = null;
    const turns = [];
    let answer;
    let calls;
    for (const turn of [question].flat()) {
      messages.push({ role: "user", content: turn });
      const res = await fetch(endpoint, {
        method: "POST",
        redirect: "error",
        signal: AbortSignal.timeout(180000),
        headers: { "Content-Type": "application/json", Cookie: cookie },
        body: JSON.stringify({ messages, carriedScope: scope }),
      });
      if (!res.ok) throw new Error(`Chat returned HTTP ${res.status} for ${category}`);
      const events = (await res.text())
        .trim()
        .split("\n")
        .map((line) => JSON.parse(line));
      answer = events.find((e) => e.type === "message")?.content ?? "";
      calls = events.filter((e) => e.type === "tool_call");
      scope = events.find((e) => e.type === "route")?.route?.scope ?? null;
      turns.push({
        question: turn,
        answer,
        scope,
        provider: events.find((e) => e.type === "message")?.provider,
        calls,
        citations: events.find((e) => e.type === "citations")?.citations?.map((c) => c.label),
      });
      if (!answer) break;
      messages.push({ role: "assistant", content: answer });
    }
    const normalized = answer.replace(/(?<=\d),(?=\d)/g, "");
    const missed = anchors.filter((pattern) => !pattern.test(normalized)).map(String);
    if (category === "geographic comparison") {
      for (const [place, value] of [
        ["leyte", "1495"],
        ["quezon", "37"],
      ]) {
        const sameClaim = normalized
          .split(/\n|(?<=[.!?])\s/)
          .some(
            (line) =>
              line.toLowerCase().includes(place) && new RegExp("\\b" + value + "\\b").test(line),
          );
        if (!sameClaim) missed.push(place + " missing its expected count");
      }
    }
    if (
      direction &&
      !calls.some(
        (c) =>
          c.name === "traverseGraph" &&
          (direction === "supersedes"
            ? c.args.relations?.includes("supersedes") && c.args.direction === "in"
            : (c.args.direction ?? "out") === direction),
      )
    )
      missed.push("expected graph traversal: " + direction);
    if (
      category === "missing coverage" &&
      /\b(?:zero|0) BHWs\b/i.test(answer) &&
      !/cannot|does not|not mean/i.test(answer)
    )
      missed.push("claims zero workers");
    if (!answer || missed.length) failed++;
    report(
      JSON.stringify({
        category,
        question,
        answer,
        turns,
        missed,
        checksPassed: Boolean(answer) && !missed.length,
      }),
    );
  }
  return failed;
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  if (process.argv.includes("--list"))
    console.log(cases.map(([name, q]) => [name, ...[q].flat()].join(" | ")).join("\n"));
  else {
    const { BHW_BENCH_URL, BHW_BENCH_COOKIE } = process.env;
    if (!BHW_BENCH_URL || !BHW_BENCH_COOKIE)
      throw new Error("Set BHW_BENCH_URL and BHW_BENCH_COOKIE for an approved chat session.");
    const url = new URL(BHW_BENCH_URL);
    if (
      url.protocol !== "https:" &&
      !(url.protocol === "http:" && ["localhost", "127.0.0.1", "[::1]"].includes(url.hostname))
    )
      throw new Error("Use HTTPS or a local endpoint.");
    process.exitCode = (await benchmark(url, BHW_BENCH_COOKIE)) ? 1 : 0;
  }
}
