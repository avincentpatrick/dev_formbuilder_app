import { expect, it, vi } from "vitest";
import { parse } from "csv-parse/sync";
import ExcelJS from "exceljs";
import { GET } from "./route";
const mock = vi.hoisted(() => ({ read: vi.fn() }));
vi.mock("@/lib/db/nhfr-exploration", () => ({ getNhfrExploration: mock.read }));
const input = {
  code: "0102801",
  name: "Synthetic town",
  expected: 1,
  expectedBarangays: 2,
  outlineUrl: null,
  facilities: [
    {
      facilityCode: "f1",
      facilityName: "=Synthetic clinic",
      facilityType: "Clinic",
      ownershipMajor: "Government",
      ownershipSub: null,
      barangayGeoCode: "b1",
      barangayName: "One",
      bedCapacity: 0,
      licensingStatus: null,
    },
  ],
  barangays: [
    { geoCode: "b1", geoName: "One" },
    { geoCode: "b2", geoName: "Empty" },
  ],
  centroids: [["b1", [120, 14]]],
};
it.each([
  { scope: "", ownership: "All ownership", records: ["Government", "Private"] },
  { scope: "&ownership=Government", ownership: "Government", records: ["Government"] },
  { scope: "&ownership=Private&search=no-match", ownership: "Private", records: [] },
])(
  "keeps facility ownership separate from export scope ($scope)",
  async ({ scope, ownership, records }) => {
    mock.read.mockResolvedValue({
      ...input,
      expected: 2,
      facilities: [
        input.facilities[0],
        { ...input.facilities[0], facilityCode: "f2", ownershipMajor: "Private" },
      ],
    });
    const csv = await GET(
      new Request(`http://localhost/?code=0102801&format=csv&table=facilities${scope}`),
    );
    expect(csv.status).toBe(200);
    const text = await csv.text();
    const raw = parse(text, { bom: true });
    expect(new Set(raw[0]).size).toBe(raw[0].length);
    expect(raw[0].slice(0, 6)).toEqual([
      "Facility code",
      "Facility",
      "Type",
      "Ownership",
      "Barangay",
      "Barangay code",
    ]);
    const parsed = parse<Record<string, string>>(text, { bom: true, columns: true });
    expect(parsed.filter((r) => r["Facility code"]).map((r) => r.Ownership)).toEqual(records);
    expect(parsed.every((r) => r["Ownership filter"] === ownership)).toBe(true);
    if (!records.length) expect(parsed).toHaveLength(1); // Metadata-only zero-result row.

    const xlsx = await GET(
      new Request(`http://localhost/?code=0102801&format=xlsx&table=facilities${scope}`),
    );
    expect(xlsx.status).toBe(200);
    const book = new ExcelJS.Workbook();
    await book.xlsx.load(await xlsx.arrayBuffer());
    const sheet = book.getWorksheet("facilities")!;
    expect(sheet.getRow(1).getCell(4).value).toBe("Ownership");
    expect(sheet.rowCount).toBe(records.length + 1);
    expect(records.map((_, i) => sheet.getRow(i + 2).getCell(4).value)).toEqual(records);
    const about = new Map<string, unknown>();
    book
      .getWorksheet("About")!
      .eachRow((r) => about.set(String(r.getCell(1).value), r.getCell(2).value));
    expect(about.get("Ownership filter")).toBe(ownership);
    expect(about.has("Ownership")).toBe(false);
    expect(about.get("Snapshot")).toBe("September 2026");
  },
);

it("uses unique scope headers for barangay CSVs too", async () => {
  mock.read.mockResolvedValue(input);
  const response = await GET(
    new Request("http://localhost/?code=0102801&format=csv&table=barangays"),
  );
  const rows = parse(await response.text(), { bom: true });
  expect(new Set(rows[0]).size).toBe(rows[0].length);
  expect(rows[0]).toContain("Ownership filter");
  expect(rows[0]).not.toContain("Ownership");
});
it("generates real selected-map PNG/SVG/PDF/PPTX and complete CSV/XLSX tables", async () => {
  mock.read.mockResolvedValue(input);
  for (const format of ["png", "svg", "pdf", "pptx", "csv", "xlsx"]) {
    const response = await GET(
      new Request(
        `http://localhost/api/export/facilities/exploration?code=0102801&type=Clinic&format=${format}`,
      ),
    );
    expect(response.status).toBe(200);
    const bytes = new Uint8Array(await response.arrayBuffer());
    expect(bytes.length).toBeGreaterThan(100);
    const text = new TextDecoder().decode(bytes);
    if (format === "png") expect([...bytes.slice(0, 4)]).toEqual([137, 80, 78, 71]);
    if (format === "pdf") expect(text.startsWith("%PDF")).toBe(true);
    if (format === "pptx" || format === "xlsx") expect(text.startsWith("PK")).toBe(true);
    if (format === "csv") {
      expect(text).toContain("Empty");
      expect(text).toContain("Geometry unavailable");
      expect(text).toContain("September 2026");
    }
    if (format === "svg") expect(text).toContain("not buildings");
  }
});
it("applies selected barangay and search only to facility downloads and escapes formula cells", async () => {
  mock.read.mockResolvedValue(input);
  const response = await GET(
    new Request(
      "http://localhost/?code=0102801&format=csv&table=facilities&barangay=b1&search=clinic",
    ),
  );
  expect(await response.text()).toContain("'=Synthetic clinic");
  const empty = await GET(
    new Request("http://localhost/?code=0102801&format=csv&table=facilities&barangay=b2"),
  );
  const text = await empty.text();
  expect(text).not.toContain("Synthetic clinic");
  expect(text).toContain("September 2026");
});
it("rejects bad selections and returns unavailable on failed inventory", async () => {
  expect((await GET(new Request("http://localhost/?code=bad&format=csv"))).status).toBe(400);
  mock.read.mockResolvedValue(input);
  expect(
    (await GET(new Request("http://localhost/?code=0102801&type=Unknown&format=csv"))).status,
  ).toBe(400);
  mock.read.mockResolvedValue(null);
  expect((await GET(new Request("http://localhost/?code=0102801&format=csv"))).status).toBe(503);
});
