"use client";

import { IconnectMark } from "@/components/branding/iconnect-logo";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { useState } from "react";
import { aboutNavLinks, primaryNavLinks } from "./nav-links";
import { SiteBreadcrumbBar } from "./site-breadcrumbs";
import { SettingsMenu } from "@/components/settings/settings-menu";

/**
 * Admin, Ask the Data and the dataset maps serve the whole iconnect site, not only the BHW census, so they carry
 * iconnect's name and leave out the census section's own navigation.
 */
export function isSiteWidePath(pathname: string): boolean {
  return (
    pathname === "/map" ||
    pathname === "/admin" ||
    pathname.startsWith("/admin/") ||
    pathname === "/ask-the-data" ||
    pathname.startsWith("/ask-the-data/")
  );
}

const SITE_WIDE_LINKS = [
  { href: "/ask-the-data", label: "Ask the Data" },
  { href: "/admin", label: "Admin" },
];

function NavLink({ href, label }: { href: string; label: string }) {
  const pathname = usePathname();
  const isActive = href === "/" ? pathname === "/" : pathname.startsWith(href);

  return (
    <Link
      href={href}
      aria-current={isActive ? "page" : undefined}
      className={`rounded-md px-3 py-2 text-sm font-medium transition-colors hover:bg-surface ${
        isActive ? "text-accent" : "text-foreground"
      }`}
    >
      {label}
    </Link>
  );
}

/**
 * `meridianHome` is Meridian's home (iConnect Collection, Meridian's decision D179: its account menu links
 * here, and this header links back), worked out on the server by the root layout because Meridian's own host
 * is a server setting (`lib/meridian-url.ts`). Null off the box, where no Meridian runs.
 */
export function Header({ meridianHome = null }: { meridianHome?: string | null } = {}) {
  const pathname = usePathname();
  const [mobileOpen, setMobileOpen] = useState(false);
  const [lastPathname, setLastPathname] = useState(pathname);

  if (pathname !== lastPathname) {
    setLastPathname(pathname);
    setMobileOpen(false);
  }

  // The iconnect portal ("/"), the 2026 BHW Profiling Status section
  // ("/profiling-status/*"), the UUC for PHC section ("/uuc-phc/*") and the health facilities
  // section ("/facilities/*") each supply their own slim chrome, so the census (BHW Connect)
  // header is suppressed on all of them.
  if (
    pathname === "/" ||
    pathname === "/catalog" ||
    pathname.startsWith("/profiling-status") ||
    pathname.startsWith("/uuc-phc") ||
    pathname.startsWith("/facilities") ||
    pathname.startsWith("/health-services")
  )
    return null;

  const siteWide = isSiteWidePath(pathname);
  const sectionLinks = siteWide ? SITE_WIDE_LINKS : primaryNavLinks;
  const mobileLinks = siteWide ? SITE_WIDE_LINKS : [...primaryNavLinks, ...aboutNavLinks];

  return (
    <header className="border-b border-border bg-background">
      <div className="mx-auto flex max-w-6xl items-center justify-between px-4 py-3 sm:px-6">
        <Link
          href={siteWide ? "/" : "/bhw"}
          className="flex items-center gap-2 text-lg font-semibold tracking-tight"
        >
          <IconnectMark />
          <span>{siteWide ? "iconnect" : "BHW Connect"}</span>
        </Link>

        <nav aria-label="Primary" className="hidden items-center gap-1 md:flex">
          {sectionLinks.map((link) => (
            <NavLink key={link.href} {...link} />
          ))}
          {!siteWide && (
            <details className="group relative">
              <summary className="cursor-pointer list-none rounded-md px-3 py-2 text-sm font-medium hover:bg-surface [&::-webkit-details-marker]:hidden">
                About
              </summary>
              <div className="absolute right-0 z-10 mt-1 w-48 rounded-md border border-border bg-background py-1 shadow-md">
                {aboutNavLinks.map((link) => (
                  <Link
                    key={link.href}
                    href={link.href}
                    className="block px-3 py-2 text-sm hover:bg-surface"
                  >
                    {link.label}
                  </Link>
                ))}
              </div>
            </details>
          )}
          {/* The way back up to the portal. The census section's "Home" points at
              /bhw, so without this the only route to "/" was a footer link below
              a very long page — the sibling sections have carried this link in
              their own headers all along. */}
          <Link
            href="/"
            className="rounded-md px-3 py-2 text-sm font-medium text-muted hover:bg-surface hover:text-foreground"
          >
            ← iconnect
          </Link>
          {meridianHome && (
            <a
              href={meridianHome}
              className="rounded-md px-3 py-2 text-sm font-medium text-muted hover:bg-surface hover:text-foreground"
            >
              iConnect Collection
            </a>
          )}
          <SettingsMenu />
        </nav>

        <div className="flex items-center gap-1 md:hidden">
          <SettingsMenu />
          <button
            type="button"
            className="rounded-md p-2"
            aria-expanded={mobileOpen}
            aria-controls="mobile-nav"
            aria-label={mobileOpen ? "Close menu" : "Open menu"}
            onClick={() => setMobileOpen((open) => !open)}
          >
            <svg
              aria-hidden="true"
              viewBox="0 0 24 24"
              width="24"
              height="24"
              fill="none"
              stroke="currentColor"
              strokeWidth="2"
              strokeLinecap="round"
            >
              {mobileOpen ? (
                <path d="M6 6l12 12M6 18L18 6" />
              ) : (
                <path d="M4 6h16M4 12h16M4 18h16" />
              )}
            </svg>
          </button>
        </div>
      </div>

      {mobileOpen && (
        <nav id="mobile-nav" aria-label="Primary" className="border-t border-border md:hidden">
          <ul className="flex flex-col px-4 py-2 sm:px-6">
            {mobileLinks.map((link) => (
              <li key={link.href}>
                <Link
                  href={link.href}
                  className="block rounded-md px-3 py-2.5 text-sm font-medium hover:bg-surface"
                >
                  {link.label}
                </Link>
              </li>
            ))}
            <li>
              <Link
                href="/"
                className="block rounded-md px-3 py-2.5 text-sm font-medium text-muted hover:bg-surface hover:text-foreground"
              >
                ← iconnect
              </Link>
            </li>
            {meridianHome && (
              <li>
                <a
                  href={meridianHome}
                  className="block rounded-md px-3 py-2.5 text-sm font-medium text-muted hover:bg-surface hover:text-foreground"
                >
                  iConnect Collection
                </a>
              </li>
            )}
          </ul>
        </nav>
      )}

      <SiteBreadcrumbBar />
    </header>
  );
}
