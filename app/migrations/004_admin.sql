-- Админка (4.7): журнал действий администратора и серверные сессии входа.
-- Не зависит от объектов миграции 003 (аналитика). Каждая команда идемпотентна.

-- Журнал: кто-то вошёл, не вошёл, вышел. Без пароля и без адреса — только действие и время.
CREATE TABLE IF NOT EXISTS admin_log (
    id      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    at      DATETIME(3)     NOT NULL,
    action  VARCHAR(32)     CHARACTER SET ascii NOT NULL,
    detail  JSON            NULL,
    PRIMARY KEY (id),
    KEY ix_admin_log_at (at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Сессии входа: в cookie — случайные 256 бит, здесь — только HMAC от них (ключ выводится из секрета),
-- так что ни утечка таблицы не даёт действующую cookie, ни запись в неё без секрета — вход.
-- Выход ставит revoked_at: старая cookie больше не действует, даже если её сохранили.
CREATE TABLE IF NOT EXISTS admin_sessions (
    id_hash     BINARY(32)  NOT NULL,
    created_at  DATETIME(3) NOT NULL,
    expires_at  DATETIME(3) NOT NULL,
    revoked_at  DATETIME(3) NULL,
    PRIMARY KEY (id_hash),
    KEY ix_admin_sessions_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=ascii;
