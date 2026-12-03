-- Клуб, «забеги» (docs/PLAN-SUBSCRIPTION.md, §4, фазы S0–S1): попытки любых активностей, рейтинг навыков,
-- статистика задачи дня и заданий тренировок; оплата без прохождения теста. Все времена — UTC. Команды идемпотентны.

-- Забег — одна попытка активности (задача дня, тренировка, дуэль, задача недели, тест).
-- UNIQUE (profile_id, scope): одна попытка профиля на день / дуэль / неделю; NULL в scope (свободная попытка) не ограничен.
-- scope — ascii_bin: коды дуэлей различают регистр.
CREATE TABLE IF NOT EXISTS runs (
    id          CHAR(36)        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    profile_id  CHAR(36)        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    activity    VARCHAR(24)     CHARACTER SET ascii NOT NULL,
    scope       VARCHAR(40)     CHARACTER SET ascii COLLATE ascii_bin NULL,
    seed        BIGINT UNSIGNED NOT NULL,
    status      VARCHAR(12)     CHARACTER SET ascii NOT NULL DEFAULT 'started' COMMENT 'started | finished | expired',
    state       JSON            NULL COMMENT 'только для сервера: задания с ответами, журнал; обнуляется через 90 дней',
    score       INT             NULL,
    duration_ms INT UNSIGNED    NULL,
    valid       TINYINT(1)      NOT NULL DEFAULT 1 COMMENT '0 — неправдоподобный результат: в нормы, лиги и созвездие не идёт',
    result      JSON            NULL COMMENT 'публичный итог',
    created_at  DATETIME(3)     NOT NULL,
    finished_at DATETIME(3)     NULL,
    PRIMARY KEY (id),
    UNIQUE KEY ux_runs_scope (profile_id, scope),
    KEY ix_runs_profile (profile_id, activity, created_at),
    KEY ix_runs_scope (scope, status, score),
    KEY ix_runs_created (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Рейтинг навыка — θ на шкале модели IRT (Scoring\Model); answers — сколько ответов уже учтено.
CREATE TABLE IF NOT EXISTS profile_skills (
    profile_id CHAR(36)     CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    skill      VARCHAR(12)  CHARACTER SET ascii NOT NULL COMMENT 'pattern | num | logic | verbal | spatial',
    theta      DOUBLE       NOT NULL,
    answers    INT UNSIGNED NOT NULL DEFAULT 0,
    updated_at DATETIME(3)  NOT NULL,
    PRIMARY KEY (profile_id, skill)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Рейтинг навыка на конец дня (по Москве): график и «изменение за 7 дней».
CREATE TABLE IF NOT EXISTS skill_history (
    profile_id CHAR(36)          CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    skill      VARCHAR(12)       CHARACTER SET ascii NOT NULL,
    day        DATE              NOT NULL,
    rating     SMALLINT UNSIGNED NOT NULL,
    PRIMARY KEY (profile_id, skill, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- «Решили N % участников» для задачи дня.
CREATE TABLE IF NOT EXISTS daily_stats (
    day      DATE         NOT NULL,
    answered INT UNSIGNED NOT NULL DEFAULT 0,
    correct  INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Показано / решено по типу задания в тренировках — контроль качества новых заданий (в калибровку IQ-теста не идёт).
CREATE TABLE IF NOT EXISTS training_item_stats (
    kind    VARCHAR(48)  CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    shown   INT UNSIGNED NOT NULL DEFAULT 0,
    correct INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Оплата из кабинета и продление идут без прохождения: session_id допускает NULL (внешний ключ остаётся —
-- NULL он не проверяет). ADD/MODIFY COLUMN IF NOT EXISTS в MySQL 8 нет — проверка через information_schema.
SET @iq_ddl = (
    SELECT IF(COUNT(*) = 1,
        'ALTER TABLE payments MODIFY COLUMN session_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL',
        'DO 0')
    FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'payments' AND column_name = 'session_id' AND is_nullable = 'NO'
);
PREPARE iq_stmt FROM @iq_ddl;
EXECUTE iq_stmt;
DEALLOCATE PREPARE iq_stmt;

SET @iq_ddl = (
    SELECT IF(COUNT(*) = 0,
        'ALTER TABLE payments ADD COLUMN kind VARCHAR(12) CHARACTER SET ascii NOT NULL DEFAULT ''checkout'' COMMENT ''checkout | renewal''',
        'DO 0')
    FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'payments' AND column_name = 'kind'
);
PREPARE iq_stmt FROM @iq_ddl;
EXECUTE iq_stmt;
DEALLOCATE PREPARE iq_stmt;
