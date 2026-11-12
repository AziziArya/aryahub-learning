import type { FastifyInstance, FastifyReply, FastifyRequest } from 'fastify';
import { requireAuth } from '../../plugins/guards.ts';
import { changePassword, getUser, listSessions, login, logout, register, requestPasswordReset, resetPassword, revokeOwnSession, updateProfile, type SessionGrant } from './service.ts';
import { changePasswordBody, forgotBody, idParam, loginBody, registerBody, resetBody, updateProfileBody } from './schemas.ts';

export const SESSION_COOKIE = 'ah_session';
export const DEVICE_COOKIE = 'ah_device';

export async function authRoutes(app: FastifyInstance) {
  const { config, db } = app;
  const base = { httpOnly: true, sameSite: 'lax' as const, secure: config.isProduction, path: '/' };

  const client = (req: FastifyRequest) => ({ deviceCookie: req.cookies[DEVICE_COOKIE], userAgent: req.headers['user-agent'] });
  const grantCookies = (reply: FastifyReply, g: SessionGrant) => {
    reply.setCookie(SESSION_COOKIE, g.sessionToken, { ...base, maxAge: config.sessionIdleDays * 86_400 });
    reply.setCookie(DEVICE_COOKIE, g.deviceCookie, { ...base, maxAge: 400 * 86_400 }); // browsers cap cookie lifetime at ~400 days
  };
  const limit = (max: number) => ({ config: { rateLimit: { max, timeWindow: '1 minute' } } });

  app.post('/auth/register', limit(10), async (req, reply) => {
    const g = await register(db, config, registerBody.parse(req.body), client(req));
    grantCookies(reply, g);
    return reply.status(201).send({ user: g.user });
  });

  app.post('/auth/login', limit(20), async (req, reply) => {
    const g = await login(db, config, loginBody.parse(req.body), client(req));
    grantCookies(reply, g);
    return { user: g.user };
  });

  app.post('/auth/logout', async (req, reply) => {
    if (req.auth) logout(db, req.auth);
    reply.clearCookie(SESSION_COOKIE, base);
    return reply.status(204).send();
  });

  app.get('/auth/me', async (req) => ({ user: getUser(db, requireAuth(req).user.id) }));

  app.patch('/me', async (req) => ({ user: updateProfile(db, requireAuth(req).user.id, updateProfileBody.parse(req.body)) }));

  app.post('/auth/change-password', limit(10), async (req, reply) => {
    await changePassword(db, config, requireAuth(req), changePasswordBody.parse(req.body));
    return reply.status(204).send();
  });

  app.post('/auth/forgot-password', limit(5), async (req, reply) => {
    await requestPasswordReset(db, config, app.mailer, forgotBody.parse(req.body).email);
    return reply.status(202).send({ message: 'If an account exists for that email, a reset link has been sent.' });
  });

  app.post('/auth/reset-password', limit(10), async (req, reply) => {
    await resetPassword(db, config, resetBody.parse(req.body));
    return reply.status(204).send();
  });

  app.get('/auth/sessions', async (req) => ({ sessions: listSessions(db, requireAuth(req)) }));

  app.delete('/auth/sessions/:id', async (req, reply) => {
    const auth = requireAuth(req);
    revokeOwnSession(db, auth, idParam.parse(req.params).id);
    return reply.status(204).send();
  });
}
