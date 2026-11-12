import { z } from 'zod';

const bool = z.enum(['true', 'false']).transform((v) => v === 'true');

const schema = z.object({
  NODE_ENV: z.enum(['development', 'test', 'production']).default('development'),
  HOST: z.string().default('127.0.0.1'),
  PORT: z.coerce.number().int().min(1).max(65535).default(3000),
  APP_URL: z.string().url().default('http://localhost:3000'),
  DATABASE_PATH: z.string().default('../data/aryahub.db'),
  TRUST_PROXY: bool.default(false),
  REGISTRATION_INVITE_CODE: z.string().optional(),
  DEFAULT_GROUP_NAME: z.string().min(1).default('Pilot Class'),
  MAX_RECOGNIZED_DEVICES: z.coerce.number().int().min(1).max(10).default(2),
  SESSION_IDLE_DAYS: z.coerce.number().int().min(1).max(365).default(14),
  SESSION_MAX_DAYS: z.coerce.number().int().min(1).max(365).default(60),
  PASSWORD_HASH_COST_LOG2: z.coerce.number().int().min(10).max(17).default(15),
  RATE_LIMIT_ENABLED: bool.default(true),
  LOG_LEVEL: z.enum(['fatal', 'error', 'warn', 'info', 'debug', 'trace', 'silent']).default('info'),
});

export type Config = {
  env: 'development' | 'test' | 'production';
  host: string;
  port: number;
  appUrl: string;
  databasePath: string;
  trustProxy: boolean;
  registrationInviteCode: string | undefined;
  defaultGroupName: string;
  maxRecognizedDevices: number;
  sessionIdleDays: number;
  sessionMaxDays: number;
  passwordHashCostLog2: number;
  rateLimitEnabled: boolean;
  logLevel: string;
  isProduction: boolean;
};

export function loadConfig(env: Record<string, string | undefined> = process.env): Config {
  const parsed = schema.safeParse(env);
  if (!parsed.success) {
    const lines = parsed.error.issues.map((i) => `  ${i.path.join('.')}: ${i.message}`);
    throw new Error(`Invalid environment configuration:\n${lines.join('\n')}`);
  }
  const e = parsed.data;
  if (e.NODE_ENV === 'production') {
    if (!e.APP_URL.startsWith('https://')) {
      throw new Error('APP_URL must be https:// in production (cookies are marked Secure).');
    }
    if (e.PASSWORD_HASH_COST_LOG2 < 15) {
      throw new Error('PASSWORD_HASH_COST_LOG2 must be >= 15 in production.');
    }
  }
  return {
    env: e.NODE_ENV,
    host: e.HOST,
    port: e.PORT,
    appUrl: e.APP_URL.replace(/\/$/, ''),
    databasePath: e.DATABASE_PATH,
    trustProxy: e.TRUST_PROXY,
    registrationInviteCode: e.REGISTRATION_INVITE_CODE || undefined,
    defaultGroupName: e.DEFAULT_GROUP_NAME,
    maxRecognizedDevices: e.MAX_RECOGNIZED_DEVICES,
    sessionIdleDays: e.SESSION_IDLE_DAYS,
    sessionMaxDays: e.SESSION_MAX_DAYS,
    passwordHashCostLog2: e.PASSWORD_HASH_COST_LOG2,
    rateLimitEnabled: e.RATE_LIMIT_ENABLED,
    logLevel: e.LOG_LEVEL,
    isProduction: e.NODE_ENV === 'production',
  };
}
