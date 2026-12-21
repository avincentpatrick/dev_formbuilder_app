"use server";

import { revalidatePath } from "next/cache";
import { redirect } from "next/navigation";
import { getStrictAdminUser } from "@/lib/db/require-admin";
import { createSupabaseServiceClient } from "@/lib/db/service-client";

/**
 * An administrator turns Ask the Data on for their own account, from the page that told them it was
 * off. Admin status still grants no analysis access by itself (`lib/db/require-analysis.ts`): this
 * writes the same explicit approval record `/admin/analysis-users` writes, for the signed-in admin
 * only — no user id is read from the form — and it can be revoked there like any other.
 */
export async function approveOwnAnalysisAccess() {
  const admin = await getStrictAdminUser();
  if (!admin) throw new Error("Administrator access required.");
  const { error } = await createSupabaseServiceClient().from("analysis_users").upsert({
    user_id: admin.id,
    approved: true,
    updated_by: admin.id,
    updated_at: new Date().toISOString(),
  });
  if (error) redirect("/ask-the-data?selfApproval=failed");
  revalidatePath("/ask-the-data");
  revalidatePath("/admin/analysis-users");
  redirect("/ask-the-data");
}
