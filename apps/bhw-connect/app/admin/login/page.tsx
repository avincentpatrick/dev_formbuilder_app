import type { Metadata } from "next";
import { redirect } from "next/navigation";
import { getAdminAuthResult } from "@/lib/db/require-admin";
import { meridianPublicUrl } from "@/lib/meridian-url";

/**
 * The admin sign-in for the whole iconnect site, not only the BHW census, so it carries iconnect's name.
 * The app has no password of its own: its admins sign in with their Meridian (iConnect Collection)
 * account (Meridian's decision D178), on Meridian's own host. Meridian's sign-in takes no return
 * address — one would be an open redirect — so this page says how to come back instead: the
 * "iConnect Analytics" item in Meridian's account menu (that is its label there).
 *
 * Anyone already signed in goes on to `/admin`, whose layout either lets them in or says they are not
 * an admin.
 */
export const dynamic = "force-dynamic";

export const metadata: Metadata = { title: { absolute: "Admin sign in · iconnect" } };

export default async function AdminLoginPage() {
  const result = await getAdminAuthResult();
  if (result.status !== "signed_out") redirect("/admin");

  const signIn = meridianPublicUrl("/login");

  return (
    <div className="mx-auto flex w-full max-w-sm flex-1 flex-col justify-center gap-6 px-4 py-16">
      <div>
        <h1 className="text-xl font-semibold tracking-tight">Admin sign in</h1>
        <p className="mt-1 text-sm text-muted">iconnect administrators only.</p>
      </div>

      <p className="text-sm">
        Sign in with your iConnect Collection account, then come back with{" "}
        <strong>iConnect Analytics</strong> in the menu under your name, at the top right.
      </p>

      {signIn ? (
        <a
          href={signIn}
          className="rounded-md bg-accent px-4 py-2 text-center text-sm font-medium text-accent-foreground"
        >
          Sign in
        </a>
      ) : (
        <p className="text-sm text-muted">
          Sign-in works where this app runs beside Meridian. On a laptop, set BHW_AUTH_MODE=stub.
        </p>
      )}
    </div>
  );
}
