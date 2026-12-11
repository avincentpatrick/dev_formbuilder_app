// Collection's pages live at its origin, independent of the Analytics base path.
export function meridianUrl(path: string): string | null {
  const url = process.env.NEXT_PUBLIC_COLLECTION_URL?.trim() || process.env.NEXT_PUBLIC_SITE_URL?.trim();
  if (!url) return null;
  try {
    return `${new URL(url).origin}${path}`;
  } catch {
    return null;
  }
}
