import cookie from '@fastify/cookie';
import helmet from '@fastify/helmet';
import rateLimit from '@fastify/rate-limit';
import Fastify, { type FastifyInstance } from 'fastify';
import { ZodError } from 'zod';
import type { Config } from './config.ts';
import type { Db } from './db/index.ts';
import { AppError, forbidden } from './lib/errors.ts';
import { adminRoutes } from './modules/admin/routes.ts';
import { createMailer, type Mailer } from './modules/auth/mailer.ts';
import { authRoutes, SESSION_COOKIE } from './modules/auth/routes.ts';
import { resolveSession } from './modules/auth/service.ts';
import './plugins/context.ts';

export type AppDeps = { config: Config; db: Db; mailer?: Mailer };

export async function buildApp({ config, db, mailer }: AppDeps): Promise<FastifyInstance> {
  const app = Fastify({
    logger: config.logLevel === 'silent' ? false : { level: config.logLevel, redact: ['req.headers.cookie', 'req.headers.authorization', 'res.headers["set-cookie"]'] },
    trustProxy: config.trustProxy,
    bodyLimit: 1_048_576,
  });
  app.decorate('config', config);
  app.decorate('db', db);
  app.decorate('mailer', mailer ?? createMailer(config, app.log));
  app.decorateRequest('auth', null);

  // HSTS and upgrade-insecure-requests only make sense over HTTPS; enabling them on http://localhost breaks local development.
  await app.register(helmet, {
    hsts: config.isProduction,
    contentSecurityPolicy: { directives: { defaultSrc: ["'self'"], frameAncestors: ["'none'"], upgradeInsecureRequests: config.isProduction ? [] : null } },
  });
  await app.register(cookie);
  await app.register(rateLimit, {
    global: true, max: 300, timeWindow: '1 minute', allowList: () => !config.rateLimitEnabled,
    errorResponseBuilder: () => new AppError(429, 'RATE_LIMITED', 'Too many requests. Wait a moment and try again.'),
  });

  // CSRF defence in depth: SameSite=Lax cookies + reject unsafe requests whose Origin is not ours.
  // Browsers always send Origin on cross-site unsafe requests; non-browser clients omit it and carry no ambient cookies.
  const allowedOrigins = new Set([config.appUrl, ...(config.isProduction ? [] : ['http://localhost:5173', 'http://127.0.0.1:5173'])]);
  app.addHook('onRequest', async (req) => {
    if (['GET', 'HEAD', 'OPTIONS'].includes(req.method)) return;
    const origin = req.headers.origin;
    if (origin && !allowedOrigins.has(origin)) throw forbidden('Cross-origin request blocked.');
  });

  app.addHook('onRequest', async (req) => {
    const token = req.cookies[SESSION_COOKIE];
    req.auth = token ? resolveSession(db, config, token) : null;
  });

  app.setErrorHandler((err: Error & { statusCode?: number }, req, reply) => {
    if (err instanceof AppError) return reply.status(err.status).send({ error: { code: err.code, message: err.message, ...(err.details ? { details: err.details } : {}) } });
    if (err instanceof ZodError) {
      return reply.status(400).send({ error: { code: 'VALIDATION_ERROR', message: 'Some fields need attention.', details: err.issues.map((i) => ({ field: i.path.join('.'), message: i.message })) } });
    }
    if (err.statusCode && err.statusCode < 500) return reply.status(err.statusCode).send({ error: { code: 'BAD_REQUEST', message: 'The request could not be understood.' } });
    req.log.error({ err }, 'Unhandled error');
    return reply.status(500).send({ error: { code: 'INTERNAL', message: 'Something went wrong on our side. Try again in a moment.' } });
  });
  app.setNotFoundHandler((_req, reply) => reply.status(404).send({ error: { code: 'NOT_FOUND', message: 'Not found.' } }));

  await app.register(
    async (api) => {
      api.get('/health', async () => { db.prepare('SELECT 1').get(); return { status: 'ok' }; });
      await api.register(authRoutes);
      await api.register(adminRoutes);
    },
    { prefix: '/api' },
  );
  return app;
}
