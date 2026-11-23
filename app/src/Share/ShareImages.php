<?php

declare(strict_types=1);

namespace Iq\Share;

use Iq\Scoring\Scorer;

/**
 * Картинки превью с файловым кэшем app/var/share/{share_id}.png: результат прохождения не меняется, поэтому
 * картинка рисуется один раз. Пишется во временный файл и переименовывается — читатель никогда не увидит
 * недописанный PNG (в том числе при двух одновременных первых запросах).
 */
final readonly class ShareImages
{
    public function __construct(private ShareCard $card, private string $dir)
    {
    }

    public function path(string $shareId): string
    {
        if (!ShareId::isValid($shareId)) {
            throw new \InvalidArgumentException('Недопустимый идентификатор ссылки');
        }
        return $this->dir . '/' . $shareId . '.png';
    }

    public function png(SharedResult $result): string
    {
        $path = $this->path($result->shareId);
        $cached = @file_get_contents($path);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $png = $this->card->render($result->iq, $result->percentile, Scorer::levelFor($result->iq)['title']);
        $this->store($path, $png);
        return $png;
    }

    private function store(string $path, string $png): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0750, true) && !is_dir($this->dir)) {
            return; // не получилось закэшировать — картинка всё равно отдаётся
        }
        $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, $png) === false) {
            @unlink($tmp);
            return;
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
        }
    }
}
