import { meridianUrl } from "@/lib/meridian-url";

export function SignOutButton() {
  const logout = meridianUrl("/logout");
  if (!logout) return null;

  return (
    <a href={logout} className="rounded-md border border-border px-3 py-1.5 text-sm hover:bg-surface">
      Sign out
    </a>
  );
}
