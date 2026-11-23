-- Своя аналитика и A/B (docs/analytics.md, §6). IP не хранится ни в одной таблице, UA — только разобранный
-- на устройство/ОС/браузер. Идентификаторы посетителей — UUIDv4 из cookie, ascii_bin, как у прохождений.
-- Внешних ключей между таблицами аналитики нет: visitors создаётся при первой пачке событий, а вариант
-- эксперимента фиксируется раньше — при первой загрузке страницы.

CREATE TABLE IF NOT EXISTS visitors (
    id             CHAR(36)        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    first_seen     DATETIME(3)     NOT NULL,
    last_seen      DATETIME(3)     NOT NULL,
    is_bot         TINYINT(1)      NOT NULL DEFAULT 0,
    first_visit_id BIGINT UNSIGNED NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- (visitor_id, last_at) — поиск текущего визита при каждой пачке; (started_at) — отчёты и уборка по сроку;
-- (utm_source, started_at) — отчёт по источникам.
CREATE TABLE IF NOT EXISTS visits (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    visitor_id    CHAR(36)     CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    started_at    DATETIME(3)  NOT NULL,
    last_at       DATETIME(3)  NOT NULL,
    landing_path  VARCHAR(255) NOT NULL,
    referrer_host VARCHAR(255) CHARACTER SET ascii NULL,
    utm_source    VARCHAR(64)  NULL,
    utm_medium    VARCHAR(64)  NULL,
    utm_campaign  VARCHAR(64)  NULL,
    utm_content   VARCHAR(64)  NULL,
    utm_term      VARCHAR(64)  NULL,
    country       CHAR(2)      CHARACTER SET ascii NULL,
    city          VARCHAR(64)  NULL,
    device        ENUM('mobile', 'tablet', 'desktop') NOT NULL,
    os            VARCHAR(16)  CHARACTER SET ascii NOT NULL,
    browser       VARCHAR(16)  CHARACTER SET ascii NOT NULL,
    screen_w      SMALLINT UNSIGNED NULL,
    events        INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY ix_visits_visitor (visitor_id, last_at),
    KEY ix_visits_started (started_at),
    KEY ix_visits_utm (utm_source, started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS analytics_events (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    visit_id   BIGINT UNSIGNED NOT NULL,
    visitor_id CHAR(36)    CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    at         DATETIME(3) NOT NULL,
    name       VARCHAR(24) CHARACTER SET ascii NOT NULL,
    props      JSON        NULL,
    PRIMARY KEY (id),
    KEY ix_aevents_at (at),
    KEY ix_aevents_visit (visit_id, at),
    KEY ix_aevents_name (name, at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Время на вопрос живёт и умирает вместе с прохождением: уборка удаляет прохождение — каскад удаляет тайминги
-- (как payments ссылается на test_sessions внешним ключом).
CREATE TABLE IF NOT EXISTS question_timings (
    session_id    CHAR(36)          CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    question_id   VARCHAR(8)        CHARACTER SET ascii NOT NULL,
    ms_active     INT UNSIGNED      NOT NULL DEFAULT 0,
    answers_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (session_id, question_id),
    CONSTRAINT fk_timings_session FOREIGN KEY (session_id) REFERENCES test_sessions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Первый показ варианта: если запись есть, она главнее пересчёта по хэшу (смена весов не перекидывает старых).
CREATE TABLE IF NOT EXISTS experiment_assignments (
    visitor_id  CHAR(36)    CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    experiment  VARCHAR(32) CHARACTER SET ascii NOT NULL,
    variant     VARCHAR(16) CHARACTER SET ascii NOT NULL,
    assigned_at DATETIME(3) NOT NULL,
    PRIMARY KEY (visitor_id, experiment),
    KEY ix_assignments_experiment (experiment, assigned_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Связь посетитель ↔ прохождения. ADD COLUMN IF NOT EXISTS в MySQL 8 нет — ALTER только если колонки ещё нет.
SET @iq_ddl = (
    SELECT IF(COUNT(*) = 0,
        'ALTER TABLE test_sessions
            ADD COLUMN visitor_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER profile_id,
            ADD KEY ix_sessions_visitor (visitor_id)',
        'DO 0')
    FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'test_sessions' AND column_name = 'visitor_id'
);
PREPARE iq_stmt FROM @iq_ddl;
EXECUTE iq_stmt;
DEALLOCATE PREPARE iq_stmt;
