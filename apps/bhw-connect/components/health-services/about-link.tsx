"use client";

/** A small "i" beside a figure: opens "About these figures" at the caution that governs it. */
export function AboutLink({ to, about }: { to: string; about: string }) {
  return (
    <a
      href={`#${to}`}
      aria-label={`About these figures: ${about}`}
      title={`About these figures: ${about}`}
      onClick={() => {
        // Opened first, so the browser has somewhere to go.
        const panel = document.getElementById(to)?.closest("details");
        if (panel) panel.open = true;
      }}
      className="ml-2 inline-flex size-6 shrink-0 items-center justify-center rounded-full border border-border align-middle text-xs font-semibold text-muted hover:border-accent hover:text-accent"
    >
      i
    </a>
  );
}
