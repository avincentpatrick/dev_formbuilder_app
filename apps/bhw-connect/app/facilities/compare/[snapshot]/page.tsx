import Link from "next/link";
import type { Metadata } from "next";
import { readNhfrComparison } from "@/lib/db/nhfr-comparison";
import { getGeoByCode } from "@/lib/db/geo";
import { comparisonFields } from "@/lib/facilities/comparison";
import { facilityRecordReturn, facilityRecordHref } from "@/lib/facilities/record-navigation";
import { withBasePath } from "@/lib/base-path";
export const dynamic = "force-dynamic";
export const metadata: Metadata = {
  title: "Compare facility snapshot records",
  robots: { index: false, follow: true },
};
type Props = {
  params: Promise<{ snapshot: string }>;
  searchParams: Promise<{
    area?: string | string[];
    facility?: string | string[];
    returnTo?: string | string[];
  }>;
};
export default async function ComparisonPage({ params, searchParams }: Props) {
  const [{ snapshot }, query] = await Promise.all([params, searchParams]);
  const codes = typeof query.facility === "string" ? [query.facility] : query.facility;
  const back =
    typeof query.area === "string" && /^\d{7}$/.test(query.area)
      ? facilityRecordReturn(query.returnTo, query.area)
      : "/facilities";
  const result = await readNhfrComparison(snapshot, query.area, codes);
  if (result.state === "failed") throw new Error("Facility comparison read unavailable");
  if (result.state !== "available")
    return (
      <div className="space-y-4">
        <h1 className="text-2xl font-semibold">Comparison unavailable</h1>
        <p>
          {result.state === "invalid"
            ? "Select two or three distinct facilities from one municipality in the September 2026 snapshot."
            : "One or more selected records are not available in this municipality and snapshot. No partial comparison is shown."}
        </p>
        <Link href={back} className="inline-flex min-h-11 items-center underline">
          Back to facility list
        </Link>
      </div>
    );
  const geo = await getGeoByCode(result.area);
  const facilities = result.records.map((r) => r.facility);
  const fields = facilities.map(comparisonFields);
  const csv = new URLSearchParams({ snapshot, area: result.area });
  facilities.forEach((f) => csv.append("facility", f.facilityCode));
  return (
    <div className="space-y-6" data-testid="facility-comparison">
      <Link href={back} className="inline-flex min-h-11 items-center underline">
        ← Back to facility list
      </Link>
      <header className="space-y-2">
        <h1 className="text-2xl font-semibold">Compare facility records</h1>
        <p>
          {geo?.geoName ?? result.area} · September 2026 snapshot · {facilities.length} facilities
        </p>
        <p className="text-sm text-muted">
          Compare recorded attributes, not quality or current service availability. This view does
          not rank facilities.
        </p>
      </header>
      <a
        href={withBasePath(`/api/export/facilities/comparison?${csv}`)}
        className="inline-flex min-h-11 items-center rounded border border-border px-3 text-sm underline"
      >
        Download comparison (CSV)
      </a>
      <div
        className="hidden overflow-x-auto rounded border border-border md:block"
        role="region"
        aria-label="Facility comparison table"
        tabIndex={0}
      >
        <table className="w-full table-fixed text-sm">
          <caption className="sr-only">Facility attributes in the September 2026 snapshot</caption>
          <thead>
            <tr>
              <th scope="col" className="p-3 text-left">
                Recorded attribute
              </th>
              {facilities.map((f) => (
                <th scope="col" key={f.facilityCode} className="break-words p-3 text-left">
                  <Link
                    href={facilityRecordHref(f.facilityCode, back)}
                    prefetch={false}
                    className="underline"
                  >
                    {f.facilityName || "Name not stated"}
                  </Link>
                </th>
              ))}
            </tr>
          </thead>
          <tbody>
            {fields[0].map(([label], i) => (
              <tr key={label} className="border-t border-border">
                <th scope="row" className="p-3 text-left font-medium">
                  {label}
                </th>
                {facilities.map((f, j) => (
                  <td key={f.facilityCode} className="break-words p-3 align-top">
                    {fields[j][i][1]}
                  </td>
                ))}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      <div className="space-y-4 md:hidden" aria-label="Facility attributes for comparison">
        {fields[0].map(([label], i) => (
          <section key={label} className="rounded border border-border p-3">
            <h2 className="mb-2 font-semibold">{label}</h2>
            <dl className="divide-y divide-border">
              {facilities.map((f, j) => (
                <div key={f.facilityCode} className="space-y-1 py-3">
                  <dt className="break-words text-sm text-muted">
                    {f.facilityName || "Name not stated"}
                  </dt>
                  <dd className="break-words font-medium">{fields[j][i][1]}</dd>
                </div>
              ))}
            </dl>
          </section>
        ))}
      </div>
      <section aria-label="Comparison source and limits" className="space-y-2 text-sm text-muted">
        <h2 className="font-semibold text-foreground">Source and interpretation</h2>
        <p>
          DOH National Health Facility Registry · September 2026 snapshot, retrieved 5 September
          2026.
        </p>
        <p>
          Recorded beds do not establish available beds, staffing or services. “Not recorded” means
          no positive bed capacity in this snapshot.
        </p>
        <p>
          Licensing labels describe this snapshot, not current compliance. Missing status does not
          mean unlicensed. Barangays and representative points are not exact facility addresses.
        </p>
        <Link
          href="/facilities/methodology"
          className="inline-flex min-h-11 items-center underline"
        >
          Read the source and methodology notes
        </Link>
      </section>
    </div>
  );
}
