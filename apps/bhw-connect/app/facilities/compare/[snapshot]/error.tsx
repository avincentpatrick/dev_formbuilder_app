"use client";
import Link from "next/link";
export default function ComparisonError({ reset }: { reset: () => void }) {
  return (
    <div className="space-y-4">
      <h1 className="text-2xl font-semibold">Facility comparison temporarily unavailable</h1>
      <p role="alert">
        The comparison could not be loaded. This does not mean it is absent from the snapshot.
      </p>
      <button onClick={reset} className="min-h-11 rounded border border-border px-4">
        Try again
      </button>
      <Link href="/facilities" className="ml-4 inline-flex min-h-11 items-center underline">
        Browse health facilities
      </Link>
    </div>
  );
}
