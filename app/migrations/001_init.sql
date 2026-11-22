-- Исходная схема. Перенос 1:1 с Python-версии + таблица лимитов частоты.
-- Все времена — UTC (соединение ставит time_zone = '+00:00'). Идентификаторы — UUIDv4 в ascii_bin.
-- Каждая команда идемпотентна: DDL в MySQL не откатывается, повторный запуск не должен падать.

CREATE TABLE IF NOT EXISTS test_sessions (
    id            CHAR(36)     CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    profile_id    CHAR(36)     CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at    DATETIME(3)  NOT NULL,
    finished_at   DATETIME(3)  NULL,
    status        VARCHAR(16)  CHARACTER SET ascii NOT NULL DEFAULT 'started',
    questions     JSON         NOT NULL,
    answers       JSON         NOT NULL,
    correct       SMALLINT     NULL,
    iq            SMALLINT     NULL,
    iq_margin     SMALLINT     NULL,
    percentile    TINYINT      NULL,
    breakdown     JSON         NULL,
    email         VARCHAR(254) NULL,
    lead_email    VARCHAR(254) NULL,
    PRIMARY KEY (id),
    KEY ix_sessions_profile (profile_id, status, finished_at),
    KEY ix_sessions_finished (status, finished_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS subscriptions (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    profile_id         CHAR(36)    CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    plan               VARCHAR(16) CHARACTER SET ascii NOT NULL DEFAULT 'monthly',
    status             VARCHAR(16) CHARACTER SET ascii NOT NULL,
    started_at         DATETIME(3) NOT NULL,
    current_period_end DATETIME(3) NOT NULL,
    canceled_at        DATETIME(3) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY ux_subscriptions_profile (profile_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS payments (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    session_id          CHAR(36)    CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    profile_id          CHAR(36)    CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at          DATETIME(3) NOT NULL,
    amount              INT UNSIGNED NOT NULL COMMENT 'копейки',
    currency            CHAR(3)     CHARACTER SET ascii NOT NULL DEFAULT 'RUB',
    provider            VARCHAR(16) CHARACTER SET ascii NOT NULL,
    provider_payment_id VARCHAR(64) CHARACTER SET ascii NULL,
    idempotency_key     CHAR(36)    CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status              VARCHAR(16) CHARACTER SET ascii NOT NULL COMMENT 'pending | succeeded | failed | canceled',
    PRIMARY KEY (id),
    UNIQUE KEY ux_payments_idempotency (idempotency_key),
    UNIQUE KEY ux_payments_provider (provider, provider_payment_id),
    KEY ix_payments_session (session_id),
    KEY ix_payments_profile (profile_id, created_at),
    CONSTRAINT fk_payments_session FOREIGN KEY (session_id) REFERENCES test_sessions (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS calibrations (
    kind       VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'например, num:3:fib',
    difficulty DOUBLE      NOT NULL,
    responses  INT UNSIGNED NOT NULL,
    pass_rate  DOUBLE      NOT NULL,
    updated_at DATETIME(3) NOT NULL,
    PRIMARY KEY (kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS events (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    created_at DATETIME(3) NOT NULL,
    session_id CHAR(36)    CHARACTER SET ascii COLLATE ascii_bin NULL,
    name       VARCHAR(32) CHARACTER SET ascii NOT NULL,
    PRIMARY KEY (id),
    KEY ix_events_name_time (name, created_at),
    KEY ix_events_session (session_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Лимиты частоты: одна строка на (корзина, хэш адреса, минута). IP не хранится — только HMAC с суточной солью.
CREATE TABLE IF NOT EXISTS rate_limits (
    bucket       VARCHAR(16)  CHARACTER SET ascii NOT NULL,
    key_hash     BINARY(32)   NOT NULL,
    window_start INT UNSIGNED NOT NULL COMMENT 'unix-время начала минуты',
    hits         INT UNSIGNED NOT NULL,
    PRIMARY KEY (bucket, key_hash, window_start),
    KEY ix_rate_limits_window (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=ascii;
