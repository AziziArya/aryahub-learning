import type { FastifyBaseLogger } from 'fastify';
import type { Config } from '../../config.ts';

export interface Mailer {
  sendPasswordReset(to: string, link: string): Promise<void>;
}

/**
 * No SMTP/provider is wired yet (documented gap). In development the link is logged so the flow can be exercised.
 * In production nothing is sent and a warning is logged - the reset link is NEVER logged in production.
 */
export function createMailer(config: Config, log: FastifyBaseLogger): Mailer {
  return {
    async sendPasswordReset(_to, link) {
      if (config.isProduction) {
        log.warn('Password reset requested but no mail provider is configured; nothing was sent.');
        return;
      }
      log.info({ link }, 'DEV ONLY: password reset link');
    },
  };
}
