=== GigTally ===
Tags: time tracking, voice, invoices, reports, pwa
Requires at least: 6.4
Requires PHP: 8.1
Stable tag: 0.1.0
License: GPLv2 or later

GigTally is an open-source time tracker and invoicing app for freelancers, gig workers, and independent contractors. Log your work. Send an invoice.

== Description ==

GigTally provides a customer-facing application at `/gigtally/`. WordPress supplies authentication, REST APIs, email, database access, and server-side business logic; normal users never need wp-admin.

Features include:

* Fast owner onboarding with an optional first customer and a first project
* Fully branded GigTally sign-in, registration, and sign-out
* Optional Sign in with Google with server-side token verification
* Optional, separately authorized Gmail Sent-mail and Google Calendar read-only activity suggestions
* Organization-scoped roles and data access
* Voice recording with server-side OpenAI transcription
* Natural-language interpretation with structured validation
* A deterministic text parser when no AI key is configured
* Multi-entry review and explicit confirmation
* A non-billable Work Suggestions inbox for incomplete human or future agent-assisted capture
* Manual time entry with completed-project warnings and soft deletion
* Customer and project management
* Per-project hourly or fixed-price billing with optional payment-term overrides
* Today dashboard, week-gap context, unbilled totals, and project time history
* Time filtering, approval, CSV export, and multi-page PDF reports
* Draft invoices generated from approved, rated time using annual invoice sequences
* Date-bounded customer-facing invoice summaries with exact service periods and total hours
* Optional dated activity detail, with one review step for vague or multi-day descriptions
* Draft invoice finalization with direct work editing, missed-work capture, and automatic total refresh
* Retained invoice PDF revisions with Draft, Sent, reopened Draft, and Paid workflows
* Configurable daily and billing-cycle reminders delivered through Postmark
* Seven-day, identity-bound offline audio retry queue with user deletion controls
* Installable PWA shell with responsive app navigation
* Audit and AI interpretation logs

== Installation ==

1. Use a WordPress site with working pretty permalinks. Upload the plugin ZIP through Plugins → Add New → Upload Plugin, or copy the `gigtally` directory into `wp-content/plugins/`.
2. Activate GigTally in WordPress.
3. Sign in with a WordPress user and open `https://your-site.example/gigtally/`. Public account creation is disabled by default and can be enabled under Settings → GigTally Auth.
4. Complete the short setup flow.
5. To enable voice for every account, configure one standard OpenAI project API key in WordPress Settings → GigTally System. For production, `GIGTALLY_OPENAI_API_KEY` in `wp-config.php` or the server's `OPENAI_API_KEY` environment variable takes precedence. The key is never returned to browser JavaScript.
6. To enable optional Google activity suggestions, enable the Gmail and Calendar APIs, add the Google web client secret in WordPress Settings → GigTally Auth (or define `GIGTALLY_GOOGLE_CLIENT_SECRET`), add the displayed callback URL as an authorized redirect URI, and authorize the `gmail.metadata` and `calendar.events.owned.readonly` scopes in Google Cloud. Users connect Gmail and Calendar separately from sign-in.
7. For reminder delivery, define `GIGTALLY_POSTMARK_TOKEN` and `GIGTALLY_POSTMARK_FROM`, then invoke WordPress Cron at least every five minutes from a traffic-independent scheduler.

To enable Google sign-in, open WordPress Settings → GigTally Auth as the site administrator and add a Google Web application client ID. Add the site's origin as an Authorized JavaScript origin in Google Cloud. Apple sign-in is not included in Version 1.

Microphone capture requires HTTPS (or localhost) and browser permission. Typed natural-language entry works without an API key.

== Architecture ==

The code is separated into:

* App shell and PWA delivery
* Versioned `/gigtally/v1` REST controllers
* Tenant and role authorization
* Repository/data-access layer
* Transcription and interpretation provider abstractions
* PDF artifact and reminder delivery services
* Custom transactional database tables

Every transactional query derives the organization from the signed-in user's server-side membership. Client-supplied organization IDs are not trusted.

== API ==

The plugin registers these primary route families:

* `/gigtally/v1/dashboard`
* `/gigtally/v1/customers`
* `/gigtally/v1/projects`
* `/gigtally/v1/time-entries`
* `/gigtally/v1/work-suggestions`
* `/gigtally/v1/integrations/google-calendar`
* `/gigtally/v1/transcribe`
* `/gigtally/v1/interpret`
* `/gigtally/v1/reports`
* `/gigtally/v1/invoices`
* `/gigtally/v1/settings`

Cookie-authenticated browser requests use WordPress REST nonces. The APIs remain UI-independent so a later native client can use an appropriate WordPress authentication strategy.

== Privacy ==

Uploaded recordings are read from PHP's temporary upload and are not moved into permanent server storage. Recordings awaiting upload are stored on the capturing browser for no more than seven days, bound to the capturing user and organization, visible to the user, and purged on logout or identity mismatch. Interpretation transcripts and structured output are retained for auditability. OpenAI requests occur from the WordPress server. Google activity access is independently authorized, read-only, and revocable. OAuth tokens are encrypted using the WordPress deployment salts. Calendar suggestions retain only event title, date, duration, provider, and start/end timestamps; attendees and event notes are not stored. Gmail suggestions retain only the normalized subject, date, sent-message count, hashed thread key, timestamps, and editable time estimate; message bodies, snippets, and recipients are not requested or stored.

