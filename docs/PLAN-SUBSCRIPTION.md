# План: подписка, которой пользуются каждый день («Клуб»)

Составлен 2026-12-03 по коду ветки `design-concept` (коммит `4aa78b4`). Продолжение `docs/PLAN.md`; правила кода — `docs/AGENTS.md`,
контракт существующего API — `docs/api.md`, аналитика — `docs/analytics.md`. Задачи этого плана имеют приставку **S** (S0.1, S1.4 …),
чтобы не путаться с номерами `docs/PLAN.md`.

---

## 0. Как пользоваться планом (читает оркестратор)

1. **Не читать план целиком при каждой задаче.** На фазу нужны: §0, §2 (факты о коде), §3 (сквозные решения), таблицы из §4 для
   этой фазы, раздел функции из §5–§6 и строка фазы в §11. Остальное — по ссылкам.
2. Порядок фаз — §11. Каждая фаза выпускается отдельно и не ломает сайт: новый код включается флагом (§3.6).
3. Перед кодом фазы — контракт: дополнить `docs/api.md` (и `docs/analytics.md`, если есть новые события). Потом тесты, потом код.
4. Что отдавать Haiku, как ставить задачу, как проверять и как «уничтожать» субагента — §12. Всё, что не помечено 🟢, оркестратор
   делает сам или отдаёт субагенту сильнее (🟡), но деньги, вход, вебхуки, блокировки и математику рейтинга (🔴) — только сам.
5. Выпуск фазы — по правилу владельца: коммит и push на GitHub сразу, затем список файлов и папок для ручной загрузки на сервер
   (обычными файлами, не архивом; `app/config.php` и `app/var/` не трогать). Чек-лист — §11.0.
6. Числа, помеченные «предварительно» (нормы тестов, коэффициенты рейтинга), — стартовые значения. Они лежат в константах одного
   класса и меняются без переделки кода.
7. Прежде чем писать код против внешнего API (Telegram Bot API, SMTP хостинга, платёжный провайдер) — сверить детали с актуальной
   документацией: в плане описан замысел и проверки безопасности, а не гарантия, что имена полей не изменились.

Обозначения моделей: 🟢 Haiku · 🟡 Sonnet (или сам оркестратор, если бриф дороже работы) · 🔴 только оркестратор.

---

## 1. Цель и позиционирование

**Проблема.** IQ-тест — разовое событие. Подписка 399 ₽ за 30 дней сейчас продаёт отчёт об одном тесте: через неделю человеку
незачем возвращаться, значит — отмена, возврат или жалоба на списание.

**Решение — три опоры:**

| Опора | Что это в продукте |
|---|---|
| Число, которое честно меняется | Рейтинг каждого навыка (как шахматный), серия дней, место в лиге, уточняемый IQ |
| Повод зайти сегодня | Задача дня (одна на всех), личная тренировка на 3 минуты, задача недели, вызов от друга |
| Канал, по которому мы зовём | Telegram-бот с задачей дня прямо в чате; почта — запасной канал |

**Что обещаем и чего не обещаем.** Не пишем «повысим IQ», «станете умнее», «развивает мозг»: это недоказуемо (Lumosity в 2016 году
заплатила регулятору США 2 млн долларов за такую рекламу). Пишем: «тренируйте навыки решения задач», «следите за формой», «рейтинг
показывает, как вы решаете задачи этого типа». Нормы новых тестов подписываем «предварительная норма», пока не накопим свои данные.

**Одна подписка, цена прежняя** (`Iq\Billing\Plan`: 29 ₽ за 7 дней, затем 399 ₽ за 30 дней). Отдельных тарифов в этом плане нет.

**Бесплатно / по подписке** (единственный источник правды в коде — `Iq\Billing\Feature` + `AccessPolicy::allows`, §3.4):

| Бесплатно (рост и привычка) | По подписке |
|---|---|
| IQ-тест и число IQ (как сейчас) | Полный отчёт по тесту (как сейчас) |
| Задача дня, серия дней, процент решивших | Тренировка дня: ещё 4 задачи под свой уровень, разбор каждой |
| Telegram-бот и напоминания | Рейтинги навыков и их история, «заморозка» серии |
| Принять дуэль, создать 1 дуэль в день | Дуэли без лимита |
| Задача недели: участие и место | Разбор задач недели, история лиг |
| Таблицы Шульте 5×5 без ограничений; остальные тесты — первая попытка | Все тесты без лимита, история, подробные метрики, «созвездие» |
| — | Уточнённый IQ, месячный отчёт, семейный доступ, подготовка к тестам работодателей |

**Метрики успеха** (считает админка, задача S11): доля подписчиков, активных на 7-й и 30-й день (цель ≥ 40 % и ≥ 25 %); доля
профилей с подключённым Telegram среди закончивших тест (цель ≥ 20 %) и среди подписчиков (≥ 50 %); конверсия пробного периода
в первое полное списание; доля отмен в первый месяц; возвраты и жалобы на списание (цель — ноль после §6.8).

---

## 2. Что есть в коде сейчас (проверено по коду, от этого отталкиваемся)

| Факт | Следствие для плана |
|---|---|
| Профиль — только UUID в подписанной cookie `__Host-iq_p` (`Iq\Identity`), таблицы профилей **нет**. Cookie выдаёт только `POST /api/sessions` (опция маршрута `'profile' => 'issue'`) | Нужна таблица `profiles` и выдача профиля на маршрутах кабинета |
| Входа на другом устройстве нет: потерял cookie — потерял подписку | Вход по ссылке из письма и через Telegram (§5.1) — обязательная часть платного продукта |
| **Автопродления нет.** `subscriptions`: статус `active` или `canceled`, доступ = `current_period_end > now`. После 7 пробных дней ничего не списывается, подписка просто кончается. Провайдер — `MockProvider`; интерфейс `PaymentProvider::charge()` не знает о сохранённом способе оплаты | «Напоминание перед списанием» и «пауза» требуют сначала сделать продление (§6.8). До подключения настоящего провайдера оно работает на `MockProvider` и выключено флагом |
| Оплата привязана к прохождению: `POST /api/sessions/{id}/checkout`, `payments.session_id NOT NULL` с внешним ключом | Для оплаты из кабинета и для продлений `session_id` становится необязательным (§6.8) |
| Никакой отправки нет: ни почты, ни Telegram, ни push. Библиотек в `app/composer.json` нет | Модуль уведомлений с очередью в БД (§5.2) |
| `OriginCheck` отклоняет любой POST без нашего `Origin` | Вебхуку Telegram нужна опция маршрута `'origin' => false` и своя проверка секрета (S0.4) |
| CSP страниц: `frame-ancestors 'none'`, `X-Frame-Options: DENY`, `script-src 'self'` | Telegram Mini App во фрейме не делаем; вход из бота — кнопкой `login_url` (§6.2) |
| Задания: `Matrix::matrix/arrows`, `NumericSeries::build` — процедурные (бесконечные); `Bank::logic` — 24 шаблона со случайными числами; `Bank::VERBAL` — **71 задание** (13–15 на уровень сложности) | Для ежедневных тренировок вербальный банк мал: нужны пакеты заданий (S1.7) и списки «недавно показанного» |
| `Generator::build(seed)` собирает 30 заданий; внутри приватные `pattern()`, `text()`. По seed из токена первого задания тест пересобирается (`FirstQuestionToken`, живёт 24 ч) | Выносим `QuestionFactory`, **не меняя последовательность вызовов Rng**: иначе у людей с открытой главной изменится тест (S0.7, «золотой» тест) |
| Оценка: `Scorer::estimate(questions, answers, calibrated)` → `[θ, σ]`, IQ = 100 + 15θ, погрешность = 15σ; `Model::probability(θ, b, guess)`, `Model::DIFFICULTY`, `DISCRIMINATION = 1.3` | Рейтинг навыков и уточнённый IQ используют те же функции (DRY) |
| `RateLimiter::hit(bucket, ip, max, window)` — ключ хэшируется как есть, если это не IPv6 | Лимит «на профиль» — тем же методом с ключом `p:<uuid>` |
| Календарь админки — `Iq\Summary\MoscowDay` (UTC+3 без летнего времени) | Один календарь на весь продукт — московский день (§3.3) |
| Cron на хостинге: 4 строки (`calibrate`, `cleanup`, `reconcile`, `rollup`), запускается `/opt/php8.5/bin/php` | Добавляем **одну** строку — диспетчер `tick.php` (§5.3), а не по строке на задачу |
| Уборка (`Maintenance\Cleanup`) удаляет прохождения без денег; всё с платежами хранится | Новые таблицы добавляют свои правила хранения в тот же класс |
| Фронтенд: React 19 + Vite, без роутера; маршруты — два регулярных выражения в `App.tsx`; ленивые экраны — `screens/lazy.ts`; бюджет стартового JS ≤ 90 КБ gzip (сейчас 81,9) | Новые экраны — только ленивыми чанками; таблица маршрутов выносится в `routes.ts` |
| `QuestionView` — общая разметка задания (главная и тест); картинки рисует GD (`Share\Canvas`, `ShareCard`) | Тренировки и дуэли переиспользуют `QuestionView`; новые карточки — через общий каркас карточки |
| Тесты: PHPUnit (`tests/Unit`, `tests/Integration` через `TestApp::boot()`), PHPStan max, Playwright (`web/e2e`, своя база `E2E_DB`) | Каждая задача начинается с красного теста (§10) |

---

## 3. Сквозные решения

### 3.1 Принципы (как они применяются здесь)

| Принцип | Применение |
|---|---|
| **KISS** | Один календарь (Москва). Один диспетчер cron. Одна таблица `runs` на все тренировки, тесты, дуэли и лигу. Имя в лиге не хранится — считается из id профиля. Mini App, web push, слияние профилей, отдельные тарифы — не делаем (§13) |
| **DRY** | Задание любого режима делает `QuestionFactory`. Вероятность ответа — `Model::probability`. Доступ — `AccessPolicy::allows`. Картинки — общий каркас карточки на `Canvas`. Дуэль и задача недели — тот же «забег» (`run`) с общим seed |
| **SOLID** | Новая активность = новый класс `Activity` + строка в реестре, движок не меняется (O). Маленькие интерфейсы: `Activity`, `StepActivity`, `Channel`, `Mailer`, `HttpClient`, `Job` (I, D). Контроллеры тонкие: разбор запроса → сервис → ответ (S) |
| **TDD** | Красный тест → код → зелёный → рефакторинг. Чистые функции (рейтинг, серия, политика напоминаний, выбор попыток для уточнённого IQ) — модульные тесты по таблицам из этого плана. Всё с БД — интеграционные через `TestApp` |
| **Безопасность по умолчанию** | Верные ответы не уходят в браузер до ответа. Результат считает сервер по seed, клиентскому «счёту» не верим. Токены хранятся хэшем, одноразовые, применяются только POST-запросом. Вебхук проверяется по секрету. Подробно — §8 |

### 3.2 Новые модули (`app/src`, пространство имён `Iq\`)

| Модуль | Отвечает за | Сервисы / маршруты |
|---|---|---|
| `Profile` | Строка профиля, статистика (серия), имя для лиги | `services/profile.php` |
| `Auth` | Одноразовые токены, вход по почте, вход из Telegram, выход, удаление данных | `services/auth.php`, `routes/auth.php` |
| `Notify` | Очередь сообщений, каналы (Telegram, почта), шаблоны | `services/notify.php` |
| `Jobs` | Диспетчер фоновых задач | `services/jobs.php`, `cron/tick.php` |
| `Play` | «Забеги»: движок, реестр активностей, сами активности (`Play\Activity\*`), нормы | `services/play.php`, `routes/play.php` |
| `Skills` | Рейтинг навыков, история, серия дней | `services/skills.php` |
| `Telegram` | Bot API, вебхук, привязка, проверка `login_url` | `services/telegram.php`, `routes/telegram.php` |
| `Social` | Дуэли, задача недели, лига | `services/social.php`, `routes/social.php` |
| `Family`, `Report` | Семейный доступ; месячный отчёт | свои файлы сервисов и маршрутов |
| `Billing` (дополнение) | `Feature`, `Entitlement`, продление, пауза | `services/billing.php` |
| `Test` (дополнение) | `QuestionFactory`, пакеты вербальных заданий, новые генераторы | — |

Каждый модуль — свой файл в `app/services` и `app/routes` (их подхватывает `Infra\Modules`), поэтому параллельные задачи не правят
общий файл. Не называть пространство имён `Iq\Tests` — оно занято тестами.

### 3.3 Календарь: один на всех — московский

День, неделя (ISO, понедельник–воскресенье) и месяц считаются по Москве через существующий `Iq\Summary\MoscowDay` (используем как есть,
добавляем методы `isoWeek(): string` — вида `2026-W49` — и `month(): string`). Задача дня одна на всех, поэтому и граница дня
одна; у серии та же граница. Аудитория — Россия, летнего времени нет. Цена решения: у жителя Владивостока «день» кончается в 7 утра —
это приемлемо и даже удобно. Личный часовой пояс нужен только для часа напоминания: храним **минуту суток в UTC**
(`profiles.remind_minute_utc`), сайт пересчитывает её из местного времени браузера.

Детерминированные «общие» seed (задача дня, задача недели): первые 8 байт `HMAC-SHA256(ключ, "daily|2026-12-03")`, где ключ выведен из
секрета приложения с меткой `play-seed` (как ключ cookie); старший бит обнуляется, чтобы число помещалось в `int`. Без секрета
завтрашнюю задачу не предсказать. Один помощник: `Play\Seeds::for(string $label): int`.

### 3.4 Доступ: одна точка

```php
enum Feature { case Training; case Ratings; case StreakFreeze; case DuelsUnlimited; case WeeklyReview;
               case TestsUnlimited; case RefinedIq; case Report; case Family; case Prep; }

final readonly class Entitlement {            // ответ на вопрос «есть ли у профиля подписка сейчас и откуда»
    public function __construct(public bool $active, public ?Subscription $own, public ?string $viaOwnerId) {}
}
// AccessPolicy (дополнение, старые методы остаются):
public function entitlementOf(string $profileId): Entitlement;   // своя подписка или подписка владельца семьи (фаза S9)
public function allows(string $profileId, Feature $f): bool;     // сейчас: все Feature требуют entitlement->active
```

Все новые проверки — только через `allows()`. `subscriptionOf()` остаётся «своей» подпиской: ею пользуется оплата. Бесплатные вещи
проверок не содержат. Правило «первая попытка теста бесплатно» — в `Play\RunService` (свойство активности `access()`: `Free`,
`FirstFree`, `Subscriber`).

### 3.5 Слои и транзакции

`api.php → Kernel → middleware → контроллер (Iq\Api\*) → сервис → репозиторий → MySQL`. Любое изменение «забега» — в транзакции под
`SELECT … FOR UPDATE` строки `runs` (как `SessionController` делает с прохождением). Гонки за ограниченный ресурс (место в семье,
одна попытка в дуэли) закрываются уникальным ключом в БД, а не проверкой в коде. Внешние запросы (Telegram, SMTP, провайдер) —
только вне транзакций и только с таймаутами.

