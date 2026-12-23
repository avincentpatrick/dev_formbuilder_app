"use client";

import type { ReactNode } from "react";
import { usePresentation } from "@/components/present/presentation-context";

/** Words the page says once, said again on a slide: a slide shows nothing of the page around it. */
export function SlideNote({ slide, children }: { slide: string; children: ReactNode }) {
  return usePresentation().activeSlideId === slide ? (
    <p className="mt-3 text-sm text-muted">{children}</p>
  ) : null;
}
