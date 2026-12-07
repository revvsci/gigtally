<?php

declare(strict_types=1);

namespace GigTally;

final class Plugin
{
    public static function boot(): void
    {
        add_action('plugins_loaded', [self::class, 'load']);
    }

    public static function load(): void
    {
        System_Settings::migrate_legacy();
        if ((string) get_option('gigtally_db_version') !== Activator::DB_VERSION) {
            Activator::migrate();
        }

        $pdf = new PDF_Service();
        $access = new Access();
        $repository = new Repository($access, $pdf);
        $ai = new AI_Service($repository, $access);
        $calendar = new Google_Calendar($repository);

        (new Auth())->register();
        (new System_Settings())->register();
        $calendar->register();
        (new REST_Controller($repository, $access, $ai, $calendar, $pdf))->register();
        (new Reminder_Service())->register();
        (new App_Shell($access))->register();
    }
}