### 3.6 Флаги функций

`app/config.php`: `'features' => ['club' => false, 'email' => false, 'telegram' => false, 'duels' => false, 'weekly' => false,
'tests' => false, 'renewal' => false, 'family' => false, 'prep' => false]`. `Config` получает свойство `features`
(`array<string, bool>`; в `dev` и `test` по умолчанию всё включено, в `prod` — выключено; окружение `IQ_FEATURES=club,telegram`
перекрывает). Выключенная функция: маршруты отвечают 404, задачи диспетчера пропускаются, фронтенд узнаёт флаги из `GET /api/me`.
Так код фазы можно загрузить заранее и включить одной строкой конфига после проверки.

### 3.7 Чего придерживаемся в интерфейсе

Мобильный экран 360 px — основной; цели касания ≥ 44 px; анимации только `transform`/`opacity`, уважаем `prefers-reduced-motion`.
Бренд «ночное небо»: токены из `web/src/styles.css`, цвета навыков `--c1…--c4` (новым навыкам — свои цвета в том же ряду),
звезда и знак — из `web/src/brand.tsx`. Кабинет тёмный, как сайт (админка остаётся светлой).

---

## 4. Данные

Соглашения — как в `app/migrations/001_init.sql`: каждая команда идемпотентна (`CREATE TABLE IF NOT EXISTS`; `ALTER` — через проверку
`information_schema`, образец — `006_share.sql`), времена — UTC `DATETIME(3)`, движок и кодировка — `ENGINE=InnoDB DEFAULT
CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci`. Сокращения ниже: `ID` = `CHAR(36) CHARACTER SET ascii COLLATE ascii_bin`,
`A(n)` = `VARCHAR(n) CHARACTER SET ascii`, `AB(n)` = `… COLLATE ascii_bin`. Внешних ключей между новыми таблицами нет (удаление —
в `Cleanup` и в «удалить мои данные»). **Перед созданием файла проверить последний номер в `app/migrations`** (рядом может идти
другая работа) и взять следующий; номера ниже — ориентир.

```sql
-- 007_club_foundation.sql (фаза S0)
profiles(
  id ID NOT NULL, created_at DATETIME(3) NOT NULL,
  email VARCHAR(254) NULL, email_verified_at DATETIME(3) NULL,
  remind_enabled TINYINT(1) NOT NULL DEFAULT 1,
  remind_minute_utc SMALLINT UNSIGNED NULL,            -- 0..1439; NULL — время не выбрано
  PRIMARY KEY (id), UNIQUE KEY ux_profiles_email (email), KEY ix_profiles_remind (remind_enabled, remind_minute_utc))

profile_stats(
  profile_id ID NOT NULL,
  streak SMALLINT UNSIGNED NOT NULL DEFAULT 0, best_streak SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  last_day DATE NULL,                                  -- последний день активности по Москве
  freeze_week A(8) NULL,                               -- ISO-неделя (2026-W49), в которой потрачена заморозка
  solved INT UNSIGNED NOT NULL DEFAULT 0,
  recent JSON NULL,                                    -- {"verbal":[…60],"logic":[…8],"num":[…4]} — недавно показанные типы
  league_tier TINYINT UNSIGNED NULL,
  PRIMARY KEY (profile_id))

login_tokens(
  token_hash BINARY(32) NOT NULL,                      -- SHA-256 токена; сам токен не хранится
  purpose A(12) NOT NULL,                              -- login | verify | tg_link
  profile_id ID NULL, email VARCHAR(254) NULL,
  created_at DATETIME(3) NOT NULL, expires_at DATETIME(3) NOT NULL, used_at DATETIME(3) NULL,
  PRIMARY KEY (token_hash), KEY ix_login_tokens_expires (expires_at))

outbox(
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, profile_id ID NOT NULL,
  channel A(12) NOT NULL,                              -- telegram | email
  template A(32) NOT NULL, payload JSON NOT NULL,
  dedupe_key AB(96) NULL,
  kind A(8) NOT NULL DEFAULT 'reminder',               -- critical | event | reminder (лимиты — §5.2)
  status A(12) NOT NULL DEFAULT 'pending',             -- pending | sending | sent | failed | skipped
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  send_after DATETIME(3) NOT NULL, created_at DATETIME(3) NOT NULL, sent_at DATETIME(3) NULL, last_error VARCHAR(255) NULL,
  PRIMARY KEY (id), UNIQUE KEY ux_outbox_dedupe (dedupe_key), KEY ix_outbox_due (status, send_after),
  KEY ix_outbox_profile (profile_id, created_at))

job_runs(job A(32) NOT NULL, last_run_at DATETIME(3) NOT NULL, last_result VARCHAR(255) NULL, PRIMARY KEY (job))

-- 008_runs.sql (фазы S0–S1)
runs(
  id ID NOT NULL, profile_id ID NOT NULL,
  activity A(24) NOT NULL,                             -- daily | training | duel5 | weekly | schulte | digit_span | …
  scope AB(40) NULL,                                   -- daily:2026-12-03 | training:2026-12-03 | duel:K7Q2M9XA | weekly:2026-W49; NULL — свободная попытка
  seed BIGINT UNSIGNED NOT NULL,
  status A(12) NOT NULL DEFAULT 'started',             -- started | finished | expired
  state JSON NULL,                                     -- серверное: задания с ответами, журнал; обнуляется через 90 дней
  score INT NULL, duration_ms INT UNSIGNED NULL,
  valid TINYINT(1) NOT NULL DEFAULT 1,                 -- 0 — неправдоподобный результат: в нормы, лиги и созвездие не идёт
  result JSON NULL,                                    -- публичный итог: метрики, процентиль
  created_at DATETIME(3) NOT NULL, finished_at DATETIME(3) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY ux_runs_scope (profile_id, scope),        -- одна попытка профиля на день / дуэль / неделю (NULL не ограничивается)
  KEY ix_runs_profile (profile_id, activity, created_at),
  KEY ix_runs_scope (scope, status, score),
  KEY ix_runs_created (status, created_at))

profile_skills(profile_id ID NOT NULL, skill A(12) NOT NULL,       -- pattern | num | logic | verbal | spatial
  theta DOUBLE NOT NULL, answers INT UNSIGNED NOT NULL DEFAULT 0, updated_at DATETIME(3) NOT NULL,
  PRIMARY KEY (profile_id, skill))
skill_history(profile_id ID NOT NULL, skill A(12) NOT NULL, day DATE NOT NULL, rating SMALLINT UNSIGNED NOT NULL,
  PRIMARY KEY (profile_id, skill, day))
daily_stats(day DATE NOT NULL, answered INT UNSIGNED NOT NULL DEFAULT 0, correct INT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (day))
training_item_stats(kind AB(48) NOT NULL, shown INT UNSIGNED NOT NULL DEFAULT 0, correct INT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (kind))
payments (ALTER, задача S1.8): session_id → NULL допустим (оплата из кабинета и продление — без прохождения);
                               + kind A(12) NOT NULL DEFAULT 'checkout'      -- checkout | renewal

-- 009_telegram.sql (фаза S2)
telegram_links(tg_user_id BIGINT NOT NULL, profile_id ID NOT NULL, chat_id BIGINT NOT NULL,
  linked_at DATETIME(3) NOT NULL, blocked_at DATETIME(3) NULL,
  PRIMARY KEY (tg_user_id), UNIQUE KEY ux_telegram_profile (profile_id))
telegram_updates(update_id BIGINT NOT NULL, received_at DATETIME(3) NOT NULL,
  PRIMARY KEY (update_id), KEY ix_telegram_updates_time (received_at))

-- 010_duels.sql (фаза S3)
duels(code AB(8) NOT NULL, owner_profile_id ID NOT NULL, seed BIGINT UNSIGNED NOT NULL,
  created_at DATETIME(3) NOT NULL, expires_at DATETIME(3) NOT NULL,
  PRIMARY KEY (code), KEY ix_duels_owner (owner_profile_id, created_at))     -- участники — строки runs со scope = 'duel:<code>'

-- 011_weekly.sql (фаза S4)
weekly_standings(week A(8) NOT NULL, profile_id ID NOT NULL,
  score SMALLINT UNSIGNED NOT NULL, duration_ms INT UNSIGNED NOT NULL,
  place INT UNSIGNED NULL, tier TINYINT UNSIGNED NULL,                        -- заполняются при закрытии недели
  PRIMARY KEY (week, profile_id), KEY ix_weekly_rank (week, score DESC, duration_ms))

-- 012_norms.sql (фаза S5)
norms(activity A(24) NOT NULL, n INT UNSIGNED NOT NULL, mean DOUBLE NOT NULL, sd DOUBLE NOT NULL, updated_at DATETIME(3) NOT NULL,
  PRIMARY KEY (activity))

-- 013_reports.sql (фаза S7)
reports(profile_id ID NOT NULL, month A(7) NOT NULL, data JSON NOT NULL, share_id AB(16) NULL, created_at DATETIME(3) NOT NULL,
  PRIMARY KEY (profile_id, month), UNIQUE KEY ux_reports_share (share_id))

-- 014_renewal.sql (фаза S8) — ALTER через information_schema
subscriptions: + payment_method A(64) NULL            -- токен способа оплаты у провайдера; данных карты у нас нет
               + resume_at DATETIME(3) NULL, + renew_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
               + next_attempt_at DATETIME(3) NULL, + cancel_reason A(12) NULL    -- user | unpaid | expired
               + KEY ix_subscriptions_due (status, current_period_end)

-- 015_family.sql (фаза S9)
family_members(profile_id ID NOT NULL, owner_profile_id ID NOT NULL, label VARCHAR(40) NULL,   -- подпись видит только владелец
  joined_at DATETIME(3) NOT NULL, PRIMARY KEY (profile_id), KEY ix_family_owner (owner_profile_id))
family_invites(code AB(10) NOT NULL, owner_profile_id ID NOT NULL, created_at DATETIME(3) NOT NULL, expires_at DATETIME(3) NOT NULL,
  used_by ID NULL, used_at DATETIME(3) NULL, PRIMARY KEY (code), KEY ix_family_invites_owner (owner_profile_id, created_at))
```

**Хранение** (добавить в `Iq\Maintenance\Cleanup`, пачками по `BATCH`, сроки — константы класса): `runs.state` обнуляется через 90
дней (строка с итогом остаётся); брошенные `started`-забеги старше 2 суток → `expired`; `telegram_updates` — 2 дня; `login_tokens` —
2 дня после `expires_at`; `outbox` в статусах `sent|skipped|failed` — 30 дней (у отправленных `payload` затирается сразу, §5.2);
`duels` и их забеги — 30 дней после `expires_at`; всё остальное — пока жив профиль.

**Объём.** Забег тренировки ≈ 3 КБ, теста ≈ 1 КБ. 10 000 активных в день → ≈ 40 МБ в день до обнуления `state`, ≈ 3,6 ГБ на 90
дней. Если упрёмся в диск хостинга раньше, чем переедем на VDS, — сократить срок `state` до 30 дней (одна константа).

---

## 5. Общие механизмы

### 5.1 Профиль и вход

**Профиль.** `ProfileRepository::ensure(id, now)` (`INSERT IGNORE`) вызывается там, где профилю впервые нужны свойства: первый
`GET /api/me` с cookie, привязка Telegram, подтверждение почты, оплата. Маршруты, где новичок совершает действие (старт забега,
принять дуэль, принять приглашение в семью), получают опцию `'profile' => 'issue'` — как `POST /api/sessions`.
Имя в лиге и дуэлях не хранится и не вводится человеком: `Nickname::of(profileId)` = название звезды из списка в 64 слова + «-» +
три цифры, оба из `sha256("nick|" . id)` (например, «Вега-417»). Публичного текста от пользователей на сайте нет — модерация не нужна.

**Вход по ссылке из письма** (без паролей):

| Запрос | Поведение |
|---|---|
| `POST /api/auth/email {email}` → **всегда 204** | По ответу нельзя узнать, есть ли такая почта. Почта принадлежит профилю Q (по `profiles.email`) → токен `login` на Q. Почты нет ни у кого и запрос пришёл с cookie профиля P → токен `verify` (P, email): «сохранить прогресс». Нет ни Q, ни P → токен `verify` на новый профиль. Письмо `login_link` ставится в очередь и сразу отправляется (§5.2). Лимиты: `auth_email` 5 в минуту и 20 в сутки на адрес, 3 в час на почту (`hit('auth_mail', 'e:' . sha1(email), 3, 3600)`) |
| `POST /api/auth/consume {token}` → 200 `{to}` + `Set-Cookie` | Токен гасится одним запросом `UPDATE … SET used_at = ? WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?`; `rowCount() !== 1` → 410 `Ссылка устарела. Запросите новую.` (одинаково для неверного, просроченного и использованного). `login` → cookie профиля из токена, `email_verified_at` проставляется. `verify` → почта записывается профилю из токена; если её за это время занял другой профиль — вход в него |
| `POST /api/auth/logout` → 204 | Cookie профиля с `Max-Age=0` (общий компьютер) |
| `POST /api/me/delete {confirm: "удалить"}` → 204 | Удаляет данные профиля во всех новых таблицах, отвязывает Telegram, отменяет подписку, затирает почту в прохождениях; платежи и строка подписки остаются (учёт). Cookie сбрасывается |

Токен — 32 случайных байта в base64url; в БД только SHA-256; живёт 30 минут; одноразовый. Ссылка — `https://…/in#<токен>`:
**фрагмент** не уходит на сервер, не попадает в журналы и `Referer`. Страницу `/in` открывает и почтовый сканер, и предпросмотр
мессенджера — токен при этом не тратится, потому что гасит его только POST со страницы. Почта из успешной оплаты записывается в
`profiles.email`, если поле пустое (`PaymentListener`); `UNIQUE (email)` — при конфликте не перезаписываем.
Известное ограничение: два профиля с одной почтой не сливаются (§13).

### 5.2 Уведомления

```php
namespace Iq\Notify;
interface Channel  { public function name(): string; public function send(Recipient $to, Message $m): SendResult; }   // Ok | Retry(сек) | Gone
interface Template { public function name(): string; public function kind(): Kind;   // Kind: Critical | Event | Reminder
                     /** @param array<string, mixed> $data */ public function render(string $channel, array $data): Message; }
interface Mailer   { public function send(string $to, string $subject, string $text, string $html): void; }
final readonly class Message { /** @param list<list<Button>> $buttons */ public function __construct(public string $text, public ?string $subject = null, public array $buttons = []) {} }
```

