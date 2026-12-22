/**
 * A page of Meridian's, the application this one shares an address with on the testing box
 * (Meridian's ADR-0024): its sign-in, its home, its sign-out. Built from the origin of
 * `NEXT_PUBLIC_SITE_URL`, never from a root-relative string: this app's base path must NOT be added,
 * which is the one thing `withBasePath()` and the base-path census exist to make sure of.
 *
 * Null wherever this app runs without Meridian beside it (a laptop, a preview): `NEXT_PUBLIC_SITE_URL`
 * is set only on the box, so nothing links to a page that is not there.
 */
export function meridianUrl(
  path: string,
  siteUrl: string | undefined = process.env.NEXT_PUBLIC_SITE_URL,
): string | null {
  const trimmed = siteUrl?.trim();
  if (!trimmed) return null;
  try {
    return `${new URL(trimmed).origin}${path}`;
  } catch {
    return null;
  }
}

const LOOPBACK = new Set(["localhost", "127.0.0.1", "[::1]"]);

/**
 * A Meridian page a PERSON opens: its sign-in, its home. Since the domain split (M253) Meridian has its own
 * host (iConnect Collection, `collection.iconnect.com.de`) and this app another (`analytics.`), so the
 * origin of `NEXT_PUBLIC_SITE_URL` is this app's, not Meridian's: a link built from it reached the sign-in
 * only through a redirect, and a phone that failed that hop never got there. `MERIDIAN_INTERNAL_URL` names
 * Meridian's own host (the box's hosts file sends it to 127.0.0.1 for the server's calls), so it is used
 * when it is a public name. Server-side only: that setting is not compiled into the browser's bundle.
 */
export function meridianPublicUrl(
  path: string,
  meridian: string | undefined = process.env.MERIDIAN_INTERNAL_URL,
  siteUrl: string | undefined = process.env.NEXT_PUBLIC_SITE_URL,
): string | null {
  const trimmed = meridian?.trim();
  if (trimmed) {
    try {
      const url = new URL(trimmed);
      if (url.protocol === "https:" && !LOOPBACK.has(url.hostname)) return `${url.origin}${path}`;
    } catch {
      // Fall through to the site's own origin.
    }
  }
  return meridianUrl(path, siteUrl);
}
