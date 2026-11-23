<?php

declare(strict_types=1);

namespace Iq\Page;

use Iq\Analytics\UserAgent;
use Iq\Analytics\VisitorCookie;
use Iq\Billing\Plan;
use Iq\Experiments\Assigner;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Http\SecurityHeaders;
use Iq\Infra\Logger;
use Iq\Infra\Uuid;
use Iq\Test\Categories;
use Iq\Test\FirstQuestionToken;
use Iq\Test\Generator;
use Iq\Test\Rng;

/**
 * HTML-страница приложения (public_html/index.php). Шаблон собирает Vite в app/views/app.html; здесь он отдаётся
 * с заголовками безопасности, cookie посетителя (если её нет) и тремя вставками в <head>:
 *  1. мета-теги страницы (PageMeta: title, description, Open Graph, robots);
 *  2. варианты A/B в одном meta-теге: inline-скрипты запрещены CSP, meta — нет;
 *  3. на главной — первое задание теста блоком данных <script type="application/json" id="iq-first">: браузер его
 *     не исполняет (CSP script-src к нему не относится), фронтенд читает textContent. Так первый экран показывает
 *     задание без запроса к API, а прохождение создаётся только в момент первого ответа.
 */
final readonly class PageController
{
    public const string FIRST_ID = 'iq-first';

    public function __construct(
        private string $templatePath,
        private VisitorCookie $cookie,
        private Assigner $assigner,
        private SecurityHeaders $headers,
        private Logger $logger,
        private PageMeta $meta,
        private FirstQuestionToken $firstToken,
    ) {
    }

    public function handle(Request $request): Response
    {
        $template = is_file($this->templatePath) ? file_get_contents($this->templatePath) : false;
        if ($template === false) {
            return $this->headers->page(new Response(503, 'Сайт обновляется. Обновите страницу через минуту.', ['Content-Type' => 'text/plain; charset=utf-8']));
        }
        $template = $this->meta->inject($template, $request->path);

        if (self::isAdminPath($request->path)) {
            // Админка — не посетитель: ни cookie, ни назначения варианта (иначе владелец попал бы в эксперименты и
            // воронку). noindex в разметке ставит PageMeta, здесь — ещё и заголовком.
            $html = self::inject($template, []);
            return $this->headers->page((new Response(200, $html, ['Content-Type' => 'text/html; charset=utf-8']))->withHeader('X-Robots-Tag', 'noindex'));
        }

        $visitorId = $this->cookie->read($request->cookies);
        $issued = $visitorId === null;
        $visitorId ??= Uuid::v4();
        $bot = UserAgent::isBot($request->header('user-agent'));

        // Ботам задание не нужно: тест они не проходят, а токены и сборка теста на каждый обход — лишняя работа.
        $first = $request->path === '/' && !$bot ? self::dataBlock($this->firstQuestion()) : '';
        $html = self::inject($template, $this->variants($visitorId, $bot, $issued), $first);
        $response = new Response(200, $html, ['Content-Type' => 'text/html; charset=utf-8']);
        if ($issued) {
            $response = $response->withHeader('Set-Cookie', $this->cookie->header($visitorId));
        }
        return $this->headers->page($response);
    }

    /**
     * Первое задание свежего теста: только публичные поля (без верного ответа, пояснения и типа) и токен с seed.
     * Тариф — здесь же, чтобы цены на главной тоже не ждали API.
     *
     * @return array{token: string, question: array<string, mixed>, offer: array<string, mixed>}
     */
    public function firstQuestion(): array
    {
        $seed = Rng::freshSeed();
        $questions = Generator::build($seed);
        return [
            'token' => $this->firstToken->issue($seed),
            'question' => Generator::publicQuestions([$questions[0]])[0],
            'offer' => ['plan' => Plan::toArray(), 'questions' => Categories::TOTAL, 'minutes' => Categories::MINUTES],
        ];
    }

    /**
     * Блок данных JSON внутри <script>: все «<», «>», «&» и кавычки экранированы как < и т. п.,
     * поэтому ни «</script>», ни «<!--» из текста задания не закроют блок и не сломают разметку.
     *
     * @param array<string, mixed> $data
     */
    public static function dataBlock(array $data): string
    {
        $json = json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return '<script type="application/json" id="' . self::FIRST_ID . '">' . $json . '</script>';
    }

    /** /admin и всё под ним — один экран SPA (код админки грузится отдельным чанком). */
    private static function isAdminPath(string $path): bool
    {
        return $path === '/admin' || str_starts_with($path, '/admin/');
    }

    /**
     * Сбой базы не должен ронять страницу: тогда варианты — по хэшу, без записи первого показа.
     *
     * @return array<string, string>
     */
    private function variants(string $visitorId, bool $bot, bool $issued): array
    {
        try {
            return $this->assigner->assign($visitorId, !$bot, $issued);
        } catch (\PDOException $e) {
            $this->logger->error('experiments', ['error' => $e->getMessage()]);
            return $this->assigner->assign($visitorId, false, $issued);
        }
    }

    /**
     * Вставляет перед </head> meta с вариантами A/B и (необязательно) готовую разметку — блок первого задания.
     *
     * @param array<string, string> $variants
     */
    public static function inject(string $html, array $variants, string $extra = ''): string
    {
        $pairs = [];
        foreach ($variants as $key => $variant) {
            $pairs[] = $key . '=' . $variant;
        }
        $meta = '<meta name="iq-exp" content="' . htmlspecialchars(implode(';', $pairs), ENT_QUOTES | ENT_HTML5) . '">';
        $at = stripos($html, '</head>');
        return $at === false ? $html : substr($html, 0, $at) . $meta . $extra . substr($html, $at);
    }
}
