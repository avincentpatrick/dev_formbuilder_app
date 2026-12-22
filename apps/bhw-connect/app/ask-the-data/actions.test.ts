import { beforeEach, describe, expect, it, vi } from "vitest";
const { admin, upsert } = vi.hoisted(() => ({ admin: vi.fn(), upsert: vi.fn() }));
vi.mock("@/lib/db/require-admin", () => ({ getStrictAdminUser: admin }));
vi.mock("@/lib/db/service-client", () => ({
  createSupabaseServiceClient: () => ({ from: () => ({ upsert }) }),
}));
vi.mock("next/cache", () => ({ revalidatePath: vi.fn() }));
vi.mock("next/navigation", () => ({
  redirect: (url: string) => {
    throw new Error(`redirect:${url}`);
  },
}));
const { approveOwnAnalysisAccess } = await import("./actions");
const adminId = "00000000-0000-4000-8000-000000000001";
beforeEach(() => {
  vi.clearAllMocks();
  admin.mockResolvedValue({ id: adminId, email: null, role: "admin" });
  upsert.mockResolvedValue({ error: null });
});
describe("an administrator turning Ask the Data on for themselves", () => {
  it("refuses anyone who is not a full administrator, before any write", async () => {
    admin.mockResolvedValueOnce(null);
    await expect(approveOwnAnalysisAccess()).rejects.toThrow("Administrator access required");
    expect(upsert).not.toHaveBeenCalled();
  });
  it("approves the signed-in administrator only, recorded as their own act", async () => {
    await expect(approveOwnAnalysisAccess()).rejects.toThrow("redirect:/ask-the-data");
    expect(upsert).toHaveBeenCalledWith(
      expect.objectContaining({ user_id: adminId, approved: true, updated_by: adminId }),
    );
  });
  it("does not claim success when the write fails", async () => {
    upsert.mockResolvedValueOnce({ error: { message: "offline" } });
    await expect(approveOwnAnalysisAccess()).rejects.toThrow("selfApproval=failed");
  });
});