- `Notifier::notify(profileId, template, data, sendAfter = now, dedupeKey = null): bool` — выбирает канал (Telegram, если привязан,
  не заблокирован и флаг включён; иначе почта, если она есть; иначе ничего) и кладёт строку в `outbox` (`INSERT IGNORE` по
  `dedupe_key`). У шаблона есть вид (`Template::kind()`), от него лимит на профиль за московский день (проверка здесь же, индекс
  `ix_outbox_profile`): **`reminder` — не больше одного** (`daily_task`, `weekly_open`, `weekly_last_call`); `event` — не больше
  пяти (`duel_answered`, `weekly_result`, `report_ready`, `family_joined`, `inactive_paying`); `critical` — без лимита
  (`login_link`, `precharge`, `receipt`, `renewal_failed`).
- `OutboxSender` (задача диспетчера, каждый запуск): под `GET_LOCK` (один отправитель за раз) берёт до 50 строк `pending` с наступившим
  `send_after`, по одной: `sending` и `attempts + 1` (отдельный commit) → `Template::render` → `Channel::send`. `Ok` → `sent`, `payload`
  заменяется на `{}` (в нём могла быть ссылка входа). `Retry` → `pending`, `send_after = now + max(сек, 2^attempts минут)`; пять попыток →
  `failed`. `Gone` → `failed`; для Telegram привязка помечается `blocked_at`. Зависшие в `sending` дольше 10 минут: `critical` —
  обратно в `pending`, остальные — `skipped` (лучше пропустить напоминание, чем прислать два). Потолок запуска: 600 сообщений или 40 секунд;
  в Telegram не чаще 25 сообщений в секунду.
- `TelegramChannel` — через `Telegram\BotApi` (§6.2). `EmailChannel` — через `Mailer`; реализация `SmtpMailer` на PHPMailer
  (`composer require phpmailer/phpmailer` в `app/`; `app/vendor` загружается на сервер папкой), в тестах — `ArrayMailer`.
  Письмо: текст + простой HTML без внешних картинок; у некритичных — заголовок `List-Unsubscribe` и ссылка на настройки.
  Конфиг: `'mail' => ['host', 'port', 'user', 'pass', 'from', 'from_name']`.
- Письмо со ссылкой входа отправляется сразу в запросе (одна попытка, таймаут 5 секунд); не вышло — остаётся в очереди.
- Шаблоны — по классу на сообщение в `Iq\Notify\Templates`, чистые функции (данные → текст); реестр — в `services/notify.php`.
  Список: `login_link`, `daily_task`, `duel_answered`, `weekly_open`, `weekly_last_call`, `weekly_result`, `report_ready`,
  `family_joined`, `precharge`, `receipt`, `renewal_failed`, `inactive_paying`.

Канал за интерфейсом — не формальность: доступность Telegram в России может измениться, и второй мессенджер должен добавляться
одним классом `Channel`, без правок планировщика и шаблонов.

### 5.3 Диспетчер фоновых задач

```php
namespace Iq\Jobs;
interface Job { public function name(): string; public function everySeconds(): int; public function feature(): ?string;
                /** @return array<string, int|string> итог для журнала */ public function run(Deadline $deadline): array; }
```

`Scheduler::tick()`: по порядку реестра — флаг включён? `job_runs.last_run_at + everySeconds() <= now`? → `GET_LOCK('job:<имя>', 0)` →
`run()` с остатком общего бюджета (50 секунд на запуск) → запись в `job_runs` → снять блокировку. Исключение одной задачи пишется в
журнал и не мешает остальным (как цикл в `Billing::reconcile`). Календарной логики в диспетчере нет: «еженедельные» и «ежемесячные»
задачи запускаются раз в час и сами проверяют, осталась ли необработанная закрытая неделя или месяц, — так пропущенный запуск
догоняется сам. Каждая задача работает пачками и продолжает с того же места в следующий запуск.

`app/cron/tick.php` — по образцу `cron/reconcile.php` (только CLI, `Migrator::ensureUpToDate()`, код возврата). Строка cron — одна:

```
*/5 * * * * /opt/php8.5/bin/php /home/c/cv55478/iq.ozzy1986.com/app/cron/tick.php >> /home/c/cv55478/iq.ozzy1986.com/app/var/log/cron-tick.log 2>&1
```

(если панель хостинга разрешает запуск каждую минуту — поставить `* * * * *`: письма и ответы на дуэли уходят быстрее).

| Задача | Период | Что делает |
|---|---|---|
| `outbox_send` | каждый запуск | §5.2 |
| `billing_notices` | каждый запуск | Напоминание перед списанием, письмо неактивным платящим (§6.8) |
| `renew` | 30 минут | Продление и возобновление после паузы (§6.8) |
| `reminders` | каждый запуск | Задача дня в Telegram в выбранный человеком час (§6.2) |
| `weekly_notices` | 1 час | «Новая задача недели», «осталось 6 часов» (§6.4) |
| `weekly_close` | 1 час | Места и лиги закрытой недели (§6.4) |
| `norms` | 24 часа | Свои нормы тестов (§5.8) |
| `monthly_reports` | 1 час | Отчёты за закрытый месяц (§6.7) |

### 5.4 Движок «забегов» (`Iq\Play`)

Забег (`run`) — одна попытка любой активности: задача дня, тренировка, тест, дуэль, задача недели. Активности — чистые классы без
БД и часов, всё чтение и запись делает `RunService`.

```php
enum Access { case Free; case FirstFree; case Subscriber; }

interface Activity {
    public function key(): string;                                   // 'daily', 'training', 'schulte', …
    public function access(): Access;
    public function ttlSeconds(): int;                               // сколько живёт начатый забег
    public function start(StartContext $ctx): Started;               // Started{ int seed, array state, array payload }
    public function finish(array $state, array $log, int $elapsedMs): Outcome;   // Outcome{ int score, bool valid, array result, list<SkillAnswer> answers }
}
interface StepActivity extends Activity {                            // пошаговые: ответ → сразу проверка
    public function answer(array $state, int $step, StepInput $in): StepOutcome;  // StepOutcome{ array state, ?array feedback, ?array next, bool done }
}
interface RunListener { public function finished(Run $run, Outcome $outcome): void; }   // рейтинг, серия, статистика дня, лига, уведомление о дуэли
```

`StartContext` несёт: id профиля, `scope`, день, снимок навыков (θ по навыкам), списки «недавно показанного», фабрику `Rng`. Реестр
`Activities` (ключ → экземпляр) собирается в `services/play.php`: **новая активность = класс + одна строка регистрации**.
Слушатели — список в том же файле (образец — `Billing\PaymentListener`).

| Эндпоинт | Правила |
|---|---|
| `POST /api/runs {activity, scope?, answer?}` → 201 `Run` | Опции: `profile => issue`, лимит `run_start` 60 в минуту на профиль. Проверка `Access`. `scope` клиент передаёт только для дуэли (`duel:<код>`); у задачи дня, тренировки и недели его проставляет сервер. `answer` — сразу ответить на шаг 0 (§6.1). Для `scope` seed — общий (`Seeds::for`) или из таблицы дуэли; попытка с тем же `(profile, scope)` уже есть → 200 с ней (продолжение или готовый итог). Вставка под уникальным ключом: гонка двух запросов даёт одну строку |
| `GET /api/runs/{id}` → `Run` | Чужой или несуществующий id → 404 `Не найдено` (одинаково) |
| `POST /api/runs/{id}/answer {step, option?, value?, ms?}` → `StepResult` | Только `StepActivity`. `step` обязан равняться числу уже данных ответов; повтор прошлого шага с тем же вводом возвращает сохранённый исход (сетевой повтор безопасен), с другим — 409 `Шаг уже пройден`. Последний шаг завершает забег в той же транзакции. `ms` — как у ответов теста: 0…600000 |
| `POST /api/runs/{id}/finish {log?}` → `Run` | Идемпотентно. Для тестов с журналом (`max_body` 16384) и для выхода по таймеру: неотвеченное считается неверным |

```ts
Run        = { id, activity, scope: string|null, status: 'started'|'finished'|'expired',
               payload: object,      // публичные данные активности; у пошаговых — текущий шаг {n, total, question}
               result?: object }     // после завершения: score, метрики, процентиль, разбор (если положен)
StepResult = { done: boolean, feedback?: { correct: boolean, right: number, explain: string },   // нет в «слепых» режимах (дуэль, неделя, экзамен)
               next?: { n: number, total: number, question: Question }, run?: Run }
```

**Когда время вышло** (`created_at + ttlSeconds < now`). Пошаговый забег со `scope` (дуэль, неделя, тренировка) не пропадает: при
следующем обращении к нему (`answer`, `finish`, `GET`, таблица дуэли, `GET /api/weekly`) `RunService` завершает его сам — неотвеченное
считается неверным, итог и место засчитываются; запоздавший `answer` получает 410 `Время вышло` с готовым итогом. Свободная попытка
теста без `scope` становится `expired` без результата. Забеги, к которым никто не вернулся, помечает `expired` ночная уборка.

Инварианты (на каждый — тест): в `payload` и `next` никогда нет `correct`, `explain`, `kind`, `difficulty` — задание наружу отдаёт
только `QuestionFactory::public()`; итог считает сервер из `state` и seed; длительность забега — серверная (`finished_at − created_at`),
ей и сравниваются участники дуэли и лиги; все изменения — под блокировкой строки забега.

### 5.5 Фабрика заданий

```php
namespace Iq\Test;
final class QuestionFactory {
    /** Одно задание категории и уровня: [задание без id (kind/cat/difficulty — как в Generator), тип для списка повторов]. */
    public static function one(Rng $rng, string $cat, int $difficulty, array $avoid = [], bool $arrow = false, bool $extended = false): array;
    /** Публичный вид задания: то же, что делает Generator::publicQuestions для одного элемента. */
    public static function public(array $question): array;
}
```

`Generator::build()` сохраняет цикл и сортировку, но берёт задания из фабрики. **Порядок и число обращений к `Rng` не меняются**:
сначала (S0.7) пишется «золотой» тест — SHA-256 от JSON `Generator::build(seed)` для 50 зафиксированных seed, снятый со старого кода, —
и рефакторинг обязан оставить его зелёным. `$extended = true` (только тренировки, дуэли и неделя — не IQ-тест) добавляет к
`Bank::VERBAL` пакеты `Iq\Test\Verbal\PackNN::ITEMS` (тот же формат; тип задания — `p<пакет>:<индекс>`); IQ-тест по-прежнему берёт
только исходный банк, пока задания пакетов не накопят статистику (`training_item_stats`).

### 5.6 Рейтинг навыков (`Iq\Skills\Rating`, чистые статические функции)

Шкала θ — та же, что в `Scoring\Model` (среднее 0, σ = 1). После каждого ответа на задание навыка:

```
p  = Model::probability(θ, b, guess)        // b — откалиброванная сложность типа (CalibrationRepository), иначе Model::DIFFICULTY[уровень]; guess = 1 / число вариантов
K  = max(0.06, 0.40 / (1 + n / 8))          // n — сколько ответов по навыку уже учтено
θ' = clamp(θ + K · (y − p), −3.5, 3.5)      // y = 1 за верный ответ, 0 за неверный;  n' = n + 1
рейтинг = clamp(round(1000 + 200 · θ), 200, 1800)
уровень следующего задания = clamp(round(θ − 0.25) + 3, 1, 5)      // цель — около 70 % верных ответов
```

Константы — в классе (`K_START`, `K_FLOOR`, `K_HALF`, `THETA_LIMIT`, `TARGET`): предварительные, настраиваются по данным.
Проверочные примеры для тестов (посчитаны вручную, допуск 1e-4):

| θ | n | b | guess | ответ | p | K | θ' | рейтинг |
|---|---|---|---|---|---|---|---|---|
| 0 | 0 | 0 | 0,2 | верно | 0,6 | 0,40 | 0,16 | 1032 |
| 0 | 0 | 0 | 0,2 | неверно | 0,6 | 0,40 | −0,24 | 952 |
| 1 | 8 | 0 | 0,2 | верно | 0,828668 | 0,20 | 1,034266 | 1207 |
| любое | 100 | — | — | — | — | 0,06 (нижняя граница) | — | — |
| 3,49 | 0 | 2 | 0,2 | верно | 0,899 | 0,40 | 3,5 (обрезано) | 1700 |

Уровень: θ = 0 → 3; θ = 0,8 → 4; θ = −1,3 → 1; θ = 2,6 → 5.

Начальное значение: при первом обращении всем четырём навыкам ставится `clamp((IQ − 100) / 15, −2, 2)` из последнего законченного теста
профиля, иначе 0; `n = 0`. Рейтинг обновляют забеги `daily`, `training`, `duel5`, `weekly`; IQ-тест и «подготовка» — нет. Обновление —
слушатель `UpdateSkills`: применяет ответы по порядку, пишет `profile_skills` и строку дня в `skill_history`. Ответы тренировок в
калибровку IQ-теста **не идут**; отдельно считается `training_item_stats` (показано / верно по типу) — для контроля качества новых заданий.
Рейтинг считается всем, показывается — подписчикам (`Feature::Ratings`).

### 5.7 Серия дней (`Iq\Skills\Streak`, неизменяемый объект)

Состояние: `count`, `best`, `lastDay`, `freezeWeek`. Активностью считается любой завершённый забег (включая задачу дня).
`after(MoscowDay $day, bool $canFreeze): Streak`:

| `lastDay` | Условие | Результат |
|---|---|---|
| = день | — | без изменений |
| = день − 1 | — | `count + 1` |
| = день − 2 | `canFreeze` и `freezeWeek` ≠ ISO-неделя пропущенного дня | `count + 1`, `freezeWeek` = неделя пропущенного дня |
| иначе (или пусто) | — | `count = 1` |

Всегда: `best = max(best, count)`, `lastDay = день`. `canFreeze` = `Feature::StreakFreeze` (одна заморозка на ISO-неделю).
Для показа — `current(MoscowDay $today, bool $canFreeze): int`: `lastDay ≥ сегодня − 1` → `count`; `lastDay = сегодня − 2` и заморозка
доступна → `count` (с пометкой «серия под угрозой»); иначе 0. Счётчик в БД при этом не трогаем — он исправится при следующей активности.

### 5.8 Нормы и процентили (`Iq\Play\Norms`)

`percentile(activity, score): int` (1…99) = Φ(±(x − mean) / sd), где x — `score` или `ln(score)` для времён. Φ — из существующего
`Scorer::erf` (вынести `Scoring\Normal::cdf`, `Scorer::percentileOf` переводится на него; тесты Scorer остаются зелёными).
Параметры — из таблицы `norms`, а пока её строки нет — из констант `Norms::REFERENCE` (§6.5). `source(activity)` возвращает
`reference` или `site` и число участников: интерфейс подписывает «предварительная норма» либо «по N участникам».
Задача `norms` раз в сутки: по каждой активности берёт **первую** правдоподобную (`valid = 1`) попытку каждого профиля (повторные
завышены тренировкой), отбрасывает по 2 % с краёв и при n ≥ 300 записывает среднее и σ.

