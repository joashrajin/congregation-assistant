# Notification email delivery

Congregation Assistant uses the standard WordPress `wp_mail()` function for
every public-talk reminder and weekly support-assignment digest. Reminders go
only to local speakers: visiting speakers are entered by hand and are never
emailed. WP Mail SMTP
reconfigures that function, so it
remains the approved authority for the From identity, SMTP/API credentials,
mailer, routing, failure alerts, and provider-side diagnostics on the required
dedicated, minimal-plugin site. Congregation Assistant does not store SMTP
secrets or call a provider SDK directly.

Each notification feature is off by default. After a security overseer enables one,
processing still fails closed when WP Mail SMTP is absent, its default `mail`
mailer is selected, the selected provider is incomplete, or Do Not Send is
enabled. Congregation Assistant does not fall back to the host's default PHP
mail transport. The WordPress Site Health screen and a notice visible to
relevant overseers identify these states.

## Production setup

1. Remove or disable every other SMTP/mail-transport plugin and resolve every
   conflict warning reported by WP Mail SMTP. A second trusted-code hook can
   replace or short-circuit `wp_mail()` after the plugin's readiness check.
2. Install and activate [WP Mail SMTP](https://wordpress.org/plugins/wp-mail-smtp/)
   from a trusted source and keep it patched.
3. In WP Mail SMTP, select the approved SMTP/API mailer and configure its From
   address, From name, authentication, and any backup connection. Do not put
   those credentials in Congregation Assistant settings or source files. Use a
   least-privilege sending credential and verify the provider's SPF, DKIM, and
   DMARC alignment for the From domain.
4. Open WP Mail SMTP > Tools > Email Test and send a test to an approved internal
   mailbox. Confirm both the success response and actual inbox receipt. Repeat
   after changing DNS, provider credentials, From identity, or routing. See the
   [WP Mail SMTP Email Test guide](https://wpmailsmtp.com/docs/how-to-send-a-test-email-in-wp-mail-smtp/).
5. If the installed edition supports them, configure
   [failure alerts](https://wpmailsmtp.com/docs/setting-up-email-alerts/) to an
   operational channel that does not depend solely on the same failing mail
   path.
6. Disable every legacy reminder job so two systems cannot send the same mail.
7. Configure a real system scheduler to invoke WordPress cron. Traffic-triggered
   WP-Cron alone is not punctual enough for reminders.
8. Check WordPress Site Health. Congregation Assistant verifies that WP Mail
   SMTP has a complete, non-default primary mailer and is not blocked, but only
   the Email Test and provider/inbox evidence confirm delivery.
9. In Congregation Assistant settings, have an accountable security overseer
   explicitly enable only the approved public-talk and/or weekly support
   notifications. For weekly support, select an eligible WordPress support
   overseer and included blocks. Recheck Site Health.

## Data and logging boundary

Each public-talk reminder uses the neutral subject “Schedule reminder.” Its plain-text body
contains the congregation name, scheduled talk date, and a request to contact
the public-talk coordinator if plans changed. The congregation name is the
**Congregation name** in Congregation Assistant's settings; when that is
empty, the WordPress site title is used instead. It contains no private notes,
confirmation token, invitation credential, or private link. The recipient
address and minimal message content are nevertheless shared with the configured
provider.

Each weekly support digest uses the neutral subject “Weekly assignment
summary.” Personal data in its body is limited to the congregation name (the
same name, with the same site-title fallback), configured midweek/weekend
dates, configured role labels, assigned participant
names, and `UNASSIGNED` warnings. It goes to somebody who plans the roster, so it
has names that wait to be published too, under the line "Draft, not published
yet". It does not contain the recipient address,
phone numbers,
group IDs, notes, availability, approval fields, admin links, or security
procedures. Participant names and the recipient address are nevertheless shared
with the configured mail provider.

The manual copy workflow renders the preview inside the authenticated WordPress
site and does not contact a messaging provider. Copy asks the browser/device
clipboard to hold the selected text; operating-system, browser, keyboard,
device-management, or clipboard-history/sync features may retain or synchronize
it. Once pasted, the site/date context, role labels, and participant names are
outside the WordPress installation's protections and subject to the selected
service and chat members.

WP Mail SMTP logging is a separate data store and access boundary. If it is
enabled, use metadata-only/basic logging where possible, keep message-content
logging disabled, restrict access to the smallest operational group, and set the
shortest approved retention. Its documentation explains that full content logs
store email bodies in plain text: [WP Mail SMTP email logging](https://wpmailsmtp.com/docs/how-to-set-up-email-logging/).
Even basic logs can expose recipients and subjects for all WordPress mail. Do not
grant WP Mail SMTP's global log capability to the base group-overseer or
public-talk role; assign it only to specifically approved mail/security operators.

For public talks, Congregation Assistant stores only a talk identifier,
reminder kind, attempt count, timestamps, state, and a fixed local failure
code. For weekly support it stores only the notification kind, week and
recipient user IDs, a keyed content hash, attempt/state timestamps, and a fixed
local failure code. It intentionally
ignores the provider's error object and message so addresses, host details, or
credentials cannot be copied into Congregation Assistant audit records. The
message-log `sent` state, `sent_at`, and talk reminder timestamp mean that
`wp_mail()` accepted the handoff; they do not claim inbox delivery. A missing,
invalid, or undecryptable address records only `talk_email_unavailable` and is
retried within the bounded reminder window.

## Runtime behavior

The hourly bounded job looks only for invited or confirmed talks on the
configured lead days. A talk whose speaker is not published yet (since plugin
0.1.329) is left alone: nothing is sent and nothing is marked as sent, so once it
is published the reminder still goes out while its lead day lasts. A unique talk/reminder claim prevents duplicate
concurrent workers. Only an explicit synchronous `failed` outcome can be
retried after one hour, up to four attempts while the applicable configured
calendar window remains. An accepted message is never intentionally reclaimed.
If a process stops while a claim is still `sending`, Congregation Assistant
moves the stale claim to terminal `manual_review` with
`delivery_outcome_unknown` instead of retrying an ambiguous handoff. An approved
operator must check WP Mail SMTP/provider evidence and use the approved manual
contact process when the delivery outcome cannot be proven.

The same hourly job processes at most one due weekly support digest. It
resolves the configured midweek date (including cross-month/year labels), waits
until the configured site-local hour on the configured lead day before the
meeting, and reauthorizes the selected WordPress recipient against every active
group. A week in which special events cancel both meetings is suppressed; with one
cancelled, only the duties of the other are sent. The
unique claim is per meeting-week ID and resolved meeting date, so a deliberate
date change gets a new occurrence while recipient or block changes cannot
resend the same accepted or ambiguous occurrence. The selectable hour is
limited to 00:00–23:00 site time. Only an explicit synchronous failure may
retry after one hour, at most four times and only on that same calendar date.

WordPress documents that a true `wp_mail()` result means only that the request
was processed without an immediate error. With asynchronous delivery enabled,
it may mean only that the message was queued. It does not prove recipient delivery:
[WordPress `wp_mail()` reference](https://developer.wordpress.org/reference/functions/wp_mail/).
Use WP Mail SMTP alerts/logs and provider evidence for delivery monitoring.

If reminders stop:

1. Check the Congregation Assistant mail result in Site Health.
2. Run WP Mail SMTP's Email Test.
3. Inspect its failure alert/log and the provider dashboard without copying raw
   provider errors into Congregation Assistant records or support tickets
   unnecessarily.
4. Review the invited/confirmed talk's speaker email when the privacy-safe
   `talk_email_unavailable` code appears in the Congregation Assistant audit
   trail. For a weekly digest, verify that the configured recipient still has a
   valid WordPress email, Support Roster permission, and scope for every active
   group when `digest_recipient_unavailable` appears.
5. Confirm the system cron is running the `clm_overseer_hourly` hook.
6. Correct the transport, then allow bounded retries of explicit failures to
   continue. For `manual_review`, check provider acceptance and use the approved
   manual contact process. Do not delete or edit message-log rows to force an
   ambiguous resend, because that can duplicate a delivered reminder.

Reminder selection is tied to the configured public-talk lead-day windows and
the weekly support digest's configured lead date. A window missed while a
feature is disabled or the mailer is not ready is not backfilled later; use the
approved manual contact or copy workflow instead of forcing a stale automated
resend.
