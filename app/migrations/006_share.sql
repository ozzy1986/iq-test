-- Ссылка «поделиться» на результат (6.5): случайный публичный идентификатор прохождения, 12 байт в base64url = 16 символов.
-- По нему открываются страница /s/{id} и картинка превью; сам id прохождения наружу не уходит.
-- ADD COLUMN IF NOT EXISTS в MySQL 8 нет — ALTER только если колонки ещё нет (миграция идемпотентна).
-- UNIQUE допускает много NULL: у прохождений без ссылки значения нет. Регистр важен (base64url), поэтому ascii_bin.
SET @iq_ddl = (
    SELECT IF(COUNT(*) = 0,
        'ALTER TABLE test_sessions
            ADD COLUMN share_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
            ADD UNIQUE KEY ux_sessions_share (share_id)',
        'DO 0')
    FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'test_sessions' AND column_name = 'share_id'
);
PREPARE iq_stmt FROM @iq_ddl;
EXECUTE iq_stmt;
DEALLOCATE PREPARE iq_stmt;
