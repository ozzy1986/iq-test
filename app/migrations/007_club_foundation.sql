-- Клуб, фундамент (docs/PLAN-SUBSCRIPTION.md, §4, фаза S0): профили, статистика профиля, одноразовые токены входа,
-- очередь сообщений и журнал фоновых задач. Внешних ключей нет: удаление — в Maintenance\Cleanup и «удалить мои данные».
-- Все времена — UTC. Каждая команда идемпотентна.

-- Строка профиля появляется, когда профилю впервые нужны свойства (кабинет, почта, Telegram, оплата).
-- Сам профиль по-прежнему — UUID в подписанной cookie; строки может не быть.
CREATE TABLE IF NOT EXISTS profiles (
    id                CHAR(36)          CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at        DATETIME(3)       NOT NULL,
    email             VARCHAR(254)      NULL,
    email_verified_at DATETIME(3)       NULL,
    remind_enabled    TINYINT(1)        NOT NULL DEFAULT 1,
    remind_minute_utc SMALLINT UNSIGNED NULL COMMENT '0..1439; NULL — время не выбрано',
    PRIMARY KEY (id),
    UNIQUE KEY ux_profiles_email (email),
    KEY ix_profiles_remind (remind_enabled, remind_minute_utc)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Счётчики профиля, которые обновляются после каждого забега: отдельно от profiles, чтобы частые записи
-- не трогали строку с почтой и настройками.
CREATE TABLE IF NOT EXISTS profile_stats (
    profile_id  CHAR(36)          CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    streak      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    best_streak SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    last_day    DATE              NULL COMMENT 'последний день активности по Москве',
    freeze_week VARCHAR(8)        CHARACTER SET ascii NULL COMMENT 'ISO-неделя (2026-W49), в которой потрачена заморозка',
    solved      INT UNSIGNED      NOT NULL DEFAULT 0,
    recent      JSON              NULL COMMENT 'недавно показанные типы заданий по категориям',
    league_tier TINYINT UNSIGNED  NULL,
    PRIMARY KEY (profile_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Одноразовые токены: ссылка входа, подтверждение почты, привязка Telegram. Сам токен не хранится — только SHA-256.
CREATE TABLE IF NOT EXISTS login_tokens (
    token_hash BINARY(32)   NOT NULL,
    purpose    VARCHAR(12)  CHARACTER SET ascii NOT NULL COMMENT 'login | verify | tg_link',
    profile_id CHAR(36)     CHARACTER SET ascii COLLATE ascii_bin NULL,
    email      VARCHAR(254) NULL,
    created_at DATETIME(3)  NOT NULL,
    expires_at DATETIME(3)  NOT NULL,
    used_at    DATETIME(3)  NULL,
    PRIMARY KEY (token_hash),
    KEY ix_login_tokens_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Очередь сообщений (Telegram, почта). Отправляет задача диспетчера; dedupe_key не даёт поставить одно сообщение дважды.
CREATE TABLE IF NOT EXISTS outbox (
    id         BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    profile_id CHAR(36)         CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    channel    VARCHAR(12)      CHARACTER SET ascii NOT NULL COMMENT 'telegram | email',
    template   VARCHAR(32)      CHARACTER SET ascii NOT NULL,
    payload    JSON             NOT NULL,
    dedupe_key VARCHAR(96)      CHARACTER SET ascii COLLATE ascii_bin NULL,
    kind       VARCHAR(8)       CHARACTER SET ascii NOT NULL DEFAULT 'reminder' COMMENT 'critical | event | reminder',
    status     VARCHAR(12)      CHARACTER SET ascii NOT NULL DEFAULT 'pending' COMMENT 'pending | sending | sent | failed | skipped',
    attempts   TINYINT UNSIGNED NOT NULL DEFAULT 0,
    send_after DATETIME(3)      NOT NULL,
    created_at DATETIME(3)      NOT NULL,
    sent_at    DATETIME(3)      NULL,
    last_error VARCHAR(255)     NULL,
    PRIMARY KEY (id),
    UNIQUE KEY ux_outbox_dedupe (dedupe_key),
    KEY ix_outbox_due (status, send_after),
    KEY ix_outbox_profile (profile_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Когда каждая задача диспетчера (cron/tick.php) запускалась в последний раз и чем кончилась.
CREATE TABLE IF NOT EXISTS job_runs (
    job         VARCHAR(32)  CHARACTER SET ascii NOT NULL,
    last_run_at DATETIME(3)  NOT NULL,
    last_result VARCHAR(255) NULL,
    PRIMARY KEY (job)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
