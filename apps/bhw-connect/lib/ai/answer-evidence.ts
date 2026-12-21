/** A request-local index. The provider chooses a field; the server authors its entire claim. */
type Row = Record<string, unknown>;
function object(value: unknown): value is Row {
  return value !== null && typeof value === "object" && !Array.isArray(value);
}

const GEO_TOOLS = new Set([
  "getIndicatorByGeo",
  "compareGeos",
  "getTrainingCoverage",
  "getHonorariumStats",
  "getDataCompleteness",
  "getPeerContext",
  "getAreaProfile",
  "getDistribution",
]);
const GEO_DIMENSION =
  /^(?:geo(Name|Code|Level)|place|category|dimension|year|period|payerLevel|course|trainingType|certType|indicator|unit|among|label|denominator|datasetId|topicSlug|topicLabel|fieldName|smallSample|state|childLevel|threshold|against|parentCode)$/i;

export const EVIDENCE_INSTRUCTION =
  "When a tool returns factTokens, use the token for each requested numerical field on a line by itself. Each token renders the complete labelled observation or sourced graph path. Use the path token for a lineage claim and the passage token to quote document figures with their source. Select fields relevant to the question. Explain the finding and limitations in separate prose without restating figures. For dataset queries include identifying dimensions, reporting period and suppression flag where available.";

export class AnswerEvidence {
  private claims = new Map<string, string>();
  active = false;
  get hasReferences() {
    return this.claims.size > 0;
  }

  forModel(name: string, args: Row, payload: unknown, call: number): unknown {
    if (name === "searchDocuments" && object(payload) && Array.isArray(payload.results)) {
      const factTokens: Record<string, string> = {};
      payload.results.forEach((row, i) => {
        if (!object(row) || typeof row.text !== "string" || typeof row.citation !== "string")
          return;
        const token = `[[fact:${call}:results.${i}.text]]`;
        this.claims.set(token, `“${row.text}” (${row.citation})`);
        factTokens[`results.${i}.text`] = token;
      });
      return { ...payload, factTokens };
    }
    if (
      name === "traverseGraph" &&
      object(payload) &&
      payload.source === "lineage" &&
      Array.isArray(payload.results)
    ) {
      const factTokens: Record<string, string> = {};
      payload.results.forEach((row, i) => {
        if (!object(row) || typeof row.via !== "string") return;
        const path = `results.${i}.via`;
        const token = `[[fact:${call}:${path}]]`;
        this.claims.set(token, row.via);
        factTokens[path] = token;
      });
      return { ...payload, factTokens };
    }
    if (!object(payload) || payload.error || (name !== "queryDataset" && !GEO_TOOLS.has(name)))
      return payload;
    this.active = true;
    const tokens: Record<string, string> = {};
    const register = (
      path: string,
      label: string,
      value: number,
      context: string[],
      unit?: string,
    ) => {
      const token = `[[fact:${call}:${path}]]`;
      tokens[path] = token;
      this.claims.set(
        token,
        `${context.filter(Boolean).join(" · ")} — ${label}: ${value.toLocaleString("en-US", { maximumSignificantDigits: 21 })}${unit ? " " + unit : ""}.`,
      );
    };

    if (name === "queryDataset") {
      const source = String(payload.table);
      const filters = Array.isArray(payload.filtersApplied)
        ? payload.filtersApplied
            .filter(object)
            .map((f) => `${f.column} ${f.op} ${JSON.stringify(f.value) ?? ""}`.trim())
        : [];
      if (typeof payload.matchingRows === "number")
        register("matchingRows", "matching rows", payload.matchingRows, [source, ...filters]);
      const measures = Array.isArray(payload.measures) ? payload.measures : [];
      const units = object(payload.units) ? payload.units : {};
      if (Array.isArray(payload.rows))
        payload.rows.forEach((row, i) => {
          if (!object(row) || row.is_suppressed) return;
          const dimensions = Object.entries(row)
            .filter(
              ([k, v]) =>
                !measures.includes(k) && v != null && ["number", "string"].includes(typeof v),
            )
            .map(([k, v]) => `${k}=${v}`);
          for (const key of measures) {
            const value = row[key];
            if (typeof value === "number")
              register(
                `rows.${i}.${key}`,
                key,
                value,
                [source, ...filters, ...dimensions],
                String(units[key] ?? ""),
              );
          }
        });
    } else {
      const visit = (value: unknown, path: string, context: string[]) => {
        if (Array.isArray(value)) {
          value.forEach((row, i) => visit(row, path + i + ".", context));
          return;
        }
        if (
          !object(value) ||
          value.isSuppressed ||
          value.is_suppressed ||
          value.suppressedBy ||
          value.state === "suppressed" ||
          value.error
        )
          return;
        const dimensions = Object.entries(value)
          .filter(
            ([k, v]) => GEO_DIMENSION.test(k) && ["string", "number", "boolean"].includes(typeof v),
          )
          .map(([k, v]) => `${k}=${v}`);
        const labels = [...new Set([...context, ...dimensions])];
        for (const [key, item] of Object.entries(value)) {
          if (["documents", "ancestors"].includes(key)) continue;
          const field = path + key;
          if (typeof item === "number")
            register(field, field.replace(/\.\d+\./g, "."), item, labels);
          else visit(item, field + ".", labels);
        }
      };
      const context = [name];
      // Only inherit inputs that the named tool actually uses. Prefer the resolved geography.
      const geo = object(payload.geo)
        ? payload.geo
        : object(payload.parent)
          ? payload.parent
          : null;
      if (geo && typeof geo.geoName === "string") context.push(geo.geoName);
      if (name === "getTrainingCoverage" || name === "getHonorariumStats") {
        context.push(String(args.geoCode), String(args.geoLevel));
      }
      if (object(payload.indicator) && typeof payload.indicator.label === "string")
        context.push(payload.indicator.label);
      visit(payload, "", context);
    }
    return { ...payload, factTokens: tokens };
  }

  /** Resolve only complete lines. Inline labels could reassign a valid value to a different place. */
  render(text: string, auditProse: (line: string) => string): string {
    return text
      .split(/\r?\n/)
      .map((line) => {
        const token = line
          .trim()
          .replace(/^(?:[-*] )/, "")
          .replace(/\.$/, "");
        const fact = this.claims.get(token);
        if (fact) return fact;
        if (line.includes("[[fact:")) return "";
        if (!this.active) return auditProse(line);
        return auditProse(line)
          .split(/(?<=[.!?])\s+/)
          .filter((sentence) => !/\d/.test(sentence))
          .join(" ");
      })
      .filter(Boolean)
      .join("\n");
  }
}
