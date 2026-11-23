# Аналитика и A/B — контракт (фаза 4)

Своя статистика без сторонних сервисов. IP не хранится нигде. Посетитель — случайный id в cookie.
Этот документ — общий контракт для бэкенда (4.1/4.3/4.5), трекера (4.2), сводок (4.6) и дашборда (4.8).

## 1. Идентификаторы

| Что | Где | Как |
|---|---|---|
| Посетитель | cookie `__Host-iq_v` (https) / `iq_v` (http) | UUIDv4, `HttpOnly; SameSite=Lax; Path=/; Max-Age=34560000; Secure` при https. Ставит **сервер**: `index.php` при первой загрузке страницы, если cookie нет или она не UUIDv4. Не подписывается: это не доступ, а метка статистики |
| Визит | `visits.id` | Создаёт сервер при приёме пачки: новый визит, если у посетителя нет визита с активностью за последние 30 минут или пришли другие UTM |
| Профиль | `__Host-iq_p` (уже есть) | Связь посетитель ↔ прохождения: `test_sessions.visitor_id` пишется при `POST /api/sessions` из cookie посетителя (может быть NULL) |

Имя cookie выбирается в одном месте по тому же правилу, что `ProfileCookie::name()`.

## 2. A/B-эксперименты

- Эксперименты описаны в коде: `Iq\Experiments\Registry` — `key => [variants => [name => weight], active => bool]`. Сейчас один служебный эксперимент `smoke` с вариантами `a`/`b` (50/50), ничего не меняющий в UI, — проверка механики.
- Вариант = детерминированно `hash('sha256', experimentKey . ':' . visitorId)` → число → по весам. Повторно не случайно, без записи «до» — но **первый показ фиксируется** в `experiment_assignments` (чтобы смена весов не перекидывала старых посетителей: если запись есть, берём её).
- `index.php` назначает варианты всех активных экспериментов и кладёт их в страницу тегом
  `<meta name="iq-exp" content="smoke=a;hero=b">` (inline-скрипты запрещены CSP, meta — нет). Ничего, кроме этого тега, в шаблон не вставляется.
- Фронт читает тег один раз (`web/src/experiments.ts`: `variant(key): string | null`) и добавляет варианты в контекст каждой пачки (`ctx.exp`). Сервер варианты из пачки **не принимает на веру** для отчётов — отчёты джойнят `experiment_assignments`.

## 3. Приём событий: `POST /api/collect` → 204

Лимит тела этого маршрута — 16 КБ (у остальных остаётся 4 КБ). Лимит частоты `collect` — 30 пачек в минуту на адрес.
Origin проверяется как у всех POST. Пачку браузер шлёт `fetch(..., {keepalive: true})`, не `sendBeacon`
(`keepalive` гарантированно несёт `Origin`).

```json
{
  "v": 1,
  "ctx": {
    "path": "/t/…|/", "ref": "https://t.me/…" | null,
    "utm": {"source": "tg_channel", "medium": "post", "campaign": "launch", "content": null, "term": null},
    "sw": 390, "sh": 844, "dpr": 3, "tz": "Europe/Moscow", "lang": "ru-RU",
    "wd": false,
    "exp": {"smoke": "a"}
  },
  "events": [
    {"n": "page_view", "t": 0, "p": {"path": "/"}},
    {"n": "click", "t": 5321, "p": {"id": "start_test"}}
  ]
}
```

- `t` — миллисекунды от первого события пачки (≥ 0, ≤ 30 мин); серверное время события = время приёма − (последний t − t).
- До 50 событий в пачке. `p` — объект до 8 ключей, ключи `[a-z_]{1,24}`, значения: строка ≤ 128, целое, bool, null.
- Невалидная пачка целиком → 422 `{"detail": "Некорректные события"}`. Неизвестное имя события → событие молча отбрасывается.
- Без cookie посетителя → 204 и ничего не пишется (бот без JS или запрещённые cookie).
- `wd: true` (`navigator.webdriver`) или UA бота → посетитель помечается `is_bot = 1`, события пишутся, в отчёты не идут.
- Вставка — один многострочный INSERT на пачку.

