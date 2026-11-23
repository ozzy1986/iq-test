-- Сводки для дашборда (4.6). Заполняет cron/rollup.php; сырые таблицы дашборд читает только для ленты посетителя.
-- День (`day`) — календарный день по Москве (UTC+3, без перехода на летнее время): так владелец видит «сегодня»
-- так же, как на часах. Границы дня в UTC считает Iq\Summary\Rollup, без CONVERT_TZ и таблиц часовых поясов
-- (на общем хостинге их может не быть). Все команды идемпотентны.

-- Воронка по дням. Строка — (день, источник, эксперимент, вариант); variant_key = '' и variant = '' — «все
-- посетители» (в сумме по источникам это итог дня), остальные строки — срез по варианту эксперимента.
-- Определения шагов — в doc-комментарии Iq\Summary\FunnelRollup.
CREATE TABLE IF NOT EXISTS daily_funnel (
    day             DATE            NOT NULL,
    source          VARCHAR(64)     CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    variant_key     VARCHAR(32)     CHARACTER SET ascii NOT NULL DEFAULT '',
    variant         VARCHAR(16)     CHARACTER SET ascii NOT NULL DEFAULT '',
    visitors        INT UNSIGNED    NOT NULL DEFAULT 0,
    visits          INT UNSIGNED    NOT NULL DEFAULT 0,
    landing         INT UNSIGNED    NOT NULL DEFAULT 0,
    quiz_start      INT UNSIGNED    NOT NULL DEFAULT 0,
    q5              INT UNSIGNED    NOT NULL DEFAULT 0,
    q15             INT UNSIGNED    NOT NULL DEFAULT 0,
    q30_answered    INT UNSIGNED    NOT NULL DEFAULT 0,
    quiz_finish     INT UNSIGNED    NOT NULL DEFAULT 0,
    paywall_view    INT UNSIGNED    NOT NULL DEFAULT 0,
    checkout_view   INT UNSIGNED    NOT NULL DEFAULT 0,
    paid            INT UNSIGNED    NOT NULL DEFAULT 0,
    revenue_kopecks BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (day, source, variant_key, variant)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Отвал и время по позициям вопроса (1..30) за день. Категория позиции от прохождения к прохождению разная
-- (внутри одной сложности задания перемешаны), поэтому хранится самая частая за день.
CREATE TABLE IF NOT EXISTS question_stats (
    day       DATE              NOT NULL,
    position  TINYINT UNSIGNED  NOT NULL,
    category  VARCHAR(16)       CHARACTER SET ascii NOT NULL DEFAULT '',
    views     INT UNSIGNED      NOT NULL DEFAULT 0,
    answered  INT UNSIGNED      NOT NULL DEFAULT 0,
    dropoffs  INT UNSIGNED      NOT NULL DEFAULT 0,
    timed     INT UNSIGNED      NOT NULL DEFAULT 0 COMMENT 'сколько замеров времени в медиане; вес при объединении дней',
    median_ms INT UNSIGNED      NULL,
    p75_ms    INT UNSIGNED      NULL,
    PRIMARY KEY (day, position)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Когда сводки пересчитывались в последний раз: дашборд показывает свежесть данных.
CREATE TABLE IF NOT EXISTS rollup_state (
    name       VARCHAR(16) CHARACTER SET ascii NOT NULL,
    updated_at DATETIME(3) NOT NULL,
    PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=ascii;

-- Пересчёт читает прохождения по дате создания: без индекса это полный просмотр таблицы каждые 5 минут.
SET @iq_ddl = (
    SELECT IF(COUNT(*) = 0,
        'ALTER TABLE test_sessions ADD KEY ix_sessions_created (created_at)',
        'DO 0')
    FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'test_sessions' AND index_name = 'ix_sessions_created'
);
PREPARE iq_stmt FROM @iq_ddl;
EXECUTE iq_stmt;
DEALLOCATE PREPARE iq_stmt;

-- Платежи по дате — для выручки по дням.
SET @iq_ddl = (
    SELECT IF(COUNT(*) = 0,
        'ALTER TABLE payments ADD KEY ix_payments_created (created_at)',
        'DO 0')
    FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'payments' AND index_name = 'ix_payments_created'
);
PREPARE iq_stmt FROM @iq_ddl;
EXECUTE iq_stmt;
DEALLOCATE PREPARE iq_stmt;
