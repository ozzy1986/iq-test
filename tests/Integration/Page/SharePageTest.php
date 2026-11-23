<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Page;

use Iq\Analytics\VisitorCookie;
use Iq\Experiments\Assigner;
use Iq\Experiments\Registry;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Http\SecurityHeaders;
use Iq\Infra\Clock;
use Iq\Infra\Database;
use Iq\Infra\Logger;
use Iq\Page\PageController;
use Iq\Page\PageMeta;
use Iq\Share\ShareRepository;
use Iq\Test\FirstQuestionToken;
use Iq\Tests\Integration\Api\ApiTestCase;

/** /s/{share_id}: мета-теги превью и блок данных iq-share. */
final class SharePageTest extends ApiTestCase
{
    private const string TEMPLATE = "<!doctype html>\n<html lang=\"ru\"><head><meta charset=\"UTF-8\"><title>IQ</title></head><body><div id=\"root\"></div></body></html>";

    private string $template;

    protected function setUp(): void
    {
        parent::setUp();
        $this->template = (string) tempnam(sys_get_temp_dir(), 'iqtpl');
        file_put_contents($this->template, self::TEMPLATE);
    }

    protected function tearDown(): void
    {
        @unlink($this->template);
    }

    private function page(string $path): Response
    {
        $controller = new PageController(
            $this->template,
            $this->app->get(VisitorCookie::class),
            new Assigner(new Registry(), $this->app->get(Database::class), $this->app->get(Clock::class)),
            $this->app->get(SecurityHeaders::class),
            $this->app->get(Logger::class),
            new PageMeta('https://iq.example'),
            $this->app->get(FirstQuestionToken::class),
            $this->app->get(ShareRepository::class),
        );
        return $controller->handle(new Request('GET', $path, ['user-agent' => 'Mozilla/5.0 Chrome/131.0']));
    }

    private function shareId(): string
    {
        $id = self::idOf($this->paidSession());
        $res = $this->send('POST', "/api/sessions/$id/share");
        self::assertSame(200, $res->status);
        $dbRow = $this->db()->one('SELECT share_id FROM test_sessions WHERE id = ?', [$id]);
        return self::strAt($dbRow ?? [], 'share_id');
    }

    public function testSharedPageHasPreviewMetaAndTheDataBlock(): void
    {
        $shareId = $this->shareId();
        $row = $this->db()->one('SELECT iq, percentile FROM test_sessions WHERE share_id = ?', [$shareId]);
        self::assertNotNull($row);
        $iq = self::intAt($row, 'iq');
        $percentile = self::intAt($row, 'percentile');

        $res = $this->page("/s/$shareId");
        self::assertSame(200, $res->status);
        self::assertStringContainsString("<meta property=\"og:title\" content=\"IQ $iq — результат IQ-теста\">", $res->body);
        self::assertStringContainsString("<title>IQ $iq — результат IQ-теста</title>", $res->body);
        self::assertStringContainsString('<meta property="og:image" content="https://iq.example/api/share/' . $shareId . '.png">', $res->body);
        self::assertStringContainsString("Выше, чем у $percentile% людей", $res->body);
        self::assertStringContainsString('<meta name="robots" content="noindex">', $res->body);
        self::assertSame(1, substr_count($res->body, 'property="og:image"'));

        self::assertSame(1, preg_match('#<script type="application/json" id="iq-share">([^<]*)</script>#', $res->body, $m));
        self::assertSame(
            ['iq' => $iq, 'percentile' => $percentile, 'level' => $iq >= 130 ? 'Очень высокий' : ($iq >= 120 ? 'Высокий' : ($iq >= 110 ? 'Выше среднего' : ($iq >= 90 ? 'Средний' : 'Ниже среднего')))],
            json_decode($m[1], true, flags: JSON_THROW_ON_ERROR),
        );
        self::assertStringNotContainsString('iq-first', $res->body);
        // Ничего лишнего о прохождении и профиле.
        self::assertStringNotContainsString($this->currentProfile(), $res->body);
    }

    public function testUnknownShareIdGivesTheSamePageWith404AndNoBlock(): void
    {
        $this->shareId();
        foreach (['/s/AAAAAAAAAAAAAAAA', '/s/short', '/s/' . str_repeat('x', 17)] as $path) {
            $res = $this->page($path);
            self::assertSame(404, $res->status, $path);
            self::assertStringContainsString('<div id="root">', $res->body);
            self::assertStringNotContainsString('iq-share', $res->body);
            self::assertStringNotContainsString('/api/share/', $res->body);
            self::assertStringContainsString('<meta name="robots" content="noindex">', $res->body);
        }
    }

    public function testUnfinishedSessionHasNoShareId(): void
    {
        $id = self::idOf($this->createSession());
        self::assertNull($this->app->get(ShareRepository::class)->find(str_repeat('A', 16)));
        self::assertSame(409, $this->send('POST', "/api/sessions/$id/share")->status);
    }
}
