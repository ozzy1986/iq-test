<?php
// «Поделиться» и сертификат: ссылки, картинки превью (GD), PDF.
declare(strict_types=1);

use Iq\Api\ShareController;
use Iq\Billing\AccessPolicy;
use Iq\Container;
use Iq\Infra\Config;
use Iq\Infra\Database;
use Iq\Share\Certificate;
use Iq\Share\ShareCard;
use Iq\Share\ShareImages;
use Iq\Share\ShareRepository;
use Iq\Test\SessionLookup;

return static function (Container $c): void {
    // Шрифт Onest (OFL) лежит в app/data/fonts; адрес сайта на картинках — хост из origin.
    $font = static fn (Container $c): string => $c->get(Config::class)->path('app/data/fonts/Onest-Variable.ttf');
    $host = static fn (Container $c): string => (string) parse_url($c->get(Config::class)->origin, PHP_URL_HOST);

    $c->set(ShareRepository::class, static fn (Container $c) => new ShareRepository($c->get(Database::class)));
    $c->set(ShareCard::class, static fn (Container $c) => new ShareCard($font($c), $host($c)));
    $c->set(Certificate::class, static fn (Container $c) => new Certificate($font($c), $host($c)));
    $c->set(ShareImages::class, static fn (Container $c) => new ShareImages(
        $c->get(ShareCard::class),
        $c->get(Config::class)->path('app/var/share'),
    ));
    $c->set(ShareController::class, static fn (Container $c) => new ShareController(
        $c->get(SessionLookup::class),
        $c->get(AccessPolicy::class),
        $c->get(ShareRepository::class),
        $c->get(ShareImages::class),
        $c->get(Certificate::class),
        $c->get(Config::class)->origin,
    ));
};
