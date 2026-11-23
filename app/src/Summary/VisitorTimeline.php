<?php

declare(strict_types=1);

namespace Iq\Summary;

use Iq\Infra\Database;
use Iq\Infra\Time;

/**
 * Лента одного посетителя для админки: визиты (источник, место, устройство), события, прохождения, платежи.
 * Читает сырые таблицы по индексам посетителя. IP нигде не хранится, поэтому его здесь нет; почты и прочие
 * личные данные клиента не выдаются — для решений о рекламе они не нужны.
 */
final readonly class VisitorTimeline
{
    public const int MAX_VISITS = 100;
    public const int MAX_EVENTS = 400;

    public function __construct(private Database $db)
    {
    }

    /** @return array<string, mixed>|null null — такого посетителя нет */
    public function find(string $visitorId): ?array
    {
        $visitor = $this->db->one('SELECT id, first_seen, last_seen, is_bot FROM visitors WHERE id = ?', [$visitorId]);
        if ($visitor === null) {
            return null;
        }

        $visits = [];
        foreach ($this->db->all(
            'SELECT id, started_at, last_at, landing_path, referrer_host, utm_source, utm_medium, utm_campaign, utm_content, utm_term,
                    country, city, device, os, browser, screen_w, events
             FROM visits WHERE visitor_id = ? ORDER BY started_at DESC, id DESC LIMIT ' . self::MAX_VISITS,
            [$visitorId],
        ) as $v) {
            $visits[] = [
                'id' => Row::int($v, 'id'),
                'started_at' => self::iso(Row::str($v, 'started_at')),
                'last_at' => self::iso(Row::str($v, 'last_at')),
                'source' => FunnelRollup::sourceOf(Row::strOrNull($v, 'utm_source'), Row::strOrNull($v, 'referrer_host')),
                'referrer_host' => Row::strOrNull($v, 'referrer_host'),
                'utm' => [
                    'source' => Row::strOrNull($v, 'utm_source'),
                    'medium' => Row::strOrNull($v, 'utm_medium'),
                    'campaign' => Row::strOrNull($v, 'utm_campaign'),
                    'content' => Row::strOrNull($v, 'utm_content'),
                    'term' => Row::strOrNull($v, 'utm_term'),
                ],
                'landing_path' => Row::str($v, 'landing_path'),
                'country' => Row::strOrNull($v, 'country'),
                'city' => Row::strOrNull($v, 'city'),
                'device' => Row::str($v, 'device'),
                'os' => Row::str($v, 'os'),
                'browser' => Row::str($v, 'browser'),
                'screen_w' => Row::intOrNull($v, 'screen_w'),
                'events' => Row::int($v, 'events'),
            ];
        }

        // Последние события; в ленте они идут по возрастанию времени.
        $events = [];
        foreach ($this->db->all(
            'SELECT at, visit_id, name, props FROM analytics_events WHERE visitor_id = ? ORDER BY at DESC, id DESC LIMIT ' . self::MAX_EVENTS,
            [$visitorId],
        ) as $e) {
            $props = Row::strOrNull($e, 'props');
            $events[] = [
                'at' => self::iso(Row::str($e, 'at')),
                'visit_id' => Row::int($e, 'visit_id'),
                'name' => Row::str($e, 'name'),
                'props' => $props === null ? null : json_decode($props, true),
            ];
        }

        $sessions = [];
        foreach ($this->db->all(
            'SELECT id, created_at, finished_at, status, JSON_LENGTH(answers) AS answered, iq, correct
             FROM test_sessions WHERE visitor_id = ? ORDER BY created_at DESC',
            [$visitorId],
        ) as $s) {
            $sessions[] = [
                'id' => Row::str($s, 'id'),
                'created_at' => self::iso(Row::str($s, 'created_at')),
                'finished_at' => Row::strOrNull($s, 'finished_at') === null ? null : self::iso(Row::str($s, 'finished_at')),
                'status' => Row::str($s, 'status'),
                'answered' => Row::int($s, 'answered'),
                'iq' => Row::intOrNull($s, 'iq'),
                'correct' => Row::intOrNull($s, 'correct'),
            ];
        }

        $payments = [];
        foreach ($this->db->all(
            'SELECT p.id, p.session_id, p.created_at, p.amount, p.currency, p.status
             FROM payments p JOIN test_sessions s ON s.id = p.session_id WHERE s.visitor_id = ? ORDER BY p.created_at DESC',
            [$visitorId],
        ) as $p) {
            $payments[] = [
                'id' => Row::int($p, 'id'),
                'session_id' => Row::str($p, 'session_id'),
                'created_at' => self::iso(Row::str($p, 'created_at')),
                'amount_kopecks' => Row::int($p, 'amount'),
                'currency' => Row::str($p, 'currency'),
                'status' => Row::str($p, 'status'),
            ];
        }

        $experiments = [];
        foreach ($this->db->all('SELECT experiment, variant FROM experiment_assignments WHERE visitor_id = ? ORDER BY experiment', [$visitorId]) as $a) {
            $experiments[] = ['experiment' => Row::str($a, 'experiment'), 'variant' => Row::str($a, 'variant')];
        }

        return [
            'id' => Row::str($visitor, 'id'),
            'first_seen' => self::iso(Row::str($visitor, 'first_seen')),
            'last_seen' => self::iso(Row::str($visitor, 'last_seen')),
            'is_bot' => Row::int($visitor, 'is_bot') === 1,
            'experiments' => $experiments,
            'visits' => $visits,
            'events' => array_reverse($events),
            'sessions' => $sessions,
            'payments' => $payments,
        ];
    }

    private static function iso(string $db): string
    {
        return Time::toIso(Time::fromDb($db));
    }
}
