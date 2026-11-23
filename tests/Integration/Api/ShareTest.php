<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api;

use Iq\Http\Kernel;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Infra\Config;
use Iq\Share\ShareImages;

/** Ссылка «поделиться», картинка превью и сертификат (docs/api.md). */
final class ShareTest extends ApiTestCase
{
    private const string SHARE_ID = '/^[A-Za-z0-9_-]{16}$/D';

    protected function tearDown(): void
    {
        foreach (glob($this->app->get(Config::class)->path('app/var/share') . '/*.png') ?: [] as $file) {
            @unlink($file);
        }
    }

    /** @return array{string, string} id прохождения и share_id */
    private function sharedSession(): array
    {
        $id = self::idOf($this->paidSession(true));
        $res = $this->send('POST', "/api/sessions/$id/share");
        self::assertSame(200, $res->status);
        $body = $this->decode($res);
        $url = self::strAt($body, 'url');
        $origin = $this->app->get(Config::class)->origin;
        self::assertStringStartsWith("$origin/s/", $url);
        $shareId = substr($url, strlen("$origin/s/"));
        self::assertMatchesRegularExpression(self::SHARE_ID, $shareId);
        self::assertSame("$origin/api/share/$shareId.png", $body['image']);
        return [$id, $shareId];
    }

    public function testShareRequiresASubscription(): void
    {
        $id = self::idOf($this->finishedSession());
        $this->assertError($this->send('POST', "/api/sessions/$id/share"), 402, 'Результат доступен по подписке');
    }

    public function testShareRequiresAFinishedTest(): void
    {
        $id = self::idOf($this->createSession());
        $this->assertError($this->send('POST', "/api/sessions/$id/share"), 409, 'Тест ещё не завершён');
    }

    public function testForeignOrUnknownSessionIs404(): void
    {
        $id = self::idOf($this->paidSession());
        $this->newBrowser();
        self::assertSame(404, $this->send('POST', "/api/sessions/$id/share")->status);
        self::assertSame(404, $this->send('GET', "/api/sessions/$id/certificate")->status);
        self::assertSame(404, $this->send('POST', '/api/sessions/6f1c2b8e-4d3a-4e5f-9a7b-1c2d3e4f5a6b/share')->status);
    }

    public function testShareIsIdempotent(): void
    {
        [$id, $shareId] = $this->sharedSession();
        $again = $this->decode($this->send('POST', "/api/sessions/$id/share"));
        self::assertStringEndsWith("/s/$shareId", self::strAt($again, 'url'));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) AS n FROM test_sessions WHERE share_id IS NOT NULL'));
    }

    public function testImageIsAPublicCachedPngWithoutCookies(): void
    {
        [, $shareId] = $this->sharedSession();
        $this->newBrowser();
        $res = $this->send('GET', "/api/share/$shareId.png");
        self::assertSame(200, $res->status);
        self::assertSame('image/png', self::header($res, 'Content-Type'));
        self::assertSame('public, max-age=86400', self::header($res, 'Cache-Control'));
        self::assertNull(self::header($res, 'Set-Cookie'));
        self::assertStringStartsWith("\x89PNG\r\n\x1a\n", $res->body);
        $size = getimagesizefromstring($res->body);
        self::assertIsArray($size);
        self::assertSame([1200, 630], [$size[0], $size[1]]);
    }

    public function testImageIsCachedOnDiskAndTheFileIsReused(): void
    {
        [, $shareId] = $this->sharedSession();
        $this->newBrowser();
        $first = $this->send('GET', "/api/share/$shareId.png");
        $path = $this->app->get(ShareImages::class)->path($shareId);
        self::assertFileExists($path);
        self::assertSame($first->body, file_get_contents($path));
        self::assertSame([], glob($path . '.*.tmp') ?: [], 'временных файлов не остаётся');

        $sentinel = (string) file_get_contents($path) . 'sentinel';
        file_put_contents($path, $sentinel);
        self::assertSame($sentinel, $this->send('GET', "/api/share/$shareId.png")->body);
    }

    public function testUnknownImageIs404(): void
    {
        $this->newBrowser();
        self::assertSame(404, $this->send('GET', '/api/share/AAAAAAAAAAAAAAAA.png')->status);
        self::assertSame(404, $this->send('GET', '/api/share/short.png')->status);
        self::assertSame(404, $this->send('GET', '/api/share/..%2F..%2Fconfig.png')->status);
    }

    public function testCertificateRequiresSubscriptionAndFinishedTest(): void
    {
        $unfinished = self::idOf($this->createSession());
        $this->assertError($this->send('GET', "/api/sessions/$unfinished/certificate"), 409, 'Тест ещё не завершён');

        $this->newBrowser();
        $finished = self::idOf($this->finishedSession());
        $this->assertError($this->send('GET', "/api/sessions/$finished/certificate"), 402, 'Результат доступен по подписке');
    }

    public function testCertificateIsAPdfAttachment(): void
    {
        $id = self::idOf($this->paidSession());
        $res = $this->send('GET', "/api/sessions/$id/certificate");
        self::assertSame(200, $res->status);
        self::assertSame('application/pdf', self::header($res, 'Content-Type'));
        self::assertSame('attachment; filename="iq-certificate.pdf"', self::header($res, 'Content-Disposition'));
        self::assertSame('no-store', self::header($res, 'Cache-Control'), 'личный документ не кэшируется');
        self::assertStringStartsWith('%PDF-', $res->body);
        self::assertStringEndsWith("%%EOF\n", $res->body);
    }

    public function testCertificateNameIsAcceptedInAnyShapeAndOnlyChangesThePage(): void
    {
        $id = self::idOf($this->paidSession());
        $plain = $this->send('GET', "/api/sessions/$id/certificate");
        $named = $this->certificateResponse($id, 'Иван Петров');
        self::assertTrue(
            $this->certificate($id, 'Иван Петров') !== $this->certificate($id, ''),
            'имя меняет картинку',
        );
        self::assertSame(200, $named->status);
        self::assertSame(200, $plain->status);
        // Мусор в имени: управляющие символы, огромная строка, не-UTF-8 — всё равно PDF, без 500.
        foreach ([str_repeat('Ж', 500), "A\x00B\x1f", "\xff\xfe", '   '] as $name) {
            $res = $this->certificateResponse($id, $name);
            self::assertSame(200, $res->status);
            self::assertStringStartsWith('%PDF-', $res->body);
        }
        // Имя из одних пробелов и управляющих — то же, что без имени.
        self::assertSame($this->certificate($id, ''), $this->certificate($id, " \x00 "));
        self::assertSame($this->certificate($id, str_repeat('Ж', 60)), $this->certificate($id, str_repeat('Ж', 500)));
    }

    private function certificateResponse(string $id, string $name): Response
    {
        $request = new Request('GET', "/api/sessions/$id/certificate", [], '', ['name' => $name], $this->cookies, self::IP);
        return $this->app->get(Kernel::class)->handle($request);
    }

    private function certificate(string $id, string $name): string
    {
        $res = $this->certificateResponse($id, $name);
        self::assertSame(200, $res->status);
        return $res->body;
    }
}
