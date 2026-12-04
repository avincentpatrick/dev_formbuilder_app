import Link from "next/link";
export default function RecordNotFound() {
  return (
    <div className="space-y-4">
      <h1 className="text-2xl font-semibold">Facility record not found in this snapshot</h1>
      <p>
        Check the snapshot and full facility code, or select a record from the facility list. No
        other snapshot or similarly named facility has been substituted.
      </p>
      <Link href="/facilities" className="inline-flex min-h-11 items-center underline">
        Browse health facilities
      </Link>
    </div>
  );
}
