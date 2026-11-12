import type { FastifyRequest } from 'fastify';
import { forbidden, unauthorized } from '../lib/errors.ts';
import type { AuthContext } from '../modules/auth/service.ts';

/** preHandler: the caller must hold a valid session. Returns the context for convenience. */
export function requireAuth(req: FastifyRequest): AuthContext {
  if (!req.auth) throw unauthorized();
  return req.auth;
}

/** preHandler: the caller must be an active admin. The role comes from the database on every request, never from the client. */
export function requireAdmin(req: FastifyRequest): AuthContext {
  const auth = requireAuth(req);
  if (auth.user.role !== 'admin') throw forbidden('This area is for administrators.');
  return auth;
}