### 5.9 Кабинет (фронтенд)

- `web/src/routes.ts` — таблица «регулярное выражение → ленивый экран»; `App.tsx` сверяется с ней перед главной. В стартовый JS попадает
  только таблица (≤ 1 КБ); бюджет 90 КБ gzip проверяет `prod.spec.ts`. Каждый новый чанк ≤ 25 КБ gzip.
- `web/src/club/`: `api.ts` (типы и вызовы; `request` экспортируется из `web/src/api.ts`), `Me.tsx` (каркас с вкладками **Сегодня /
  Тесты / Лига / Профиль**; на телефоне — нижняя панель), `Today.tsx`, `TestsTab.tsx`, `League.tsx`, `ProfileTab.tsx`, `Play.tsx`
  (`/play/{id}`: выбирает проигрыватель по `run.activity`), `StepPlayer.tsx` (на `QuestionView` + панель «верно / неверно, пояснение,
  дальше»), проигрыватели тестов — каждый своим чанком, `Login.tsx` (`/in`, `/tg`), `club.css`.
- Маршруты страниц: `/me`, `/me/tests`, `/me/league`, `/me/profile`, `/me/report/{месяц}`, `/play/{id}`, `/today`, `/tests`, `/tests/{ключ}`,
  `/d/{код}`, `/f/{код}`, `/prep`, `/in`, `/tg`. Заголовки и описания — `PageMeta` (у `/in`, `/tg`, `/me…`, `/play…` — `noindex`).
- `GET /api/me` — один запрос на экран «Сегодня», не больше шести запросов к БД по индексам:

```ts
Me = { profile: { nick, email: string|null, email_verified: boolean, telegram: boolean,
                  remind: { enabled: boolean, minute_utc: number|null } } | null,            // null — cookie профиля нет
       features: Record<string, boolean>,
       plan: Plan, offer: PriceOffer, subscription: Subscription|null, access: boolean,   // как в SessionState
       streak: { count: number, best: number, at_risk: boolean, freeze_available: boolean },
       today: { day: string, daily: { run_id: string|null, done: boolean, correct: boolean|null, solved_pct: number|null },
                training: { run_id: string|null, done: boolean } },
       skills: { key: string, title: string, rating: number|null, delta_7d: number|null }[],  // rating = null без подписки
       weekly: { week: string, done: boolean, place: number|null, participants: number } | null,
       iq: { session_id: string, iq: number, margin: number, finished_at: string } | null }
```

- Ссылка «Кабинет» в шапке сайта появляется, когда в `localStorage` есть метка `iq.me` (ставится при первом открытии `/me`) — без
  запроса к API на главной.

---

## 6. Функции

### 6.1 Задача дня и тренировка (фаза S1)

**Что видит человек.** Вкладка «Сегодня»: задача дня — та же, что у всех; после ответа — верно или нет, пояснение, «решили 64 %
участников», серия дней. Подписчику дальше — «Тренировка: ещё 4 задачи, около 3 минут»; после неё — как изменились рейтинги навыков.
Без подписки на месте тренировки — закрытая карточка с тем, что внутри, и кнопкой пробного периода.

**Задача дня** (`Play\Activity\Daily`, `StepActivity`, `Access::Free`, scope `daily:<день>`, один шаг):
- категория — `['num', 'logic', 'verbal'][N mod 3]`, N — число дней от 2026-01-01 (только текстовые задания: их можно показать и решить
  прямо в Telegram); уровень по дню недели: пн 2, вт 3, ср 3, чт 4, пт 3, сб 4, вс 5;
- задание: `QuestionFactory::one(new Rng(Seeds::for("daily|<день>")), cat, уровень, extended: true)` — одно на всех;
- `GET /api/daily` → `{day, question, solved_pct}` — публично, без профиля (страница `/today` и боты поисковиков не создают строк);
  забег создаётся первым ответом: `POST /api/runs {activity: "daily", answer: {option, ms}}` → 201 `{run, step: StepResult}`
  (необязательное поле `answer` у старта — «создать и ответить на шаг 0» в одной транзакции, годится для любой пошаговой активности);
- слушатель `DailyStats` увеличивает `daily_stats` (`INSERT … ON DUPLICATE KEY UPDATE`); `solved_pct` отдаётся при `answered ≥ 20`.

**Тренировка** (`Play\Activity\Training`, `StepActivity`, `Access::Subscriber`, scope `training:<день>`, 4 шага, с пояснением после
каждого ответа; `ttlSeconds` 86 400 — начатую можно закончить до конца суток):
- seed — `Seeds::for("training|<день>|<profileId>")`; повторное открытие даёт те же задания;
- навыки: самый слабый по рейтингу `w` и остальные три `o0, o1, o2` в порядке `Categories::TITLES`; слоты —
  `[w, o[N mod 3], w, o[(N + 1) mod 3]]` (слабому — половина, остальные чередуются);
- уровень слота — `Rating::level(θ навыка)`; у второго задания слабого навыка — на 1 выше (не больше 5);
- повторы: `avoid` из `profile_stats.recent` (вербальные — последние 60 типов, логические — 8, числовые — 4); если фабрика ответила
  «не осталось» — повтор без `avoid` (тренировка не должна падать). Слушатель `RememberRecent` дописывает показанные типы;
- итог: `{correct, total, skills: [{key, title, before, after}], streak}`.

**Оплата из кабинета (S1.8).** Сейчас оплата есть только у законченного теста. Добавляется `POST /api/me/checkout {email,
expected_amount}` → `Me`: тот же `Billing::checkout`, но `sessionId` необязателен (`payments.session_id` допускает NULL,
`payments.kind = 'checkout'`); `RecordPaymentSuccess` без прохождения записывает почту в профиль. Правила суммы, блокировок и
идемпотентности не меняются; все существующие тесты оплаты остаются зелёными, новые повторяют их для пути без прохождения.

**Связь с воронкой.** На экране результата (закрытом и полном) — блок «Что дальше: задача дня» со ссылкой в `/me`. Тексты закрытого
экрана и главной перестраиваются: подписка = отчёт **и** ежедневные тренировки, тесты, лига (формулировки — по §1).

**Тесты (сначала):** модульные — `Rating`, `Streak` (таблицы §5.6–5.7), состав тренировки для заданных рейтингов и дня, чередование
категорий задачи дня за 21 день, детерминизм по seed; интеграционные — старт с ответом, одна попытка в день (гонка двух запросов),
без подписки тренировка → 402 `Доступно по подписке`, рейтинг и серия после завершения, в ответах нет `correct`/`explain` до ответа;
e2e — задача дня → оплата из кабинета → тренировка → рейтинг вырос/упал, серия = 1.

### 6.2 Telegram-бот (фаза S2)

**Что видит человек.** На сайте — кнопка «Задача дня в Telegram». Нажал → открылся бот → «Запустить» → готово: бот раз в день в
выбранный час присылает задачу с кнопками-ответами. Ответил прямо в чате — увидел пояснение, процент решивших и серию. Кнопка под
сообщением открывает сайт уже вошедшим. Можно начать и с бота: найти его в Telegram, нажать «Запустить» — профиль создастся сам.

| Часть | Решение |
|---|---|
| Настройка | `app/config.php`: `'telegram' => ['bot_token', 'bot_username', 'webhook_secret']`. Разовый скрипт `app/cron/telegram-setup.php` (только CLI): `setWebhook` (адрес, `secret_token`, `allowed_updates: message, callback_query, my_chat_member`) и `setMyCommands`. Владелец: создать бота у @BotFather, выполнить `/setdomain` (нужно для кнопки входа) |
| Вебхук | `POST /api/telegram/webhook`, опции маршрута `['origin' => false, 'max_body' => 65536]`. Заголовок `X-Telegram-Bot-Api-Secret-Token` сравнивается `hash_equals` с секретом; не совпал — 404. Повторы: `INSERT IGNORE telegram_updates(update_id)`, строка уже была → 200 без действий. Только личные чаты (`chat.type = private`). Ответ всегда 200 и быстро: ошибка обработки пишется в журнал, а не отдаётся Telegram (иначе он будет повторять) |
| Привязка с сайта | `POST /api/me/telegram/link` → `{url: "https://t.me/<bot>?start=l_<токен>"}`; токен `tg_link` (те же `login_tokens`, 15 минут, одноразовый). Бот получает `/start l_<токен>` и связывает `from.id` с профилем. Аккаунт Telegram ↔ один профиль; повторная привязка к другому профилю переносит связь |
| Старт с бота | `/start` без токена: связь есть → приветствие и задача дня; нет → новый профиль (`Uuid::v4`, `profiles`), связь, приветствие |
| Команды | `/today` — задача дня ещё раз; `/time` — выбор часа (кнопки 7…23 по Москве); `/stop` — выключить напоминания; `/help` |
| Задача в чате | Текст задания + кнопки вариантов, `callback_data = "d:<день>:<номер варианта>"`. Обработчик: профиль по `from.id` → день в кнопке сегодняшний? → `RunService`: создать `daily` и ответить (тот же код, что у сайта). Сообщение редактируется: верно или нет, пояснение, процент, серия, кнопка «Тренировка: ещё 4 задачи». Повторное нажатие — «Вы уже ответили». Вчерашняя кнопка — «Эта задача закрыта, вот сегодняшняя» |
| Ответ боту | Один метод можно вернуть прямо в теле ответа на вебхук (`{"method": "editMessageText", …}`) — без исходящего запроса; `answerCallbackQuery` — отдельным вызовом с таймаутом 3 секунды, его сбой не важен |
| Вход на сайт из бота | Кнопки-ссылки — типа `login_url` на `https://…/tg?to=<экран>`: Telegram сам дописывает к адресу `id`, `auth_date`, `hash` и другие поля **того, кто нажал**. Страница `/tg` (SPA) отправляет строку запроса в `POST /api/auth/telegram`, сервер проверяет подпись (`hash` = HMAC-SHA256 от отсортированных строк `ключ=значение`, ключ — SHA-256 токена бота), свежесть (`auth_date` не старше 10 минут) и наличие связи → cookie профиля → `{to}`; фронтенд убирает параметры из адреса (`history.replaceState`). Пересланное сообщение не даёт чужой доступ: подпись выдаётся нажавшему, а не владельцу. Имя, ник и фото из параметров не сохраняем |
| Исходящие вызовы | `Telegram\BotApi::call(method, params)` поверх интерфейса `HttpClient` (`CurlHttpClient`: соединение 3 с, всего 8 с; в тестах — подделка). 403 «бот заблокирован» → `blocked_at`; 429 → `Retry(retry_after)`. В журнал — метод и код ответа, **никогда** адрес с токеном |
| Напоминания | Задача `reminders`: профили с привязкой, включёнными напоминаниями и `remind_minute_utc` в интервале (прошлый запуск, текущий], не ответившие сегодня; пачка 500; `Notifier` с ключом `daily:<profile>:<день>`. Час по умолчанию — час, в который человек подключил бота. Изменить: `/time` или `POST /api/me/reminder {enabled, minute_utc}` |
| Не надоедать | `ReminderPolicy::shouldSend(lastActiveDay, linkedDay, today)` (чистая функция): пауза 1–3 дня — каждый день; 4–7 — через день; 8–30 — только по понедельникам; больше 30 — не писать, пока человек не вернётся сам |

**Тесты (сначала):** модульные — разбор обновлений (сообщение, кнопка, блокировка), проверка подписи `login_url` (верная, изменённое
поле, просроченная, чужой токен бота), `ReminderPolicy` по таблице, шаблон `daily_task` для трёх категорий; интеграционные — вебхук без
секрета → 404 и ничего не записано, повтор `update_id` не отвечает дважды, `/start l_<токен>` связывает и гасит токен, повторный токен
не работает, ответ кнопкой создаёт забег и серию, кнопка вчерашнего дня не засчитывается, чужой `from.id` не трогает чужой профиль,
заблокировавший бота больше не получает сообщений; задача `reminders` на `FrozenClock` — границы интервала, переход через полночь UTC.

### 6.3 Дуэли (фаза S3)

**Что видит человек.** «Вызвать друга» → сам решает 5 задач → получает ссылку и текст «4 из 5 за 2:10. Сможешь лучше?». Друг
открывает ссылку (регистрации нет), решает **те же** задачи, видит таблицу: кто сколько и за какое время. Автору приходит
сообщение «Ваш вызов принят: 3 из 5 — вы впереди». У друга под таблицей — «Узнать свой IQ» и «Вызвать в ответ».

- Активность `duel5`: `StepActivity`, `Access::Free`, «слепая» (верно/неверно и разбор — только после своего завершения), `ttlSeconds` 900.
  Состав одинаков для всех участников: `Rng(duels.seed)` и схема `[pattern 2, num 3, logic 3, verbal 3, pattern 4]`.
  Очки — число верных; при равенстве выше тот, у кого меньше серверная длительность.
- `POST /api/duels` → 201 `{code, url, run}`: дуэль (код — 8 символов Crockford base32 из 40 случайных бит, срок 7 дней) и забег автора.
  Лимит на профиль: 1 в сутки без подписки, 20 с подпиской (`Feature::DuelsUnlimited`; `hit('duel_new', 'p:' . id, n, 86400)`).
- Принять вызов — обычный старт забега: `POST /api/runs {activity: "duel5", scope: "duel:<код>"}`; движок проверяет, что дуэль
  существует, не истекла и участников меньше 50. Одна попытка на профиль — уникальный ключ `(profile_id, scope)`.
- `GET /api/duels/{code}` → `{code, expires_at, expired, players, mine: {run_id, status} | null, table?: [{nick, score, duration_ms,
  me, owner}]}` — таблица (до 20 строк и своя) отдаётся только после своего завершения; до этого чужие результаты скрыты.
- Страница `/d/{код}`: `PageMeta` — заголовок «Вызов: 5 задач на логику», картинка `GET /api/duels/{code}.png` («4 из 5 за 2:10. Ваш ход»;
  рисует `Share\DuelCard`; общий с `ShareCard` каркас — фон, небо, знак, адрес — выносится в `Share\CardFrame`). Кэш файлом
  `app/var/share/duel-<код>.png`. Неизвестный или истёкший код — та же страница со статусом 404, как у `/s/{id}`.
- Уведомление `duel_answered` автору — слушатель завершения забега (вид `event`, не больше пяти в день).
- Имена — только `Nickname`. Призов нет, поэтому обход правил (решить вторым профилем) никому ничего не даёт.

**Тесты (сначала):** два профиля получают одинаковые задания; до завершения нет ни разбора, ни чужих результатов; вторая попытка того
же профиля возвращает первую; 51-й участник → 409 `В этой дуэли уже нет мест`; истёкшая → 410; лимит создания; порядок таблицы при
равных очках; e2e в двух контекстах браузера.

### 6.4 Задача недели и лига (фаза S4)

