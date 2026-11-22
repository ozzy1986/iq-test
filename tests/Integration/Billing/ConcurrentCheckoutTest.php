<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Billing;

use Iq\Infra\Database;
use Iq\Infra\Uuid;
use Iq\Tests\TestApp;
use PHPUnit\Framework\TestCase;

/**
 * Настоящая гонка: несколько PHP-процессов со своими соединениями одновременно оплачивают
 * первую подписку одного профиля (строки подписки ещё нет — блокировать FOR UPDATE нечего).
 * Деньги должны списаться ровно один раз: считаем вызовы провайдера, а не только строки в БД —
 * откат транзакции после списания вернул бы строки, но не деньги.
 */
final class ConcurrentCheckoutTest extends TestCase
{
    private const int WORKERS = 3;

    public function testParallelFirstPaymentsChargeExactlyOnce(): void
    {
        $app = TestApp::boot();
        $db = $app->get(Database::class);
        $profile = Uuid::v4();
        // Разные прохождения одного профиля: блокировка строки прохождения (её возьмёт контроллер) их не разделяет.
        $sessions = [];
        for ($i = 0; $i < self::WORKERS; $i++) {
            $sessions[] = Fixtures::finishedSession($db, $profile);
        }

        $dir = sys_get_temp_dir() . '/iq-race-' . Uuid::v4();
        mkdir($dir);
        $log = "$dir/charges.log";
        touch($log);
        $startAt = microtime(true) + 2.0;

        $env = getenv();
        $procs = [];
        foreach ($sessions as $i => $session) {
            $cmd = [PHP_BINARY, __DIR__ . '/checkout_worker.php', $session, $profile, Uuid::v4(), $log, sprintf('%.6F', $startAt)];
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
        self::assertSame(1, count(array_filter($outputs, static fn ($o) => is_array($o) && ($o['charged'] ?? null) === true)));
        self::assertSame(self::WORKERS - 1, count(array_filter($outputs, static fn ($o) => is_array($o) && ($o['charged'] ?? null) === false)));
        self::assertSame(
            [['status' => 'succeeded', 'amount' => 2900]],
            $db->all('SELECT status, amount FROM payments WHERE profile_id = ?', [$profile]),
        );
        self::assertSame(1, Fixtures::count($db, 'subscriptions', $profile));
    }

    /**
     * Первые оплаты РАЗНЫХ профилей одновременно. Именованная блокировка у каждого своя и их не разделяет.
     * SELECT … FOR UPDATE несуществующей строки подписки берёт gap-блокировку; у пустой таблицы (или у
     * соседних uuid) промежуток общий, и две вставки после списания упираются друг в друга — deadlock,
     * откат одной транзакции уже после того, как провайдер списал деньги. Должны пройти все.
     */
    public function testParallelFirstPaymentsOfDifferentProfilesDoNotDeadlock(): void
    {
        $app = TestApp::boot();
        $db = $app->get(Database::class);
        $pairs = [];
        for ($i = 0; $i < self::WORKERS; $i++) {
            $profile = Uuid::v4();
            $pairs[] = [Fixtures::finishedSession($db, $profile), $profile];
        }

        $dir = sys_get_temp_dir() . '/iq-race-' . Uuid::v4();
        mkdir($dir);
        $log = "$dir/charges.log";
        touch($log);
        $startAt = microtime(true) + 2.0;

        $procs = [];
        foreach ($pairs as $i => [$session, $profile]) {
            $cmd = [PHP_BINARY, __DIR__ . '/checkout_worker.php', $session, $profile, Uuid::v4(), $log, sprintf('%.6F', $startAt)];
            $proc = proc_open($cmd, [1 => ['file', "$dir/out$i", 'w'], 2 => ['file', "$dir/err$i", 'w']], $pipes, null, getenv());
            self::assertIsResource($proc);
            $procs[$i] = $proc;
        }
        $failures = [];
        foreach ($procs as $i => $proc) {
            if (proc_close($proc) !== 0) {
                $failures[] = "процесс $i: " . file_get_contents("$dir/out$i") . file_get_contents("$dir/err$i");
            }
        }
        $charges = array_values(array_filter(explode("\n", (string) file_get_contents($log))));
        array_map('unlink', glob("$dir/*") ?: []);
        rmdir($dir);

        self::assertSame([], $failures);
        self::assertCount(self::WORKERS, $charges);
        foreach ($pairs as [, $profile]) {
            self::assertSame(1, Fixtures::count($db, 'payments', $profile));
            self::assertSame(1, Fixtures::count($db, 'subscriptions', $profile));
        }
    }
}
