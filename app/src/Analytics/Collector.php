<?php

declare(strict_types=1);

namespace Iq\Analytics;

use DateTimeImmutable;
use Iq\Infra\Clock;
use Iq\Infra\Database;
use Iq\Infra\Time;

/**
 * Запись пачки событий: визит, события, посетитель. Число запросов ограничено и не зависит от размера пачки:
 * последний визит (1) → новый визит или продление старого (1) → все события одним INSERT (1) → посетитель (1).
 * Хостинг даёт 30 одновременных соединений на домен — каждый лишний круг до БД держит соединение дольше.
 */
final readonly class Collector
{
    /** Пауза дольше — новый визит. */
    public const int VISIT_TIMEOUT_SEC = 30 * 60;

    public function __construct(
        private Database $db,
        private Clock $clock,
        private GeoLocator $geo,
    ) {
    }

    /**
     * @param string $ip   только для гео нового визита; не сохраняется
     * @param ?string $ua  только для разбора на устройство/ОС/браузер и флаг бота; не сохраняется
     */
    public function record(string $visitorId, Batch $batch, ?string $ua, string $ip): void
    {
        if ($batch->events === []) {
            return;  // все события неизвестны — писать нечего
        }
        $now = $this->clock->now();
        // Время события — по часам сервера: часам браузера верить нельзя, t — только смещение внутри пачки.
        $times = array_map(
            static fn (array $e): DateTimeImmutable => $now->modify('-' . ($batch->maxT - $e['t']) . ' milliseconds'),
            $batch->events,
        );
        $first = min($times);
        $agent = UserAgent::parse($ua);
        $bot = $agent->bot || $batch->webdriver;

        $this->db->transaction(function () use ($visitorId, $batch, $agent, $ip, $now, $times, $first, $bot): void {
            $visitId = $this->currentVisit($visitorId, $batch, $first);
            $count = count($batch->events);
            if ($visitId === null) {
                $visitId = $this->startVisit($visitorId, $batch, $agent, $ip, $first, $now, $count);
            } else {
                $this->db->run(
                    'UPDATE visits SET last_at = GREATEST(last_at, ?), events = events + ? WHERE id = ?',
                    [Time::toDb($now), $count, $visitId],
                );
            }
            $this->insertEvents($visitId, $visitorId, $batch, $times);
            $this->db->run(
                'INSERT INTO visitors (id, first_seen, last_seen, is_bot, first_visit_id) VALUES (?, ?, ?, ?, ?) AS new
                 ON DUPLICATE KEY UPDATE last_seen = GREATEST(visitors.last_seen, new.last_seen),
                     is_bot = GREATEST(visitors.is_bot, new.is_bot),
                     first_visit_id = COALESCE(visitors.first_visit_id, new.first_visit_id)',
                [$visitorId, Time::toDb($first), Time::toDb($now), $bot ? 1 : 0, $visitId],
            );
        });
    }

    /**
     * Визит продолжается, если с его последней активности прошло не больше 30 минут и UTM пачки
     * те же. Пачка без UTM визит не обрывает: после перехода внутри приложения метки из адреса пропадают.
     */
    private function currentVisit(string $visitorId, Batch $batch, DateTimeImmutable $first): ?int
    {
        $row = $this->db->one(
            'SELECT id, last_at, utm_source, utm_medium, utm_campaign, utm_content, utm_term
             FROM visits WHERE visitor_id = ? ORDER BY last_at DESC LIMIT 1',
            [$visitorId],
        );
        if ($row === null || !is_int($row['id']) || !is_string($row['last_at'])) {
            return null;
        }
        if ($first->getTimestamp() - Time::fromDb($row['last_at'])->getTimestamp() > self::VISIT_TIMEOUT_SEC) {
            return null;
        }
        if (array_filter($batch->utm, static fn (?string $v): bool => $v !== null) !== []) {
            foreach ($batch->utm as $key => $value) {
                if (($row["utm_$key"] ?? null) !== $value) {
                    return null;
                }
            }
        }
        return $row['id'];
    }

    private function startVisit(string $visitorId, Batch $batch, UserAgent $agent, string $ip, DateTimeImmutable $first, DateTimeImmutable $now, int $count): int
    {
        $geo = $this->geo->locate($ip);
        $this->db->run(
            'INSERT INTO visits (visitor_id, started_at, last_at, landing_path, referrer_host,
                 utm_source, utm_medium, utm_campaign, utm_content, utm_term,
                 country, city, device, os, browser, screen_w, events)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $visitorId, Time::toDb($first), Time::toDb($now), $batch->path, $batch->referrerHost,
                $batch->utm['source'], $batch->utm['medium'], $batch->utm['campaign'], $batch->utm['content'], $batch->utm['term'],
                self::country($geo?->country), $geo?->city === null ? null : mb_substr($geo->city, 0, 64),
                $agent->device, $agent->os, $agent->browser, $batch->screenWidth, $count,
            ],
        );
        return $this->db->lastInsertId();
    }

    /** @param list<DateTimeImmutable> $times */
    private function insertEvents(int $visitId, string $visitorId, Batch $batch, array $times): void
    {
        $rows = [];
        $params = [];
        foreach ($batch->events as $i => $event) {
            $rows[] = '(?, ?, ?, ?, ?)';
            array_push(
                $params,
                $visitId,
                $visitorId,
                Time::toDb($times[$i]),
                $event['name'],
                $event['props'] === null ? null : json_encode($event['props'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            );
        }
        $this->db->run('INSERT INTO analytics_events (visit_id, visitor_id, at, name, props) VALUES ' . implode(', ', $rows), $params);
    }

    private static function country(?string $code): ?string
    {
        return $code !== null && preg_match('/^[A-Za-z]{2}$/D', $code) === 1 ? strtoupper($code) : null;
    }
}
