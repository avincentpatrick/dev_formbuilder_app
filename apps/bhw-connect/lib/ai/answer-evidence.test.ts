import { describe, expect, it } from "vitest";
import { AnswerEvidence } from "./answer-evidence";
import { routeByRules, routeSystemFacts } from "./route";

describe("ordinary chat evidence", () => {
  it("binds the selected field to its row, scope, period and unit", () => {
    const evidence = new AnswerEvidence();
    const data = {
      table: "coverage",
      rows: [
        { place: "Cebu", year: 2025, trained: 42, accredited: 17 },
        { place: "Basilan", year: 2025, trained: 12, accredited: 9 },
        { place: "Other", is_suppressed: true, trained: 4 },
      ],
      units: { trained: "workers" },
      measures: ["trained", "accredited"],
    };
    const model = evidence.forModel("queryDataset", {}, data, 1) as {
      factTokens: Record<string, string>;
    };
    const token = model.factTokens["rows.0.trained"];
    expect(model.factTokens["rows.2.trained"]).toBeUndefined();
    expect(
      evidence.render(
        [
          token,
          "Basilan has 42 trained workers.",
          "Cebu has 42 accredited workers.",
          "Basilan: " + token,
          "[[fact:90:x]]",
        ].join("\n"),
        (x) => x,
      ),
    ).toBe("coverage · place=Cebu · year=2025 — trained: 42 workers.");
  });

  it.each([
    ["What feeds this table?", "out"],
    ["What depends on this table?", "in"],
  ])("routes %s", (question, direction) => {
    const route = routeByRules(question, []);
    expect(route?.lane).toBe("lineage");
    expect(routeSystemFacts(route!, question)).toContain("direction " + direction);
  });

  it("keeps the direction and source from the returned graph path verbatim", () => {
    const evidence = new AnswerEvidence();
    const via = "fact ←derived-from— aggregate [r15]";
    evidence.forModel("traverseGraph", {}, { source: "lineage", results: [{ via }] }, 2);
    expect(evidence.render("[[fact:2:results.0.via]]", () => "")).toBe(via);
  });
});