== Copyright ==

Copyright (C) 2026 Revv Sciences LLC. GigTally is distributed under the GNU General Public License v2 or later.

== Changelog ==

= 0.1.0 =

* Initial GigTally release, based on SayHour 1.0.20.
* Runs under its own routes on a standard WordPress site with separate settings and data tables.

= SayHour 1.0.20 (upstream) =
* Displays a fixed project's configured price even when no time has been logged.
* Allows a selected fixed-price project to create a Qty 1 Draft invoice without a fabricated time entry.
* Prevents accidental duplicate billing after a fixed-price project has already been placed on a non-discarded invoice.
* Keeps tracked hours at zero when a fixed-price invoice has no supporting activity.

= 1.0.19 =
* Added swipe-left Edit and Delete actions to project cards on touch devices.
* Changed project deletion to move retained hours and suggestions into a protected Unassigned project.
* Preserved historical invoice wording and immutable Sent PDF artifacts when their source project is deleted.
* Marks affected Draft invoices for an explicit refresh before they can be sent.

= 1.0.18 =
* Added customer detail pages with one-step creation of additional hourly or fixed-price projects.
* Added permanent deletion for accidental projects only when they have no time, invoice, or suggestion history.
* Added one-click approval of all confirmed time in the selected report period and project filter.
* Kept approved work editable through the existing Draft invoice finalization stage.

= 1.0.17 =
* Added project payment terms with company-default, Due on receipt, Net 15, Net 30, Net 45, and Net 60 choices.
* Added hourly and fixed-price project billing while retaining detailed time activity.
* Changed the customer-facing invoice column from Hours to Qty so fixed-price work appears as Qty 1.
* Preserved existing projects as hourly and retained every existing invoice due date, total, and immutable Sent artifact.

= 1.0.16 =
* Isolated the GigTally app shell and branded authentication to `gigtally.*` hosts by default.
* Prevented GigTally from redirecting a primary website that shares the same WordPress installation.
* Added `GIGTALLY_APP_HOSTS` for explicitly allowing any additional exact application hosts.

= 1.0.15 =
* Added an optional company-branded invoice masthead using the existing business name and uploaded logo.
* Added an optional invoice tagline while retaining a fixed Powered by GigTally footer.
* Kept GigTally branding as the default and preserved every previously Sent PDF artifact byte-for-byte.

= 1.0.14 =
* Expanded the optional Google activity connection to inspect recent Sent Gmail threads as well as completed Calendar events.
* Groups sent messages by thread and work date, proposes a small editable time estimate, and matches exact project names or aliases when possible.
* Stores no email bodies, snippets, recipient addresses, or raw thread identifiers.
* Keeps every email-derived item non-billable until the user reviews and accepts it.

= 1.0.13 =
* Added an optional Google Calendar connection that is authorized separately from Google sign-in.
* Added encrypted per-user OAuth token storage, hourly background checks, manual sync, and disconnect/revocation controls.
* Converts completed timed events from the previous seven days into non-billable Work Suggestions with deterministic deduplication.
* Stores no attendee list or Calendar event notes and requires explicit GigTally review before creating time.

= 1.0.12 =
* Added a Work Suggestions inbox where incomplete work remains non-billable until explicit review and acceptance.
* Added quick capture and Save for later actions for manually typed, transcribed, and interpreted work.
* Added immutable source actor, source reference, originating suggestion, and human-confirmation provenance to time entries.
* Added additive migration, audit events, tenant scoping, soft dismissal, and a visible pending-review count.

= 1.0.11 =
* Added company-level default payment instructions under Billing Defaults in Settings.
* Prefilled new Drafts with the company default while allowing a per-invoice note during creation.
* Added focused Draft editing for payment instructions directly from invoice review.
* Kept previously Sent and Paid invoice notes and retained PDF artifacts immutable.

= 1.0.10 =
* Replaced direct authenticated invoice-PDF links with private file fetching through the WordPress nonce header.
* Added native Share PDF behavior that gives iPhone and other supported devices the PDF file without a REST URL or security token.
* Changed the PDF endpoint to attachment delivery and added no-referrer/no-index response protections.

= 1.0.9 =
* Made the chosen invoice start and end dates the authoritative billing period, independent of weekly presentation groups.
* Clipped the first and last weekly summary to the invoice boundary, so an August 1–31 invoice ends on August 31 rather than September 6.
* Remembered the latest customer/project period and suggested the next non-overlapping day, week, month, or same-length custom period.
* Warned when earlier unbilled work exists while retaining source-entry attachment as the protection against double billing.
* Added Draft billing-period editing and required direct invoice work and summaries to stay inside the selected period.
* Preserved manually refined summary wording when an unchanged set of source entries is regrouped.