**Что видит человек.** Вкладка «Лига»: с понедельника — новая задача недели (10 заданий, 12 минут, одна попытка). После попытки —
«вы 57-й из 812», первые 20 и соседи. В понедельник — итог недели и лига: Искра, Звезда, Гигант, Сверхновая.

- Активность `weekly`: `StepActivity`, `Access::Free`, «слепая», `ttlSeconds` 750 (12 минут + запас), scope `weekly:<ISO-неделя по Москве>`,
  seed `Seeds::for("weekly|<неделя>")`. Схема: pattern 2, 3, 5; num 2, 4, 5; logic 3, 5; verbal 3, 4 — в порядке возрастания сложности.
  Очки — сумма `уровень × 10` за верные (максимум 360); при равенстве — меньшая длительность.
- Слушатель `WeeklyStanding` вставляет строку в `weekly_standings`. Место «сейчас» — один запрос по индексу `ix_weekly_rank`:
  `1 + COUNT(*)` строк недели с бо́льшими очками или теми же очками и меньшим временем.
- `GET /api/weekly` → `{week, ends_at, participants, mine: {run_id, status, score, place} | null, top: [{place, nick, score,
  duration_ms, me}], around: […], last: {week, place, participants, tier} | null}`.
- Задача `weekly_close` (раз в час): у последней закрытой недели есть строки без `place` → одним запросом с `ROW_NUMBER() OVER
  (ORDER BY score DESC, duration_ms, profile_id)` проставить места; лига по доле: первые 10 % — 4 «Сверхновая», до 30 % — 3 «Гигант»,
  до 60 % — 2 «Звезда», остальные — 1 «Искра»; записать `profile_stats.league_tier`; поставить `weekly_result` (ключ `wres:<неделя>:<profile>`).
- Задача `weekly_notices`: понедельник после 09:00 МСК — `weekly_open` привязанным профилям, активным за 30 дней; воскресенье после
  18:00 МСК — `weekly_last_call` тем, кто был активен на неделе, но задачу недели не решал. Оба — вида `reminder`; в реестре диспетчера
  стоят **перед** `reminders`, поэтому в эти дни заменяют обычное напоминание, а не добавляются к нему.
- Подписчику — разбор заданий после попытки (`Feature::WeeklyReview`) и история лиг; без подписки — очки и место.

**Тесты (сначала):** неделя и её границы по Москве (воскресенье 23:59 и понедельник 00:00), одинаковый seed внутри недели и разный
между неделями, очки по схеме, место при равенстве, закрытие недели идемпотентно, границы лиг на 1, 10, 11, 100 участниках.

### 6.5 Новые тесты и «созвездие» (фаза S5)

Шесть тестов дают четыре новых навыка; вместе с четырьмя навыками IQ-теста — восемь звёзд «созвездия».

| Ключ | Тест | Навык | Что измеряет | `score` | Доступ |
|---|---|---|---|---|---|
| `schulte` | Таблицы Шульте | Внимание | Скорость поиска и переключения | среднее время таблицы, мс (меньше — лучше) | бесплатно |
| `stroop` | Тест Струпа | Внимание | Устойчивость к помехе | задержка на несовпадающих, мс (меньше — лучше) | первая попытка |
| `digit_span` | Память на числа | Память | Объём кратковременной и рабочей памяти | прямой + обратный ряд | первая попытка |
| `vis_memory` | Зрительная память | Память | Объём зрительно-пространственной памяти | наибольшее число клеток | первая попытка |
| `coding` | Шифровка | Скорость | Скорость обработки информации | верных замен за 90 секунд | первая попытка |
| `rotation` | Вращение фигур | Пространственное мышление | Мысленный поворот | верных из 12 | первая попытка |

**Общее для всех.** Активности — в `Iq\Play\Activity\*`. «Первая попытка» (`Access::FirstFree`): первый *завершённый* забег активности
у профиля бесплатен, дальше — `Feature::TestsUnlimited`. Стимулы строит сервер из seed; клиент присылает ответы (пошаговые тесты) или
журнал (скоростные), **счёт и правдоподобие проверяет сервер**: структура журнала, возрастающее время, сумма времени не больше серверной
длительности + 2 секунды, нижние пороги реакции. Неправдоподобный результат показывается с пометкой «не засчитан» (`valid = 0`) и не идёт
в нормы и созвездие. Итог: `{score, unit, percentile, norm: {source, n}, valid, metrics}`; история и подробные метрики — подписчику
(`GET /api/tests/{key}` → `{attempts, best, last, history?}`). На клиенте: время — `performance.now()`, события — `pointerdown`,
`touch-action: manipulation`, страница не прокручивается; вкладку свернули во время пробы — проба (или тест) начинается заново;
на десктопе — клавиши. Списывание (подсмотреть в сеть, записать цифры на бумажку) не предотвращаем: приз — только своя звезда.

**1. Таблицы Шульте.** Три таблицы 5×5 подряд, нажимать числа от 1 до 25. `payload = {size: 5, tables: number[25][3]}` (три перестановки из
`Rng`). Журнал — на каждую таблицу список нажатий `[число, мс от показа таблицы]`, включая ошибочные. Сервер: верные нажатия обязаны идти
1…25, время таблицы — момент нажатия «25»; `score` — среднее по трём; метрики — лучшее время, число ошибок. Не засчитан: таблица быстрее 7
секунд или больше 30 ошибок. Клетка ≥ 56 px при ширине 360. Режимы 6×6, 7×7 и чёрно-красная таблица — подписчикам, позже.

**2. Тест Струпа.** Слово (КРАСНЫЙ, СИНИЙ, ЗЕЛЁНЫЙ, ЖЁЛТЫЙ) написано цветом; нажать кнопку с названием **цвета букв**. 6 пробных
и 40 зачётных проб: 20 совпадающих и 20 несовпадающих, не больше трёх одного вида подряд, без одинаковых соседних.
`payload = {trials: [{word, ink}], practice: 6}`; журнал — `[ответ, мс]` на пробу. Сервер: пробы быстрее 150 мс не считаются; точность ниже
80 % → не засчитан («слишком много ошибок»); `score` = медиана времени верных несовпадающих − медиана верных совпадающих. Перед тестом —
экран «Вы различаете эти четыре цвета?» (при нарушении цветового зрения тест пропускается). Цвета на тёмном фоне: `#ff6b6b`, `#60a5fa`,
`#34d399`, `#fbbf24`.

**3. Память на числа** (пошаговый, ввод — строка цифр). Цифры показываются по одной (800 мс + пауза 200 мс), затем ввод с экранной
клавиатуры. Прямой порядок: длина с 3 до 10, по две пробы на длину; хотя бы одна верна — длина + 1, обе неверны — стоп. Затем обратный
порядок: с 2 до 9 по тому же правилу. `score` = наибольшая верная длина прямого + обратного ряда (если на стартовой длине обе пробы
неверны — стартовая длина − 1). Ряды: цифры 1–9, без равных соседей и без трёх подряд идущих по порядку (1-2-3, 7-6-5). Сервер выдаёт
ряды по одному (`next = {phase, digits, show_ms, gap_ms}`) — следующих клиент не знает.

**4. Зрительная память** (пошаговый, ввод — номера клеток). На сетке загораются k клеток на `1200 + 200·k` мс, затем нужно отметить
их по памяти. k от 3 до 14; сетка 4×4 при k ≤ 5, 5×5 при k ≤ 9, иначе 6×6; две пробы на уровень, обе неверны — стоп. Верно — совпали все
клетки без лишних. `score` — наибольшее k с верной пробой (2, если ни одной). Для ввода `value` — до 64 символов.

**5. Шифровка.** Вверху ключ: 9 значков ↔ цифры 1–9. По одному показываются значки, нужно нажать его цифру; 90 секунд.
Значки — пары «форма × заливка» из существующего типа `Fig` (рисует `web/src/Figure.tsx`, новых картинок не нужно).
`payload = {key: Fig[9], stream: number[200], limit_ms: 90000}`; журнал — `[цифра, мс от старта]` по порядку потока. `score` — число верных
с временем ≤ 90 000; метрика — точность. Не засчитан: медиана интервала между ответами меньше 300 мс или точность ниже 50 %.

**6. Вращение фигур** (пошаговый, «слепой», 12 заданий, 4 минуты). Образец — фигура из клеток; среди четырёх вариантов один — тот же
образец, повёрнутый на 90, 180 или 270°, остальные — зеркальные отражения (и, с 7-го задания, фигура с одной переставленной клеткой).
Размер фигуры: 5, 5, 5, 6, 6, 6, 7, 7, 7, 8, 8, 8 клеток. Генератор `Iq\Test\Rotation`: случайное наращивание связной фигуры;
принимается только фигура, у которой все 8 образов (4 поворота и 4 поворота отражения) различны; «переставленная клетка» — связная и не
совпадает с образцом ни при каком повороте и отражении; варианты попарно различны. Новое поле задания `poly: {cells: [x, y][]}`
(и у вариантов) — добавить в типы `docs/api.md`, компонент `web/src/Poly.tsx`, ветка в `QuestionView`. `score` — число верных.
После выпуска теста навык `spatial` добавляется пятым в тренировку (уровень задания = размер − 4, с «переставленной клеткой» + 1).

**Предварительные нормы** (`Norms::REFERENCE`; оценки для взрослых по порядку величин из литературы и с поправкой на сенсорный экран —
до своих данных показываются с подписью «предварительная норма»; до включения фазы сверить с источниками):

| Активность | Преобразование | Среднее | σ | Лучше |
|---|---|---|---|---|
| `schulte` | ln(мс) | ln(34 000) | 0,28 | меньше |
| `stroop` | — | 130 мс | 80 | меньше |
| `digit_span` | — | 11,4 | 2,0 | больше |
| `vis_memory` | — | 7,4 | 1,7 | больше |
| `coding` | — | 46 | 11 | больше |
| `rotation` | — | 7,5 | 2,6 | больше |

**Созвездие** (`web/src/club/Constellation.tsx`, SVG): четыре звезды IQ-навыков — яркость по Φ(θ) рейтинга; четыре новых — по среднему
процентилю последних засчитанных результатов тестов навыка; звезда не горит, пока тест навыка не пройден. Линии соединяют горящие
звёзды. Это отдельный компонент — «звёздную карту» результата (`result/StarMap`) не трогаем. Цвета новых навыков — новые токены
`--c5…--c8` в `styles.css` рядом с `--c1…--c4`.

**Страницы тестов** `/tests` и `/tests/{ключ}`: что измеряет, как проходить, как читать результат, вопросы и ответы, кнопка «Начать».
Заголовки и описания — в `PageMeta` (например, «Таблицы Шульте онлайн — тренировка внимания»); добавить адреса в `sitemap.xml`
(файла в `web/public` сейчас нет — создать вместе с главной). Картинка результата — `Share\TestCard` на общем каркасе.

**Тесты (сначала), для каждого теста:** генерация детерминирована по seed и соблюдает ограничения (1000 seed); в `payload` нет
ничего лишнего для памяти (следующие ряды); счёт по таблице примеров; каждое правило «не засчитан»; журнал с мусором → 422; вторая
попытка без подписки → 402; для `rotation` — ровно один вариант совпадает с образцом поворотом, ни один отвлекающий не совпадает.

### 6.6 Уточнённый IQ (фаза S6)

**Что видит человек.** «Уточнённый IQ: 118 ± 4 (по трём попыткам)». Каждая зачётная попытка сужает погрешность: одна — около ±7, две —
около ±5, три — около ±4. Рядом честно: «повторные попытки обычно дают на несколько пунктов больше — это привыкание к формату».

- `Scoring\RefinedIq::pick(list<попытка>, now): list<попытка>` (чистая функция): законченные попытки профиля от новых к старым;
  берётся самая новая; следующая более старая берётся, только если она закончена не позже чем за **7 дней до начала** уже взятой;
  не больше трёх; не старше 365 дней; длительность не меньше `Calibrator::MIN_SECONDS`. Правило «7 дней» заодно отсекает повтор того же
  набора заданий (токен первого задания живёт сутки).
- `RefinedIq::estimate(попытки, calibrated)`: задания выбранных попыток объединяются в один список (id с приставкой номера попытки:
  `1:q7`), ответы — так же, и считается обычный `Scorer::estimate`. Априорное распределение учитывается один раз — это точное
  объединение, а не усреднение трёх чисел; новой математики нет.
- API: в `Result` — `refined: {iq, margin, percentile, attempts, next_counts_from: iso | null} | null`; то же в `Me.iq`.
  Только подписчикам (`Feature::RefinedIq`).

**Тесты (сначала):** `pick` по таблице (одна попытка; две с разрывом 6 и 8 дней; четыре подходящих → три; старше года; слишком быстрая);
`estimate` одной попытки равен её собственному результату; погрешность трёх попыток меньше, чем одной; порядок попыток не влияет.

### 6.7 Месячный отчёт (фаза S7)

**Что видит человек.** Первого числа — сообщение «Ваш ноябрь готов» и страница: активные дни, решённые задачи, точность, лучшая серия,
как изменился рейтинг каждого навыка, рекорды в тестах, лиги по неделям, главное достижение и на чём сосредоточиться в следующем месяце.

- `Report\ReportBuilder::build(profileId, month): array` → `{month, active_days, solved, accuracy_pct, streak_best, skills: [{key, title,
  start, end, delta}], tests: [{key, title, best, prev_best, percentile}], weekly: [{week, place, participants, tier}], duels: {played, won},
  highlight: {code, text}, focus: {skill, text}}` — из `runs`, `skill_history`, `weekly_standings` по индексам.
- Главное достижение — первое подходящее правило: рост рейтинга навыка ≥ 30 → «Сильнее всего вырос навык …»; серия ≥ 7 дней; новый рекорд
  в тесте; иначе — число активных дней. `focus` — навык с наименьшим рейтингом (тренировка и так даёт ему половину заданий — обещание верное).
- Задача `monthly_reports` (раз в час): за прошлый месяц, профили с действующей подпиской и ≥ 3 активными днями, пачками по 200 с курсором
  в `job_runs.last_result`; `INSERT IGNORE` в `reports`; затем `report_ready` (вид `event`).
- `GET /api/me/reports` → список месяцев; `GET /api/me/reports/{month}` → отчёт; `POST /api/me/reports/{month}/share` → `{url, image}`
  (картинка `GET /api/reports/{share_id}.png`: месяц, активные дни, главный рост; ничего личного). `Feature::Report`.

**Тесты (сначала):** сборка по заранее записанным данным профиля; каждое правило достижения; месяц без активности не создаёт отчёта;
повторный запуск задачи не дублирует ни отчёты, ни сообщения; курсор продолжает с места остановки.

### 6.8 Продление, пауза и честные напоминания (фаза S8)

Сейчас после пробных дней ничего не списывается (§2). Эта фаза делает подписку настоящей — и сразу честной.

**Провайдер.** Интерфейс не трогаем, расширяем:

