/**
 * Окружение PHP-сервера e2e-тестов: общее для обоих конфигов Playwright и для тестов, которые сами запускают cron.
 * Пароль админки — тестовый; его argon2id-хэш (дешёвые параметры) подаётся окружением IQ_ADMIN_PASSWORD_HASH,
 * app/config.php не трогается.
 */
export const ADMIN_PASSWORD = 'e2e-admin-password'
export const ADMIN_HASH = '$argon2id$v=19$m=1024,t=1,p=1$TlpoenF6S3EzU3lwaFlxMQ$vCf/dZ6ETAOZdLmguNL0pc3genYx+u4p7BXF7sGY2vo'

export function serverEnv(origin: string): Record<string, string> {
  return {
    IQ_ENV: 'test',
    IQ_DB_NAME: process.env.E2E_DB ?? 'iq_e2e',
    IQ_DB_HOST: '127.0.0.1',
    IQ_DB_USER: 'iq',
    IQ_DB_PASS: 'iq-local-dev',
    IQ_ORIGIN: origin,
    IQ_SECRET: 'e2e-secret-0123456789abcdef0123456789abcdef',
    IQ_ADMIN_PASSWORD_HASH: ADMIN_HASH,
  }
}
