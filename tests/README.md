# GigTally verification

Run the lightweight deterministic verification suite with PHP 8.1 or newer:

```sh
php tests/run.php
```

It checks multi-page PDF retention, anchored cadence recurrence (including month-end drift), the absence of frozen-out UI/API features, email-only branded authentication, offline-audio identity binding, and POST-only reminder preference mutation. Full release verification additionally requires a disposable WordPress database migration, REST authorization checks, browser microphone/offline tests, Postmark delivery, and external Cron.