```php
interface RecurringProvider extends PaymentProvider {
    /** Списание по сохранённому способу оплаты, без участия человека. Повтор с тем же ключом не списывает второй раз. */
    public function chargeSaved(string $paymentMethod, int $amount, string $currency, string $reference, string $idempotencyKey): Charge;
}
```

`Charge` получает необязательное поле `paymentMethod` (токен, который провайдер вернул при первой оплате с согласием на сохранение);
он записывается в `subscriptions.payment_method`. `MockProvider` реализует оба интерфейса. Настоящий провайдер — задача 7.5 из `docs/PLAN.md`.

**Состояния подписки** (`SubscriptionStatus` + `Paused`, `PastDue`; доступ по-прежнему = `current_period_end > now`):

| Было | Событие | Стало |
|---|---|---|
| `active`, период кончился, способ оплаты есть | списание прошло | `active`, период + 30 дней от `max(конец периода, сейчас)`, `renew_attempts = 0`; `receipt` |
| то же | списание не прошло | `past_due`, `renew_attempts + 1`, `next_attempt_at` = через 1, 3, 5 дней; `renewal_failed` |
| `past_due`, три неудачи | — | `canceled`, `cancel_reason = unpaid` |
| `active`, период кончился, способа оплаты нет | — | `canceled`, `cancel_reason = expired` (сегодняшнее поведение, названное явно) |
| `active` | пауза на 14, 30 или 60 дней | `paused`, `resume_at` = конец периода + срок; доступ — до конца оплаченного периода |
| `paused`, наступил `resume_at` или человек нажал «Возобновить» | списание как при продлении | `active` |
| `active`, `paused`, `past_due` | отмена | `canceled`, `cancel_reason = user` |

- Продление (`Billing\Renewal`, задача `renew` каждые 30 минут, пачками): каждое списание — под той же именованной блокировкой профиля,
  что и оплата (`Billing::profileLock`), и теми же тремя шагами: строка `payments` в `pending` (`kind = renewal`, ключ идемпотентности из
  `sha256("iq-renew|<profile>|<конец периода>|<номер попытки>")`) → провайдер вне транзакции → подтверждение. Три шага не копируются:
  общий код выносится из `Billing` (решение о форме — за оркестратором; дублирования быть не должно). `cron/reconcile.php` доводит и
  зависшие продления.
- API кабинета: `POST /api/me/subscription/pause {days}`, `…/resume`, `…/cancel` → `Me`. Старый маршрут отмены у прохождения остаётся.
- Экран отмены: первым стоит «Пауза на 30 дней — ничего не спишем», но «Всё равно отменить» — на том же экране, в одно касание.
  Прятать отмену нельзя: доверие и возвраты дороже.
- Задача `billing_notices`:

| Шаблон | Когда | Ключ |
|---|---|---|
| `precharge` | За 48 часов до первого полного списания после пробного периода — всегда; перед следующими — если человек не заходил 14 дней | `precharge:<подписка>:<дата конца периода>` |
| `receipt` | После каждого успешного списания: сумма, до какого числа, ссылка на управление | `receipt:<платёж>` |
| `renewal_failed` | После каждой неудачной попытки | `rfail:<платёж>` |
| `inactive_paying` | Оплаченный (не пробный) период, 21 день без активности, один раз за период: «Вы платите, но не заходите. Поставить паузу?» | `idle:<подписка>:<дата конца периода>` |

Перед включением флага `renewal` в бою: оферта и согласие на экране оплаты должны описывать автосписание и отмену (задача 7.1–7.2 из
`docs/PLAN.md`); требования закона к автоплатежам проверяет владелец с юристом.

**Тесты (сначала):** каждая строка таблицы состояний; запрещённые переходы — исключение; два одновременных запуска `renew` списывают один
раз (образец — `ConcurrentCheckoutTest`); сбой между списанием и подтверждением доводится сверкой без второго списания; пауза не продлевает
доступ и не даёт второго пробного периода; `precharge` уходит один раз и не уходит отменившим; все существующие тесты `Billing` зелёные.

### 6.9 Семейный доступ (фаза S9)

**Что видит человек.** В профиле — «Семья: пригласите до трёх человек». Ссылка-приглашение → близкий открывает её, видит «вам открыт
доступ по подписке …» и что будет видно владельцу, соглашается — и у него всё открыто. Владелец видит, кто сегодня занимался.

- Одна подписка — владелец и до 3 участников; отдельного тарифа нет.
- `POST /api/me/family/invites` → `{code, url, expires_at}` (владелец с собственной действующей подпиской; занятых мест и неиспользованных
  приглашений вместе меньше 3; код — 10 символов, 7 дней, одноразовый). `POST /api/family/join {code}` (`profile => issue`) → `Me`.
  Ошибки: 410 `Приглашение устарело`, 409 `Мест больше нет`, 409 `У вас уже есть подписка`, 409 `Это ваше приглашение`.
- Гонка за последнее место: вступление — в транзакции под `SELECT … FOR UPDATE` строки подписки владельца, затем счёт участников.
  Не больше 3 вступлений за 30 дней на владельца (против перепродажи мест).
- `GET /api/me/family` → `{role: owner | member | none, members: [{n, nick, label, streak, active_today}], invites: […]}`;
  `POST /api/me/family/members/{n}/label`, `…/remove`, `POST /api/me/family/leave`. `label` — подпись, которую владелец пишет для себя
  («Маша»), видна только ему. Владелец видит серию и «занимался сегодня», но **не** IQ, рейтинги и ответы — это написано на экране согласия.
- `AccessPolicy::entitlementOf()` дополняется: своя подписка или действующая подписка владельца. Вызовы `allows()` по коду не меняются.
  Заодно на `entitlementOf` переводятся отчёт по тесту, сертификат и «поделиться» (`SessionView`, `ResultController`, `ShareController`),
  чтобы участник семьи видел и свой отчёт.

**Тесты (сначала):** участник получает доступ и теряет его вместе с владельцем; два вступления на одно место — проходит одно; повтор кода;
вступление владельца чужой семьи; выход и исключение; лимит вступлений; владелец не получает чужих результатов ни одним эндпоинтом.

### 6.10 Подготовка к тестам работодателей (фаза S10)

**Что видит человек.** Раздел «Подготовка»: числовые, вербальные и логические задания в формате тестов при приёме на работу. Режим
«Практика» — без таймера, с разбором; режим «Экзамен» — 12 вопросов за 12 минут, в конце — процент, разбивка по типам и время на вопрос.

- Числовые: `Iq\Test\NumericTable::build(Rng, уровень)` — таблица (3–5 строк × 3–4 столбца: выручка по регионам и кварталам и т. п.) и
  вопрос одного из видов: рост в процентах, доля, разница сумм, среднее, у кого наибольший прирост. Пять числовых вариантов; неверные —
  типичные ошибки (не та база процента, процентные пункты вместо процентов, соседняя строка). Новое поле задания
  `table: {caption, head: string[], rows: string[][]}`.
- Вербальные: банк `Iq\Test\Passages\PackNN::ITEMS` — текст на 60–130 слов и три утверждения с ответом «Верно / Неверно / Недостаточно
  информации» и пояснением. Тексты нейтральные, выдуманные (без реальных компаний и людей).
- Логические: существующие матрицы уровней 4–5 и ряды со стрелками.
- Активности: `prep_numeric`, `prep_verbal` (пошаговые, с разбором), `prep_exam` («слепой», `ttlSeconds` 750: 5 числовых, 4 вербальных,
  3 матрицы). Рейтинг навыков не меняют. `Access::FirstFree`, далее `Feature::Prep`.
- Страница `/prep` для поиска: «Подготовка к тестам при приёме на работу». Форматы описываем словами; чужие товарные знаки в
  названиях и заголовках не используем и результатов «как у настоящего теста» не обещаем.

**Тесты (сначала):** для `NumericTable` верный ответ пересчитывается в тесте независимо из таблицы (1000 seed), варианты различны, верный
один; проверка структуры банка текстов (длина, три утверждения, допустимые ответы, нет повторов); экзамен: состав, таймер, итог.

---

## 7. Новые эндпоинты (сводка; точный контракт — в `docs/api.md` перед кодом фазы)

Общее: формат ошибок прежний (`{"detail": "…"}`). Нужен профиль, а cookie нет → 401 `Войдите, чтобы продолжить`. Нужна подписка → 402
`Доступно по подписке`. Функция выключена флагом → 404. Чужой или несуществующий объект → 404 одинаковым текстом. Все POST — с нашим
`Origin` (кроме вебхука). Лимиты частоты — по профилю (`p:<id>`), а не по адресу, везде, где профиль есть: общий адрес мобильного
оператора не должен упираться в 429 (как решено в `docs/api.md`).

| Эндпоинт | Фаза | Кто | Примечание |
|---|---|---|---|
| `POST /api/auth/email`, `/api/auth/consume`, `/api/auth/logout` | S0 | любой | §5.1; лимиты на адрес и на почту |
| `GET /api/me` | S0 | любой | без cookie — `profile: null` |
| `POST /api/me/delete` | S0 | профиль | лимит 3 в сутки |
| `POST /api/runs`, `GET /api/runs/{id}`, `POST …/answer`, `POST …/finish` | S0 | профиль (старт выдаёт) | §5.4 |
| `GET /api/daily` | S1 | любой | `Cache-Control: public, max-age=60` |
| `POST /api/me/checkout` | S1 | профиль | §6.1 |
| `POST /api/telegram/webhook` | S2 | Telegram (секрет) | без `Origin`, тело до 64 КБ |
| `POST /api/auth/telegram` | S2 | любой | подпись `login_url` |
| `POST /api/me/telegram/link`, `…/unlink`, `POST /api/me/reminder` | S2 | профиль | |
| `POST /api/duels`, `GET /api/duels/{code}`, `GET /api/duels/{code}.png` | S3 | профиль / любой / любой | картинка — публичный кэш, как `/api/share/*.png` |
| `GET /api/weekly` | S4 | любой | |
| `GET /api/tests`, `GET /api/tests/{key}` | S5 | любой / профиль | список тестов и нормы; своя история |
| `GET /api/me/reports`, `GET …/{month}`, `POST …/{month}/share`, `GET /api/reports/{share_id}.png` | S7 | подписчик / любой | |
| `POST /api/me/subscription/pause`, `…/resume`, `…/cancel` | S8 | профиль | |
| `POST /api/me/family/invites`, `GET /api/me/family`, `POST /api/family/join`, `POST /api/me/family/members/{n}/label`, `…/remove`, `POST /api/me/family/leave` | S9 | профиль | |

---

## 8. Безопасность (сводный список; на каждую строку — тест)

| Угроза | Защита |
|---|---|
| Утечка верных ответов | Задание наружу — только через `QuestionFactory::public()`; пояснение и верный вариант — после ответа на шаг, в «слепых» режимах — после завершения; тест перебирает все активности и ищет запрещённые ключи в ответах |
| Подделка результата | Счёт считает сервер из `state` и seed; клиентский «итог» не принимается; порядок шагов строгий; длительность — серверная; правдоподобие журнала; `valid = 0` не идёт в нормы и лиги |
| Чужой забег, дуэль, отчёт, семья | Владение проверяется по профилю из cookie; ответ для чужого и несуществующего одинаков (404) |
| Угон профиля через вход | Токен: 256 бит, в БД — хэш, 30 минут, одноразовый, гасится атомарным `UPDATE`, применяется только POST, в ссылке — во фрагменте. `POST /api/auth/email` всегда 204. Лимиты на адрес и на почту. Cookie профиля не меняется (`__Host-`, `HttpOnly`, подпись) |
| Вход из Telegram | Подпись всех полей ключом от токена бота, `auth_date` ≤ 10 минут, связь должна существовать; пересланная кнопка авторизует нажавшего; параметр `to` — значение из списка (`today`, `me`, `league`, `report`), не адрес |
| Поддельный вебхук | Секрет в заголовке (`hash_equals`), иначе 404; повторы по `update_id`; только личные чаты; предел тела; действие — только над профилем, связанным с `from.id` |
| CSRF | `OriginCheck` на всех POST; исключение — только маршрут с `'origin' => false` и собственной проверкой секрета; тест: исключение не действует ни на один другой маршрут |
| Деньги | Сумма только из `Plan`; блокировка профиля; `pending` до обращения к провайдеру; ключ идемпотентности на попытку; конечный автомат статусов; продление и оплата не идут одновременно; пауза не даёт бесплатных дней |
| Перебор и засорение | Лимиты: вход, старт забегов, создание дуэлей, вступления в семью, удаление данных; потолки: 50 участников дуэли, 3 участника семьи; публичная задача дня не создаёт строк до ответа |
| Секреты | Токен бота, пароль почты, секрет вебхука — только в `app/config.php`; `Config` падает при загрузке, если флаг включён, а ключей нет; секреты не пишутся в журнал (адрес Bot API содержит токен — в журнал идёт только имя метода) |
| Личные данные | IP по-прежнему не хранится. Новые данные — почта и id Telegram: политика конфиденциальности обновляется до включения фаз S0 и S2; имя, ник и фото из Telegram не сохраняются; в публичных таблицах — только `Nickname`; владелец семьи видит лишь активность; `payload` отправленных сообщений затирается; есть «удалить мои данные» |
| Внедрение кода и разметки | Только подготовленные запросы; React экранирует; HTML писем собирается с экранированием; сообщения Telegram — простым текстом без `parse_mode`; сторонних скриптов нет, CSP не ослабляется |
| Дорогие запросы | Генераторы с ограниченным числом попыток; картинки кэшируются файлами; исходящие вызовы — только с таймаутами и вне транзакций |

---

## 9. Скорость, стабильность, масштаб

- **Скорость.** `GET /api/me`, ответ на шаг и старт забега — не больше 6 запросов к БД, все по индексам из §4 (для главных запросов —
  `EXPLAIN` при ревью). Никаких запросов в цикле. Стартовый JS ≤ 90 КБ gzip, новый чанк ≤ 25 КБ gzip (проверка в `prod.spec.ts`).
  Кабинет рисуется сразу каркасом, данные — одним запросом.
- **Лимит хостинга — 30 соединений.** Долгих запросов нет: вебхук отвечает сразу, рассылки и продления — только в диспетчере, у него
  общий бюджет 50 секунд и работа пачками. Исходящие вызовы из веб-запросов: один `answerCallbackQuery` (3 с) и одна попытка письма
  со ссылкой входа (5 с).
- **Стабильность.** Каждая фаза включается флагом после загрузки. Миграции только вперёд и совместимы со старым кодом; порядок
  загрузки — сначала `app/`, потом `public_html/`. Каждая задача диспетчера безопасна при повторном запуске (ключи `dedupe_key`,
  `INSERT IGNORE`, проверки состояния) и продолжает с места остановки. Сбой одной задачи не останавливает остальные. Страница
  «Клуб» в админке показывает последние запуски (`job_runs`), очередь и ошибки `outbox`.
