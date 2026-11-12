import { z } from 'zod';

export const email = z.string().trim().toLowerCase().max(254).email();
export const displayName = z.string().trim().min(1).max(60).regex(/^[^\p{C}]+$/u, 'Contains invalid characters.');
export const newPassword = z.string().min(10, 'Use at least 10 characters.').max(128, 'Use at most 128 characters.');

export const registerBody = z.object({ email, password: newPassword, displayName, inviteCode: z.string().max(200).optional() }).strict();
export const loginBody = z.object({ email, password: z.string().min(1).max(128) }).strict();
export const forgotBody = z.object({ email }).strict();
export const resetBody = z.object({ token: z.string().min(20).max(200), password: newPassword }).strict();
export const changePasswordBody = z.object({ currentPassword: z.string().min(1).max(128), newPassword }).strict();

const timezone = z.string().max(64).refine((tz) => {
  try { new Intl.DateTimeFormat('en', { timeZone: tz }); return true; } catch { return false; }
}, 'Unknown timezone.');
export const updateProfileBody = z.object({
  displayName: displayName.optional(),
  timezone: timezone.optional(),
  language: z.string().regex(/^[a-z]{2}(-[A-Z]{2})?$/).optional(),
}).strict().refine((v) => Object.keys(v).length > 0, 'Nothing to update.');

export const idParam = z.object({ id: z.string().uuid() });