= 1.0.8 =
* Made the Draft invoice the final hours review workspace.
* Added missed work directly from an invoice while creating a real attached time record behind the scenes.
* Added in-place date, project, description, hours, and rate editing through a focused form.
* Added explicit Return to Unbilled and retained soft-delete actions for attached work.
* Rebuilt invoice lines, weekly summaries, exact hours, and totals transactionally after every change without a routine manual rebuild step.

= 1.0.7 =
* Consolidated granular time entries into customer-facing weekly invoice summaries without changing the source records.
* Added service periods, exact total hours, and an optional dated activity appendix to invoice PDFs.
* Added a focused Draft review for vague or multi-day work descriptions before Mark Sent.
* Added an additive, checksummed migration that backfills existing Draft invoice dates, durations, projects, and presentation groups.

= 1.0.6 =
* Split Settings into personal and company profiles in preparation for future teams.
* Added personal profile-photo upload from a file or front-facing camera, with replacement and removal.
* Added company-logo upload, replacement, and removal using validated WordPress image attachments.
* Added a solo-business option that uses the personal identity for reports and new invoices while preserving separate company details.
* Embedded the selected company logo or combined personal photo in new invoice PDFs and immutable Sent snapshots.

= 1.0.5 =
* Restored multiple time entries from a single voice or typed description.
* Added an editable multi-entry review with a Remove action for every generated item.
* Saves reviewed multi-entry batches atomically so a failure cannot leave partial time behind.
* Stopped failed interpretation from manufacturing a blank review entry.

= 1.0.4 =
* Redesigned invoice PDFs to match GigTally's cream, deep-green, and coral visual system.
* Added GigTally by Revv Sciences branding, the "Just say your hours." tagline, structured billing blocks, a legible item table, notes, totals, and page footers.
* Added branded continuation pages for invoices with many line items without changing invoice data or immutable sent artifacts.

= 1.0.3 =
* Added a complete GigTally clock-and-monogram favicon, iPhone touch-icon, and PWA app-icon set.
* Made the logged-out sign-in, account-creation, and recovery screens install-ready as a standalone web app.

= 1.0.2 =
* Fixed native browser validation that rejected normal hour values such as 1.5.
* Manual and reviewed time entries now accept decimal hours and round them to GigTally's integer-minute storage.

= 1.0.1 =
* Replaced organization-level OpenAI keys with one deployment-wide server credential.
* Added WordPress Settings → GigTally System for administrator-only OpenAI configuration and status.
* Removed OpenAI credential controls and configuration prompts from every GigTally account.
* Added safe promotion of one unique legacy key and fail-closed handling for multiple different legacy keys.

= 1.0.0 =
* Added the ordered, restartable Version 1 schema migration and validation ledger.
* Completed solo-account project, rate, time, report, invoice, reminder, offline-audio, and branded-auth workflows.
* Added immutable invoice artifacts and revision events; Paid invoices cannot be reopened.
* Added annual invoice numbering, soft-deleted time, project aliases, unrated-time handling, and anchored cadence reminders.
* Removed the timer and invoice-email UI from the Phase One product surface.

= 0.2.5 =
* Refined recording, transcription, loading, validation, error, empty, and success states.
* Made work dates more prominent and grouped earlier entries by work date.
* Added clearer accessible status badges, navigation states, labels, and announcements.
* Improved Reports date context, export safety, filter validation, and inline errors.
* Improved Settings hierarchy and voice-configuration status.
* Improved mobile spacing, tap targets, forms, report totals, and profile presentation.
* Used “job or project” when introducing or choosing a project while retaining Projects as the product term.
* Prevented the service worker from caching query-string REST API responses.

= 0.2.4 =
* Fixed filtered REST requests on WordPress sites using query-string permalinks.
* Fixed report CSV/PDF and invoice PDF URLs on those sites.
* Exempted recognized WordPress REST requests from application route lockdown.

= 0.2.3 =
* Identified Revv Sciences LLC as the plugin author and current copyright holder.
* Added copyright notices to the branded authentication and application screens.
* Added package-level copyright and licensing documentation.

= 0.2.2 =
* Made organization, customer, and first-project onboarding one atomic server transaction.
* Added safe recovery for accounts stranded by an interrupted first-project setup.
* Corrected work-date validation so it applies only to time entries.
* Redirected arbitrary WordPress front-end and theme routes into the GigTally application.

= 0.2.1 =
* Restored sign-in by either WordPress username or email address.
* Added branded forgot-password emails and a branded password-reset page.
* Redirected standard wp-login.php login, registration, logout, and recovery routes to GigTally.
* Redirected unauthenticated and non-administrator wp-admin requests while preserving required internal endpoints.

= 0.2.0 =
* Added branded sign-in, account creation, and sign-out.
* Added optional Google Identity Services sign-in with server-side JWT verification.
* Redirected non-administrator users away from wp-admin and removed their admin bar.
* Added explicit earlier-day work to Home and clearer date confirmation.
* Strengthened server-side calendar-date validation and relative-date parsing.

= 0.1.0 =
* Initial production-oriented MVP vertical slice.