- **Масштаб.** PHP без состояния, всё в MySQL — переезд на VDS без правок кода. Пропускная способность рассылки: 600 сообщений за
  запуск → 7 200 в час при запуске раз в 5 минут; нужно больше — запуск каждую минуту. `runs` растёт быстрее всех: срок `state` —
  константа, позже — разбиение по месяцам. Места в лиге — индексный запрос до сотен тысяч участников в неделю.

---

## 10. Тестирование (TDD)

| Уровень | Что | Где |
|---|---|---|
| Модульные | Чистые функции: `Rating`, `Streak`, `ReminderPolicy`, `RefinedIq::pick`, `Seeds`, `Nickname`, каждая активность (`start`/`answer`/`finish` без БД), шаблоны сообщений, проверка подписи Telegram, генераторы (`Rotation`, `NumericTable`) | `tests/Unit/<Модуль>` |
| Свойства | Генераторы на 1000 seed: детерминизм, один верный вариант, различные варианты, ограничения формы | там же |
| «Золотые» | `Generator::build` до и после выноса фабрики — одинаковые хэши | `tests/fixtures/generator_golden.json` |
| Интеграционные | Все эндпоинты через `TestApp::call`, транзакции, уникальные ключи, задачи диспетчера на `FrozenClock`, очередь сообщений с `ArrayMailer` и поддельным `HttpClient` (сети в тестах нет) | `tests/Integration/<Модуль>` |
| Гонки | Два процесса: старт одного `scope`, последнее место в семье и в дуэли, два запуска `renew`, двойной `finish` — по образцу `tests/Integration/Billing/ConcurrentCheckoutTest.php` и `checkout_worker.php` | там же |
| Безопасность | Строки таблицы §8 | там же |
| E2E | `web/e2e/club.spec.ts` (S1), `telegram` — нет (бот проверяется интеграционно), `duel.spec.ts` (два контекста), `tests.spec.ts` (каждый тест — короткий сценарий с подменой таймеров), `auth.spec.ts` (ссылка входа читается из `outbox` скриптом `tools/e2e-outbox.php`), `prod.spec.ts` — бюджеты | `web/e2e` |
| Статика | PHPStan max без подавлений, TypeScript strict | — |

Команды (из корня; своя база на задачу): `IQ_DB_NAME=iq_test_<задача> tools/vendor/bin/phpunit -c tools/phpunit.xml`,
`tools/vendor/bin/phpstan analyse -c tools/phpstan.neon --memory-limit=1G`, `npm --prefix web run build`,
`npx playwright test` в `web/` (свои `E2E_DB`, `E2E_API_PORT`, `E2E_WEB_PORT`; в Git Bash перед этим `export PATH="/d/php:$PATH"`).
Локальный MySQL запускается вручную (`D:\tools\mysql8\bin\mysqld.exe --defaults-file=D:/tools/mysql8/my.ini`).

**Задача готова, когда:** тесты написаны первыми и зелёные (весь набор, не только свои); PHPStan чист; сборка фронтенда проходит;
e2e не сломаны; контракт и документация обновлены; в git нет секретов.

---

## 11. Фазы и задачи

### 11.0 Выпуск фазы (чек-лист)

1. Полный PHPUnit, PHPStan, `npm --prefix web run build`, e2e, `prod.spec.ts`.
2. `docs/api.md`, `docs/analytics.md`, `docs/DEPLOY.md` соответствуют коду.
3. Коммит (сообщение по-английски) и **сразу push** на GitHub.
4. Владельцу — список для ручной загрузки, обычными файлами: сначала изменённое в `app/` (`src/`, `services/`, `routes/`, `cron/`,
   `migrations/`, при изменениях — `middleware.php`, `bootstrap.php`, `vendor/`, `views/app.html`), затем `public_html/` (`assets/`
   целиком поверх старой, изменённая статика). Никогда — `app/config.php`, `app/var/`, `app/data/geo/`.
5. Владельцу — его действия по фазе (ключи конфига, строка cron, бот, почта) отдельным списком.
6. После загрузки: `/api/health`, затем включить флаг фазы, затем проверка живого сайта без создания тестовых данных.

### Фаза S0. Фундамент (без него не работает ничего)

| # | Задача | Модель |
|---|---|---|
| S0.1 | Контракт: раздел «Клуб» в `docs/api.md` — типы `Me`, `Run`, `StepResult`, общие ошибки, эндпоинты S0–S1 | 🔴 |
| S0.2 | Миграции 007 и 008: красный тест схемы (🔴) → файлы SQL по §4 (🟢 H-01) | 🔴 + 🟢 |
| S0.3 | `Config`: `features`, разделы `mail` и `telegram`, проверка при загрузке; `config.example.php`; `Infra\Features` | 🟡 |
| S0.4 | `OriginCheck`: опция маршрута `'origin' => false` (тест: без опции всё как раньше) | 🔴 |
| S0.5 | `Profile`: `ProfileRepository`, `ProfileStatsRepository` (🟢 H-02), `Nickname` (🟢 H-03) | 🟢 |
| S0.6 | `Feature`, `Entitlement`, `AccessPolicy::entitlementOf / allows` | 🔴 |
| S0.7 | «Золотой» тест генератора со старого кода (🟢 H-16) → `QuestionFactory`, `Generator` на фабрике (🔴) | 🟢 + 🔴 |
| S0.8 | Движок: `Seeds`, `Run`, `RunRepository` (🟢 H-02), `Activity`, `StepActivity`, `Activities`, `RunListener`, `RunService`, `RunController`, маршруты; тестовая активность-заглушка для интеграционных тестов | 🔴 |
| S0.9 | Диспетчер: `Job`, `Deadline`, `Scheduler`, `cron/tick.php` | 🟡 |
| S0.10 | Уведомления: `Outbox`, `Notifier`, `OutboxSender`, `Channel`, `EmailChannel`, `Mailer`, `SmtpMailer` (PHPMailer), `ArrayMailer`; шаблон `login_link` (🟢 H-06) | 🔴 + 🟢 |
| S0.11 | Вход: `LoginTokens`, `/api/auth/email`, `/consume`, `/logout`, `/api/me/delete` | 🔴 |
| S0.12 | `GET /api/me` (🔴); каркас кабинета: `routes.ts`, `club/api.ts`, `Me.tsx`, `Login.tsx`, форма «Сохранить прогресс» (🟡); мелкие компоненты (🟢 H-14) | 🔴 + 🟡 + 🟢 |
| S0.13 | `Cleanup`: сроки хранения новых таблиц по красным тестам (🟢 H-15) | 🟢 |
| S0.14 | Аналитика: новые экраны и события (🟢 H-11); `PageMeta` для новых путей (🟢 H-18); `docs/DEPLOY.md` (🟢 H-12) | 🟢 |

Порядок: S0.1 → S0.2–S0.7 (параллельно) → S0.8–S0.10 (параллельно) → S0.11 → S0.12–S0.14.
Владелец: почтовый ящик для отправки и записи SPF, DKIM, DMARC у домена; ключи `features`, `mail` в `app/config.php`; строка cron
для `tick.php`; загрузить `app/vendor/` (добавился PHPMailer); обновить политику конфиденциальности (почта). Флаги: `club`, `email`.

### Фаза S1. Задача дня, тренировка, рейтинг, серия

| # | Задача | Модель |
|---|---|---|
| S1.1 | `Skills\Rating` по §5.6; тесты из таблицы примеров (🟢 H-13) | 🔴 + 🟢 |
| S1.2 | `SkillRepository` (`profile_skills`, `skill_history`) (🟢 H-02) | 🟢 |
| S1.3 | `Skills\Streak` по таблице §5.7 с тестами (🟢 H-04) | 🟢 |
| S1.4 | `Daily`, `GET /api/daily`, старт с ответом; `Training`; слушатели `UpdateSkills`, `UpdateStreak`, `DailyStats`, `RememberRecent` | 🔴 |
| S1.5 | Экраны: `Today`, `StepPlayer`, `Play`, `/today`, карточки рейтинга и серии (мелкие компоненты — 🟢 H-14) | 🟡 + 🟢 |
| S1.6 | Тексты главной и закрытого результата под новое обещание, блок «Что дальше» (спецификация — 🔴, правка текстов — 🟢 H-17) | 🔴 + 🟢 |
| S1.7 | Вербальные пакеты: проверяющий тест `VerbalPackTest` (🟡) → 4 пакета по 60 заданий, по 12 на уровень (🟢 H-07) → выборочная проверка (🔴) | 🟡 + 🟢 + 🔴 |
| S1.8 | Оплата из кабинета: `payments.session_id` NULL, `Billing::checkout` без прохождения, `POST /api/me/checkout`, экран оплаты | 🔴 |
| S1.9 | `web/e2e/club.spec.ts` (пишется до S1.5) | 🟡 |
| S1.10 | Ещё 12 логических шаблонов в `Bank` с тестами свойств — после выпуска фазы, не блокирует | 🟡 |

Флаг `club` включается для посетителей в конце этой фазы.

### Фаза S2. Telegram-бот

| # | Задача | Модель |
|---|---|---|
| S2.1 | Контракт в `docs/api.md`; миграция 009 (🟢 H-01) | 🔴 + 🟢 |
| S2.2 | `HttpClient`, `CurlHttpClient`, `Telegram\BotApi`, `TelegramChannel` | 🔴 |
| S2.3 | Вебхук: секрет, повторы, разбор, команды, привязка, ответ кнопкой на задачу дня | 🔴 |
| S2.4 | `Telegram\LoginUrl` (проверка подписи), `POST /api/auth/telegram`, страница `/tg` | 🔴 |
| S2.5 | `ReminderPolicy` по таблице (🟢 H-05); задача `reminders` (🟡); шаблон `daily_task` (🟢 H-06) | 🟢 + 🟡 |
| S2.6 | Экраны: карточка «Задача дня в Telegram» после результата и в кабинете, выбор часа | 🟡 |
| S2.7 | `cron/telegram-setup.php`; раздел в `docs/DEPLOY.md` (🟢 H-12) | 🟡 + 🟢 |

Владелец: бот у @BotFather, `/setdomain`, ключи `telegram` в конфиге, один запуск `telegram-setup.php`, политика конфиденциальности
(Telegram). Флаг: `telegram`.

### Фаза S11. Админка «Клуб» (сразу после S2 — без цифр остальное делается вслепую)

| # | Задача | Модель |
|---|---|---|
| S11.1 | Сводка `daily_club` (cron `rollup.php`): активные за день, забеги по активностям, новые привязки Telegram, удержание на 1-й, 7-й, 30-й день по когортам, отмены | 🟡 |
| S11.2 | Страница админки: метрики §1, последние запуски задач, очередь и ошибки сообщений, статистика заданий тренировок | 🟡 |

### Фаза S3. Дуэли · Фаза S4. Задача недели и лига

| # | Задача | Модель |
|---|---|---|
| S3.1 | Контракт; миграция 010; `DuelRepository` (🟢 H-01, H-02) | 🔴 + 🟢 |
| S3.2 | `Duel5`, `DuelService` (создание, участие, таблица, лимиты, срок), контроллер | 🔴 |
| S3.3 | `Share\CardFrame` из `ShareCard`, `DuelCard`, мета-теги `/d/{код}` | 🟡 |
| S3.4 | Экраны дуэли; шаблон `duel_answered` (🟢 H-06); `duel.spec.ts` | 🟡 + 🟢 |
| S4.1 | Контракт; миграция 011; `WeeklyStandingsRepository` без расчёта мест (🟢 H-01, H-02) | 🔴 + 🟢 |
| S4.2 | `Weekly`, место «сейчас», задача `weekly_close`, лиги; тесты границ (🟢 H-13) | 🔴 + 🟢 |
| S4.3 | Задача `weekly_notices`; шаблоны `weekly_open`, `weekly_last_call`, `weekly_result` (🟢 H-06) | 🟡 + 🟢 |
| S4.4 | Вкладка «Лига» (таблица и значок лиги — 🟢 H-14) | 🟡 + 🟢 |

Флаги: `duels`, `weekly`. S3 и S4 независимы друг от друга и от S2 (без бота уведомления уходят почтой).

### Фаза S5. Новые тесты и созвездие (каждый тест выпускается отдельно, в этом порядке)

| # | Задача | Модель |
|---|---|---|
| S5.0 | Контракт; общая проверка журналов; `Scoring\Normal`; `Norms` + миграция 012 + задача `norms`; `GET /api/tests*` | 🔴 |
| S5.1 | Шульте: активность и тесты (🟡; таблицы примеров счёта — 🟢 H-13), проигрыватель (🟡) | 🟡 + 🟢 |
| S5.2 | Память на числа: то же | 🟡 + 🟢 |
| S5.3 | Шифровка: то же | 🟡 + 🟢 |
| S5.4 | Зрительная память: то же | 🟡 + 🟢 |
| S5.5 | Струп: то же | 🟡 + 🟢 |
| S5.6 | Вращение фигур: генератор `Rotation` (🔴), `Poly.tsx` и проигрыватель (🟡), навык `spatial` в тренировке (🔴) | 🔴 + 🟡 |
| S5.7 | Вкладка «Тесты», `Constellation`, страницы `/tests/*`, `sitemap.xml`; тексты страниц (🟢 H-09), значки (🟢 H-10), `PageMeta` (🟢 H-18) | 🟡 + 🟢 |
| S5.8 | `Share\TestCard`, «поделиться результатом теста» | 🟡 |

Флаг: `tests`. До включения — сверить предварительные нормы §6.5 с источниками.

### Фазы S6–S10

| # | Задача | Модель |
|---|---|---|
| S6.1 | `RefinedIq::pick` (тесты из таблицы — 🟢 H-13) и `estimate`; поле `refined` в `Result` и `Me` | 🔴 + 🟢 |
| S6.2 | Блок «Уточнённый IQ» на результате и во вкладке «Тесты» | 🟡 |
| S7.1 | Миграция 013, `ReportRepository` (🟢 H-01, H-02); `ReportBuilder`, задача `monthly_reports` | 🟢 + 🔴 |
| S7.2 | Страница отчёта, `Share\ReportCard`; тексты достижений и шаблон `report_ready` (🟢 H-06) | 🟡 + 🟢 |
| S8.1 | Миграция 014; `RecurringProvider`, `Charge::paymentMethod`, `MockProvider`; общий код трёх шагов оплаты | 🔴 |
| S8.2 | `Renewal`, задача `renew`, сверка продлений; состояния `paused`, `past_due` | 🔴 |
| S8.3 | Пауза, возобновление, отмена из кабинета; экран управления подпиской | 🔴 + 🟡 |
| S8.4 | Задача `billing_notices`; шаблоны `precharge`, `receipt`, `renewal_failed`, `inactive_paying` (🟢 H-06) | 🔴 + 🟢 |
| S9.1 | Миграция 015, `FamilyRepository` (🟢 H-01, H-02); `FamilyService`; расширение `entitlementOf`; перевод отчёта, сертификата и «поделиться» на него | 🟢 + 🔴 |
| S9.2 | Экран семьи, страница `/f/{код}`; шаблон `family_joined` (🟢 H-06) | 🟡 + 🟢 |
| S10.1 | `NumericTable` (🔴); поле `table` в заданиях и `QuestionView` (🟡) | 🔴 + 🟡 |
| S10.2 | Банк текстов: проверяющий тест (🟡) → 5 пакетов по 12 текстов (🟢 H-08) → выборочная проверка (🔴) | 🟡 + 🟢 + 🔴 |
| S10.3 | `prep_numeric`, `prep_verbal`, `prep_exam`; раздел «Подготовка», страница `/prep` (тексты — 🟢 H-09) | 🟡 + 🟢 |

