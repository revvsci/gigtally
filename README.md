# GigTally

**Log your work. Send an invoice.**

GigTally is an open-source time tracker and invoicing app for freelancers, gig workers, and independent contractors. Log work as you go, review it by client or project, and turn approved hours into a PDF invoice. Bill by the hour or charge a fixed price for the whole job.

GigTally runs on your own WordPress site and is based on SayHour 1.0.20.

## Install

1. Use WordPress 6.4 or later, PHP 8.1 or later, and a site with working pretty permalinks.
2. Upload the GigTally ZIP under **Plugins → Add New → Upload Plugin** and activate it.
3. Sign in with a WordPress account, open `/gigtally/`, and create your first project.
4. Record and approve time, then create a draft invoice for the customer and billing period.

Public account creation starts disabled. Existing WordPress users can sign in. GigTally creates its own tables and starts with an empty workspace. Existing SayHour projects, customer records, and invoices are not imported.

Manual time entry and invoicing work without external credentials. An administrator can optionally enable OpenAI for voice entry, Google for sign-in or user-authorized activity suggestions, and Postmark for reminders. See [installation and integration settings](readme.txt).

Run the regression suite with `php tests/run.php` and check the JavaScript with `node --check assets/app.js`.

Copyright © 2026 Revv Sciences LLC. Licensed under [GPL-2.0-or-later](LICENSE).
