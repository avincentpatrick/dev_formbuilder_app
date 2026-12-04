import Link from "next/link";
import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { readNhfrRecord } from "@/lib/db/nhfr-record";
import { getGeoByCode } from "@/lib/db/geo";
import { facilityRecordReturn } from "@/lib/facilities/record-navigation";
import { licensingLabel } from "@/lib/facilities/licensing-label";
import { formatCount } from "@/lib/format";
export const dynamic = "force-dynamic";
export const metadata: Metadata = {
  title: "Facility snapshot record",
  robots: { index: false, follow: true },
};
type Props = {
  params: Promise<{ snapshot: string; facilityCode: string }>;
  searchParams: Promise<{ returnTo?: string | string[] }>;
};
export default async function FacilityRecordPage({ params, searchParams }: Props) {
  const [{ snapshot, facilityCode }, { returnTo }] = await Promise.all([params, searchParams]);
  const result = await readNhfrRecord(snapshot, facilityCode);
  if (result.state === "missing") notFound();
  if (result.state !== "available") throw new Error("Facility record read unavailable");
  const { facility: f, citymunCode } = result.value;
  const geo = await getGeoByCode(citymunCode);
  const backHref = facilityRecordReturn(returnTo, citymunCode);
  const fields = [
    ["Facility code", f.facilityCode],
    ["Facility type", f.facilityType || "Not stated"],
    ["Ownership", [f.ownershipMajor, f.ownershipSub].filter(Boolean).join(" · ") || "Not stated"],
    [geo ? "City / municipality" : "City / municipality code", geo?.geoName ?? citymunCode],
    ["Barangay recorded in source", f.barangayName?.trim() || "Not stated"],
    ["Recorded bed capacity", f.bedCapacity > 0 ? formatCount(f.bedCapacity) : "Not recorded"],
    ["Licensing label in this snapshot", licensingLabel(f.licensingStatus)],
  ];
  return (
    <div className="space-y-6" data-testid="facility-snapshot-record">
      <Link href={backHref} className="inline-flex min-h-11 items-center text-sm underline">
        ← Back to facility list
      </Link>
      <header className="space-y-2">
        <p className="text-sm font-medium text-accent">Facility snapshot record · September 2026</p>
        <h1 className="break-words text-2xl font-semibold tracking-tight sm:text-3xl">
          {f.facilityName || "Name not stated"}
        </h1>
        <p className="text-sm text-muted">
          As recorded in the DOH National Health Facility Registry. This is a snapshot, not a
          statement of current operations.
        </p>
      </header>
      <dl className="divide-y divide-border rounded-lg border border-border px-4 sm:px-6">
        {fields.map(([label, value]) => (
          <div key={label} className="grid gap-1 py-4 sm:grid-cols-[13rem_1fr] sm:gap-6">
            <dt className="text-sm text-muted">{label}</dt>
            <dd className="min-w-0 break-words font-medium">{value}</dd>
          </div>
        ))}
      </dl>
      <section aria-label="How to read this record" className="space-y-2 text-sm text-muted">
        <h2 className="font-semibold text-foreground">How to read this record</h2>
        <p>
          Recorded beds do not establish available beds, staffing or services. “Not recorded” means
          no positive bed capacity in this snapshot.
        </p>
        <p>
          The licensing label reflects the source snapshot, not current compliance. Missing
          licensing status does not mean unlicensed.
        </p>
        <p>
          Barangay assignments and representative map points do not identify an exact facility
          address. A missing barangay does not mean the facility is absent.
        </p>
      </section>
      <section aria-label="Record source" className="space-y-2 border-t border-border pt-4 text-sm">
        <h2 className="font-semibold">Source and snapshot</h2>
        <p>
          Department of Health · National Health Facility Registry · September 2026 snapshot,
          retrieved 5 September 2026.
        </p>
        <p className="text-muted">
          This link identifies the record in this snapshot only. It does not establish identity or
          changes across later registry exports.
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
