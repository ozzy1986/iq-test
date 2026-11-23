-- Платёж записывается ДО обращения к провайдеру (pending), поэтому строка сама должна знать всё,
-- что нужно, чтобы довести его до конца без исходного запроса (повтор или cron reconcile.php):
--   email       — куда ушёл чек и по какой почте считается «пробный уже был» (один пробный на почту);
--   period_days — на сколько дней открыть доступ после подтверждения (сумма + срок = предложение).
-- Индексы: (email, status) — проверка «по этой почте уже платили»; (status, created_at) — поиск
-- зависших pending для reconcile.
-- ADD COLUMN IF NOT EXISTS в MySQL 8 нет: ALTER выполняется, только если колонки ещё нет (миграция
-- идемпотентна). Один ALTER — атомарный DDL: колонки и индексы появляются вместе или не появляются.
SET @iq_ddl = (
    SELECT IF(COUNT(*) = 0,
        'ALTER TABLE payments
            ADD COLUMN email VARCHAR(254) NULL AFTER profile_id,
            ADD COLUMN period_days SMALLINT UNSIGNED NULL AFTER currency,
            ADD KEY ix_payments_email (email, status),
            ADD KEY ix_payments_status (status, created_at)',
        'DO 0')
    FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'payments' AND column_name = 'email'
);
PREPARE iq_stmt FROM @iq_ddl;
EXECUTE iq_stmt;
DEALLOCATE PREPARE iq_stmt;

-- Платежи, записанные до этой миграции: почта — та, что сохранена на прохождении при оплате.
UPDATE payments p JOIN test_sessions s ON s.id = p.session_id
SET p.email = s.email
WHERE p.email IS NULL AND s.email IS NOT NULL;