Флаги: `renewal` (включать в бою только вместе с настоящим провайдером и обновлённой офертой), `family`, `prep`.

### Что можно делать параллельно

- S0 — фундамент, сначала он. После S1: S2, S3, S4, S5, S6 не пересекаются по файлам и идут параллельно (каждая — в своём worktree,
  со своей тестовой базой и портами); общие файлы (`docs/api.md`, `services/play.php`, `routes.ts`, `styles.css`) правит только оркестратор.
- S8 можно разрабатывать в любой момент после S0 (нужны только уведомления), включается последней из денежных.
- S7 — после S1 (нужна история рейтингов), лучше после S4–S5 (больше содержания в отчёте). S9 — после S0. S10 — после S0.

---

## 12. Задачи для Haiku и правила оркестратора

### 12.1 Что отдаём Haiku, а что нет

**Отдаём** (механика по образцу, результат проверяется командой): файл миграции по готовому DDL; репозиторий по готовому интерфейсу
и красному тесту; чистая функция по полной таблице истинности; тесты-таблицы по готовым примерам; тексты шаблонов и страниц по
заданной форме; партии содержания (вербальные задания, тексты) под автоматическую проверку; значки SVG; маленькие компоненты без
логики по заданным свойствам; регистрация событий аналитики; разделы документации по готовым фактам.

**Не отдаём:** математику рейтинга и оценок; всё про деньги, вход, токены, вебхук, подписи; блокировки и гонки; проектирование схемы
и контрактов; новые генераторы заданий; `RunService`; любые задачи, где критерий готовности нельзя выразить командой.

### 12.2 Порядок работы оркестратора с субагентом

1. **Сначала критерий.** Оркестратор сам пишет красный тест (или проверяющий тест для содержания) и фиксирует интерфейс. Нет команды,
   которая отличает «сделано» от «не сделано», — задача не делегируется.
2. **Не делегировать мелочь.** Если работы меньше ~30 строк или бриф выйдет длиннее результата — сделать самому.
3. **Запуск.** Инструмент `Agent`, `model: "haiku"`, **свежий** агент (не `fork`: он унаследовал бы весь контекст и модель
   оркестратора). Одна задача — один субагент — один результат. Независимые задачи с непересекающимися файлами — одним сообщением
   параллельно, у каждой своя `IQ_DB_NAME`.
4. **Минимальный бриф** — только шаблон из §12.3. Не давать ссылок на этот план, `docs/PLAN.md` и `docs/AGENTS.md` (последний велит
   прочитать ещё 600 строк документации): нужные правила уже в шаблоне, нужные данные вставляются в бриф целиком.
5. **Приёмка — своими руками, отчёту не верить:** `git status --short` (тронуты только разрешённые файлы) → прочитать diff целиком
   (у содержания — не меньше 20 % партии, и всю партию, если в выборке нашлась ошибка) → самому запустить команду проверки, PHPStan,
   для фронтенда — сборку.
6. **Не принято.** Правка до 20 строк — исправить самому. Иначе — новый свежий субагент с тем же брифом и точным описанием ошибки.
   Больше двух заходов не делать: задача переходит оркестратору или модели сильнее.
7. **Субагент «уничтожается» сразу после приёмки.** Он завершён, когда вернул отчёт; продолжать его (`SendMessage`) нельзя —
   продолжение заново оплачивает весь его контекст. В брифе запрещены фоновые процессы и серверы; после приёмки убедиться, что от
   субагента не осталось фоновых задач, а найденные — остановить (`TaskStop`). Не вернулся за 15 минут — остановить и сделать самому.
8. **Коммит — только оркестратор**, после приёмки.
9. **Своя экономия оркестратора:** план читать по §0; файлы — частями; широкий поиск по коду — субагент `Explore`; не перечитывать то,
   что уже есть в контексте.

### 12.3 Шаблон брифа (вставляется целиком, поля в угловых скобках заполняются)

```
ЗАДАЧА <H-NN>: <одно предложение: что должно появиться>.
ФАЙЛЫ. Создать или изменить ТОЛЬКО: <список путей>. Прочитать как образец: <один-два пути>. Больше ничего в проекте не открывать.
ДАНО: <интерфейс / DDL / таблица / примеры / форма данных — вставлено полностью>.
ПРАВИЛА: PHP 8.5, declare(strict_types=1), PSR-12; классы final, где можно — readonly; статусы — enum.
  Время — только Iq\Infra\Clock; БД — только Iq\Infra\Database с параметрами запроса, без склейки значений в SQL.
  Комментарии по-русски и только о том, «зачем». Тексты для людей — по-русски.
  Анализатор должен быть чистым без @phpstan-ignore и без приведений типов «для тишины».
  Перед тестами: export IQ_DB_NAME=iq_test_<h_nn>
ГОТОВО, КОГДА: команда `<команда>` завершается успешно. Тест <путь> уже написан и сейчас красный — менять его нельзя.
ЗАПРЕЩЕНО: git commit и push; запуск серверов и фоновых процессов; правка других файлов; установка пакетов.
НЕЯСНО — остановись и верни вопрос одним абзацем. Ничего не додумывай и проект не исследуй.
ОТЧЁТ (до 10 строк): изменённые файлы; последние строки вывода команды проверки; сомнения.
```

Для задач фронтенда блок «ПРАВИЛА» заменяется на: `React 19 + TypeScript strict, без новых зависимостей; стили — классами из
<файл css>, цвета только через CSS-переменные; компонент без запросов к API и без состояния, кроме указанного; цели касания ≥ 44 px.`
и команда проверки — `npm --prefix web run build`.

### 12.4 Реестр задач для Haiku

| Код | Задача | Что вставить в «ДАНО» | Файлы | Команда проверки |
|---|---|---|---|---|
| H-01 | Файл миграции | Полный SQL из §4 с раскрытыми сокращениями; образцы `001_init.sql`, `006_share.sql` | `app/migrations/0NN_*.sql` | `phpunit --filter SchemaTest` (тест схемы пишет оркестратор) |
| H-02 | Репозиторий | Интерфейс с PHPDoc, DDL таблицы; образец `app/src/Billing/SubscriptionRepository.php` | один класс | `phpunit --filter <Имя>RepositoryTest` + PHPStan по файлу |
| H-03 | `Nickname` | Правило из §5.1, список 64 названий звёзд придумать самому (без дубликатов, одно слово) | `app/src/Profile/Nickname.php`, тест | `phpunit --filter NicknameTest` |
| H-04 | `Streak` | Таблица §5.7 целиком, сигнатуры методов; `MoscowDay` — как образец | `app/src/Skills/Streak.php`, тест | `phpunit --filter StreakTest` |
| H-05 | `ReminderPolicy` | Таблица «Не надоедать» из §6.2, сигнатура | один класс, тест | `phpunit --filter ReminderPolicyTest` |
| H-06 | Шаблон сообщения | Интерфейс `Template`, класс `Message`, форма данных, пример готового шаблона, требования к тону (§1: без обещаний про IQ), пределы длины | один класс в `Notify/Templates`, тест | `phpunit --filter <Имя>TemplateTest` |
| H-07 | Пакет вербальных заданий (60 штук, по 12 на уровень) | Формат элемента и 5 примеров из `Bank::VERBAL`, описание уровней, список уже существующих пар «формулировка — ответ» (чтобы не повторять) | `app/src/Test/Verbal/PackNN.php` | `phpunit --filter VerbalPackTest` |
| H-08 | Пакет текстов (12 штук) | Формат, 2 примера, требования §6.10 | `app/src/Test/Passages/PackNN.php` | `phpunit --filter PassagesPackTest` |
| H-09 | Тексты страниц тестов и «Подготовки» | Тип данных (заголовок, что измеряет, как проходить, как читать, 4 вопроса-ответа), факты о тесте из §6.5, требования к тону | `web/src/club/testInfo.ts` | `npm --prefix web run build` |
| H-10 | Значки | Список (6 тестов, 4 новых навыка), требования: `viewBox 0 0 24 24`, `stroke="currentColor"`, без заливок и текста, до 600 байт | `web/src/club/icons.tsx` | `npm --prefix web run build` |
| H-11 | События аналитики | Точный список имён и свойств; образец — `app/src/Analytics/EventNames.php` | `EventNames.php`, таблица в `docs/analytics.md` | `phpunit --filter EventNamesTest` (отдельного теста реестра сейчас нет — его пишет оркестратор) |
| H-12 | Раздел `docs/DEPLOY.md` | Готовые факты: ключи конфига, строка cron, шаги владельца | `docs/DEPLOY.md` | чтение оркестратором |
| H-13 | Тесты-таблицы | Таблица «вход → ожидаемый результат» (считает оркестратор), сигнатура функции | один файл теста | `phpunit --filter <Имя>Test` (красный до кода или зелёный после — как сказано в брифе) |
| H-14 | Компонент без логики | Свойства (TypeScript-тип), разметка словами, классы CSS, состояния | один `.tsx` (+ блок в `club.css`) | `npm --prefix web run build` |
| H-15 | Сроки хранения в `Cleanup` | Таблица «таблица — условие — срок» из §4; образец — существующий `Cleanup::run` | `app/src/Maintenance/Cleanup.php` | `phpunit --filter CleanupTest` |
| H-16 | «Золотой» файл генератора | Список 50 seed; формат `{seed: sha256(json)}`; вызов `Generator::build` | `tools/golden-generator.php`, `tests/fixtures/generator_golden.json`, тест | `phpunit --filter GeneratorGoldenTest` |
| H-17 | Правка текстов экрана | Таблица «было → стало», пути файлов | указанные `.tsx` | `npm --prefix web run build` |
| H-18 | `PageMeta` для новых путей | Таблица «путь — заголовок — описание — индексировать ли» | `app/src/Page/PageMeta.php`, его тест | `phpunit --filter PageMetaTest` |

**Пример готового брифа (H-04):**

```
ЗАДАЧА H-04: неизменяемый объект «серия дней» с правилами продолжения и показа.
ФАЙЛЫ. Создать ТОЛЬКО: app/src/Skills/Streak.php. Прочитать как образец: app/src/Summary/MoscowDay.php. Больше ничего не открывать.
ДАНО:
  final readonly class Streak { public function __construct(public int $count, public int $best, public ?MoscowDay $lastDay, public ?string $freezeWeek) {}
    public static function empty(): self;
    public function after(MoscowDay $day, bool $canFreeze): self;      // день активности
    public function current(MoscowDay $today, bool $canFreeze): int; } // что показать сегодня
  after():  lastDay = день → без изменений; lastDay = день−1 → count+1;
            lastDay = день−2, canFreeze и freezeWeek ≠ ISO-неделя пропущенного дня → count+1, freezeWeek = эта неделя (формат 2026-W49);
            иначе → count = 1. Всегда: best = max(best, count), lastDay = день.
  current(): lastDay ≥ сегодня−1 → count; lastDay = сегодня−2, canFreeze и freezeWeek ≠ ISO-неделя вчерашнего дня → count; иначе 0.
ПРАВИЛА: <блок из шаблона>
ГОТОВО, КОГДА: `tools/vendor/bin/phpunit -c tools/phpunit.xml --filter StreakTest` зелёный и
  `tools/vendor/bin/phpstan analyse -c tools/phpstan.neon app/src/Skills/Streak.php` без ошибок.
  Тест tests/Unit/Skills/StreakTest.php уже написан и сейчас красный — менять его нельзя.
ЗАПРЕЩЕНО / НЕЯСНО / ОТЧЁТ: <как в шаблоне>
```

---

## 13. Чего сознательно не делаем, риски, решения за владельцем

**Не делаем в этой версии:** Telegram Mini App (нужно ослаблять запрет на встраивание страниц); web push и приложения; слияние двух
профилей; имена и любой текст от пользователей на публичных экранах; призы в лиге; личные часовые пояса для границы дня; отдельный
семейный тариф; дуэли в реальном времени (только «реши те же задачи»); пояснения, которые сочиняются на лету.

| Риск | Что делаем |
|---|---|
| Обещание «развить интеллект» — претензии и недоверие | Формулировки §1; запрещённые фразы проверяет тест шаблонов и текстов |
| Качество заданий, написанных моделью | Проверяющий тест, выборочная вычитка, `training_item_stats`; в IQ-тест новые задания не попадают, пока не накопят статистику |
| Нормы новых тестов взяты «из литературы» | Подпись «предварительная норма»; свои нормы при n ≥ 300; до запуска — сверка с источниками |
| Списывание в тестах и лиге | Призов нет; серверный счёт; `valid`; первая попытка в нормах |
| Telegram станет недоступен | Канал за интерфейсом, почта как запасной канал, второй мессенджер — один класс |
| Ограничения общего хостинга (частота cron, почта в час, диск) | Одна строка cron, пачки с бюджетом времени, темп рассылки и сроки хранения — константы; путь на VDS без правок кода |
| Автосписания без настоящего провайдера и оферты | Флаг `renewal` выключен в бою, пока нет провайдера, согласия на экране оплаты и обновлённых документов |
| Эффект привыкания в уточнённом IQ | Правило 7 дней и прямое предупреждение рядом с числом |
| Рост стартового JS | Только ленивые чанки; бюджет проверяет `prod.spec.ts` |
| Параллельная работа в соседней сессии | Номера миграций — после последнего существующего; свои порты и базы; общие файлы правит только оркестратор |

**Решения, принятые в плане по умолчанию (владелец может изменить до начала соответствующей фазы):**

1. Граница «бесплатно / по подписке» — таблица §1 (в частности: таблицы Шульте бесплатны без лимита, участие в лиге бесплатно).
2. Семейный доступ входит в ту же цену; до трёх участников.
3. День считается по Москве для всех.
4. Не больше одного напоминания в день; после 30 дней молчания бот не пишет.
5. Имена в лиге и дуэлях — только автоматические («Вега-417»).
6. Продление включается только вместе с настоящим платёжным провайдером.

**Действия владельца (сводно):** почтовый ящик и записи домена (S0); политика конфиденциальности — почта и Telegram (S0, S2); строка
cron `tick.php` (S0); бот у @BotFather и `/setdomain` (S2); сверка норм тестов (S5); провайдер, оферта и согласие на автосписание (S8).

