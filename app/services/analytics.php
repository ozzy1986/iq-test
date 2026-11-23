<?php
// Своя аналитика и A/B (docs/analytics.md): cookie посетителя, приём событий, эксперименты, страница.
declare(strict_types=1);

use Iq\Analytics\Collector;
use Iq\Analytics\GeoLocator;
use Iq\Analytics\QuestionTimings;
use Iq\Analytics\VisitorCookie;
use Iq\Api\CollectController;
use Iq\Container;
use Iq\Experiments\Assigner;
use Iq\Experiments\Registry;
use Iq\Geo\DbIpLocator;
use Iq\Http\SecurityHeaders;
use Iq\Infra\Clock;
use Iq\Infra\Config;
use Iq\Infra\Database;
use Iq\Infra\Logger;
use Iq\Page\PageController;
use Iq\Page\PageMeta;
use Iq\Share\ShareRepository;
use Iq\Test\FirstQuestionToken;

return static function (Container $c): void {
    // Secure и префикс __Host- — по тому же правилу, что у cookie профиля: сайт работает по https.
    $c->set(VisitorCookie::class, static fn (Container $c) => new VisitorCookie(str_starts_with($c->get(Config::class)->origin, 'https://')));
    // База городов DB-IP Lite в app/data/geo (собирается tools/geo/build.php). Нет файлов — место неизвестно, без ошибок.
    $c->set(GeoLocator::class, static fn (Container $c) => new DbIpLocator($c->get(Config::class)->path('app/data/geo')));
    $c->set(Collector::class, static fn (Container $c) => new Collector(
        $c->get(Database::class),
        $c->get(Clock::class),
        $c->get(GeoLocator::class),
    ));
    $c->set(CollectController::class, static fn (Container $c) => new CollectController(
        $c->get(VisitorCookie::class),
        $c->get(Collector::class),
        (string) parse_url($c->get(Config::class)->origin, PHP_URL_HOST),
    ));
    $c->set(QuestionTimings::class, static fn (Container $c) => new QuestionTimings($c->get(Database::class)));
    $c->set(Registry::class, static fn () => new Registry());
    $c->set(Assigner::class, static fn (Container $c) => new Assigner(
        $c->get(Registry::class),
        $c->get(Database::class),
        $c->get(Clock::class),
    ));
    $c->set(PageController::class, static fn (Container $c) => new PageController(
        $c->get(Config::class)->path('app/views/app.html'),
        $c->get(VisitorCookie::class),
        $c->get(Assigner::class),
        $c->get(SecurityHeaders::class),
        $c->get(Logger::class),
        new PageMeta($c->get(Config::class)->origin),
        $c->get(FirstQuestionToken::class),
        $c->get(ShareRepository::class),
    ));
};