**Разрешённые события** (`Iq\Analytics\EventNames`):

| Имя | `p` |
|---|---|
| `page_view` | `path` |
| `screen_view` | `screen` (landing/quiz/analyzing/paywall/checkout/result/notfound) |
| `click` | `id` — `data-track` элемента, `[a-z0-9_]{1,48}` |
| `scroll_depth` | `pct` ∈ 25/50/75/100 (один раз на страницу каждое) |
| `visibility` | `state` ∈ hidden/visible |
| `question_view` | `qid`, `n` |
| `paywall_view`, `checkout_view`, `checkout_submit`, `share_click` | — / `method` |
| `js_error` | `msg` (≤ 128, без URL с query) |
| `focus_enter` | — (главная «превратилась» в тест после первого ответа или кнопки «Начать тест», задача 5.2) |

**Уточнения реализации** (бэкенд 4.1/4.3, `Iq\Analytics\Batch`, `Collector`):
- Свойства из таблицы необязательны (`null`/нет — не пишутся); известное свойство с недопустимым значением
  (`screen` не из списка, `pct` не 25/50/75/100, `click.id` не `[a-z0-9_]{1,48}`, `question_view.qid` не `q<число>`,
  `n` не целое 0..1000, `share_click.method` не `[a-z0-9_]{1,24}`) — вся пачка 422. Свойства, которых нет в таблице, не сохраняются.
- `n` события — строка `[a-z_]{1,24}` (иначе 422); подходящее по форме, но неизвестное имя — отбрасывается.
- `events` — от 1 до 50. Пачка только из неизвестных событий — 204, ничего не пишется (визит не создаётся).
- В `ctx` обязателен `path` (строка с `/`); остальные поля необязательны, но проверяются по типу
  (`sw`/`sh` — целые 0..20000, `dpr` — число 0..10, `tz`/`lang` — строки ≤ 64, `wd` — bool, `utm` — только 5 ключей,
  строки ≤ 64, `exp` — строки ≤ 16). Неизвестные ключи `ctx` и корня игнорируются (совместимость вперёд).
- `path` визита и `p.path` хранятся без query и `#`; из `msg` ошибки вырезаются query и фрагменты URL.
- `ref` → только хост в нижнем регистре; переход с нашего же хоста — не источник (`NULL`).
- «Последний t» в формуле времени — наибольший `t` пачки; время события = приём − (max t − t).
- «Другие UTM» обрывают визит, только если в пачке есть хоть одна непустая метка и набор отличается: после
  перехода внутри приложения метки из адреса пропадают, и пачка без UTM продолжает текущий визит.
- Строка `visitors` создаётся при первой пачке событий; назначение эксперимента может появиться раньше (при загрузке
  страницы), поэтому внешних ключей между таблицами аналитики нет.
- Тег `iq-exp` есть на странице всегда (без активных экспериментов — `content=""`). Если БД недоступна, варианты
  считаются по хэшу без записи, страница отдаётся.

## 4. Время на вопрос

`PUT /api/sessions/{id}/answers/{qid}` принимает необязательное `"ms": int` (дробное округляется, не число — 422) — активное время на вопросе
(вкладка видима), накопленное браузером с последнего ответа на этот вопрос. Сервер обрезает в 0..600000
и **прибавляет** к `question_timings(session_id, question_id).ms_active`, `answers_count += 1`. Без `ms` — только счётчик.
Старые клиенты без `ms` работают как раньше.

## 5. Гео

`Iq\Analytics\GeoLocator::locate(string $ip): ?Geo{country: ?string(2), city: ?string}` — интерфейс.
Пока реализация `NullGeoLocator` (всё null); база городов — задача 4.4. Гео определяется один раз на визит, при его
создании; IP после этого не сохраняется ни в каком виде.

