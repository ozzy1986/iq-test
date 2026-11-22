<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api\Money;

use Iq\Infra\Database;
use Iq\Infra\Uuid;
use Iq\Tests\Integration\Billing\Fixtures;
use Iq\Tests\TestApp;
use PHPUnit\Framework\TestCase;

/**
 * Двойной клик и две вкладки на уровне HTTP: параллельные процессы шлют POST …/checkout
 * для одного профиля (два запроса — на одно прохождение, третий — на другое прохождение того же профиля).
 * Провайдер должен быть вызван ровно один раз, а все запросы — получить доступ.
 */
final class ConcurrentCheckoutEndpointTest extends TestCase
{
    public function testParallelCheckoutRequestsChargeExactlyOnce(): void
    {
        $app = TestApp::boot();
        $db = $app->get(Database::class);
        $profile = Uuid::v4();
        $same = Fixtures::finishedSession($db, $profile);
        $other = Fixtures::finishedSession($db, $profile);
        $targets = [$same, $same, $other];

        $dir = sys_get_temp_dir() . '/iq-race-http-' . Uuid::v4();
        mkdir($dir);
        $log = "$dir/charges.log";
        touch($log);
        $startAt = microtime(true) + 2.0;

        $env = getenv();
        $procs = [];
        foreach ($targets as $i => $session) {
            $cmd = [PHP_BINARY, __DIR__ . '/checkout_request_worker.php', $session, $profile, "198.51.100.$i", $log, sprintf('%.6F', $startAt)];
            $proc = proc_open($cmd, [1 => ['file', "$dir/out$i", 'w'], 2 => ['file', "$dir/err$i", 'w']], $pipes, null, $env);
            self::assertIsResource($proc);
            $procs[$i] = $proc;
        }

        $outputs = [];
        foreach ($procs as $i => $proc) {
            $code = proc_close($proc);
            $out = (string) file_get_contents("$dir/out$i");
            self::assertSame(0, $code, "процесс $i: $out " . file_get_contents("$dir/err$i"));
            $outputs[] = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
        }

        $charges = array_values(array_filter(explode("\n", (string) file_get_contents($log))));
        array_map('unlink', glob("$dir/*") ?: []);
        rmdir($dir);

        self::assertCount(1, $charges, 'провайдер вызван больше одного раза: ' . implode(' | ', $charges));
        self::assertStringStartsWith('2900 ', $charges[0]);
        foreach ($outputs as $i => $out) {
            self::assertSame(['status' => 200, 'access' => true, 'detail' => null], $out, "ответ $i");
        }
        self::assertSame(
            [['status' => 'succeeded', 'amount' => 2900]],
            $db->all('SELECT status, amount FROM payments WHERE profile_id = ?', [$profile]),
        );
        self::assertSame(1, Fixtures::count($db, 'subscriptions', $profile));
        $events = $db->one(
            "SELECT COUNT(*) AS n FROM events WHERE name = 'payment_success' AND session_id IN (?, ?)",
            [$same, $other],
        );
        self::assertSame(1, $events['n'] ?? null);
    }
}
