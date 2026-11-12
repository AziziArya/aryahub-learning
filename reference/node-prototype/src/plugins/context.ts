import type { Config } from '../config.ts';
import type { Db } from '../db/index.ts';
import type { AuthContext } from '../modules/auth/service.ts';
import type { Mailer } from '../modules/auth/mailer.ts';

declare module 'fastify' {
  interface FastifyInstance {
    config: Config;
    db: Db;
    mailer: Mailer;
  }
  interface FastifyRequest {
    auth: AuthContext | null;
  }
}