## 6. Таблицы (миграция `003_analytics.sql`)

- `visitors(id CHAR(36) PK, first_seen, last_seen, is_bot TINYINT, first_visit_id)`
- `visits(id BIGINT PK AI, visitor_id, started_at, last_at, landing_path VARCHAR(255), referrer_host VARCHAR(255) NULL, utm_source/medium/campaign/content/term VARCHAR(64) NULL, country CHAR(2) NULL, city VARCHAR(64) NULL, device ENUM('mobile','tablet','desktop'), os VARCHAR(16), browser VARCHAR(16), screen_w SMALLINT NULL, events INT)` — индексы `(visitor_id, last_at)`, `(started_at)`, `(utm_source, started_at)`
- `analytics_events(id BIGINT PK AI, visit_id, visitor_id, at DATETIME(3), name VARCHAR(24), props JSON NULL)` — индексы `(at)`, `(visit_id, at)`, `(name, at)`
- `question_timings(session_id, question_id VARCHAR(8), ms_active INT UNSIGNED, answers_count SMALLINT, PK(session_id, question_id))` — внешний ключ на `test_sessions` с `ON DELETE CASCADE`: тайминги удаляются вместе с прохождением
- `experiment_assignments(visitor_id, experiment VARCHAR(32), variant VARCHAR(16), assigned_at, PK(visitor_id, experiment))`
- `test_sessions.visitor_id CHAR(36) NULL` + индекс.
- Сводки (4.6) — отдельной миграцией.

Хранение: сырые `analytics_events` и `visits` — 180 дней (чистит `cron/cleanup.php`, `visits` — по `started_at`), сводки — бессрочно.
`visitors` и `experiment_assignments` не чистятся: без них вернувшийся посетитель получил бы другой вариант.

## 7. Админка (4.7)

Один администратор. `config.php`: `'admin' => ['password_hash' => '<argon2id>']` (генерация — `php -r "echo password_hash('…', PASSWORD_ARGON2ID);"`).
`POST /api/admin/login {password}` → cookie `__Host-iq_admin` / `iq_admin` на http (подписанная, 12 часов, `HttpOnly; SameSite=Strict; Path=/` — префикс `__Host-` требует `Path=/`), лимит 5/мин и 20/сутки на адрес;
`POST /api/admin/logout`; `GET /api/admin/me`. Все `/api/admin/*`, кроме login, — 401 без валидной cookie.
Журнал действий `admin_log` (миграция `004_admin.sql`). UI админки — отдельный чанк на `/admin` (4.8), не попадает в бандл посетителя.

## 8. Сводки (4.6) и дашборд (4.8)

`app/cron/rollup.php [--days=N]` каждые 5 минут пересчитывает сегодня и вчера по Москве (`--days=N` — наполнить N дней назад).
День — календарный по Москве, UTC+3 без перехода на летнее время: границы дня считает код (`Iq\Summary\MoscowDay`), без CONVERT_TZ.
Каждый день пересчитывается целиком в одной транзакции (DELETE + INSERT), под `GET_LOCK` — запоздавший запуск уходит. Боты не учитываются.
Точные определения шагов — в doc-комментариях `Iq\Summary\FunnelRollup` и `Iq\Summary\QuestionRollup`. Коротко: шаги прохождения
привязаны к дню его начала, оплата — к дню платежа; источник — utm_source первого визита дня, иначе реферер, иначе `direct`
(нет визита в этот день — последний более ранний, нет cookie — `unknown`); сверх 50 источников в день — `other`.
Отвал на позиции n — не завершённое старше 2 часов прохождение, у которого последний ответ на n−1. Перцентили времени — «ближайший ранг»,
нулевое время (старый клиент) не в счёте. Миграция `005_summaries.sql` (+ индексы по `test_sessions.created_at`, `payments.created_at`).
Скриншоты экранов: `docs/admin-screens/`.
