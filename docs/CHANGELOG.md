# Changelog - Xophz Bomb Bag News Drip

All notable changes to this WordPress plugin submodule will be documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

## [2026-11-30]

### Fixed
- **Public signup endpoint never worked**: `POST /xophz-compass/v1/bomb-bag/subscribe` wrote to `bombbag_subscribers` / `bombbag_subscriber_lists`, tables that don't exist, and the `[bomb_bag_form]` shortcode posted to `bomb-bag/v1/subscribe`, a route that doesn't exist. Both now use the real tables and route.
- **Journey waits and drip delays ran on the wrong clock**: the next step's time was written with PHP `date()` (UTC on WordPress) but compared with `current_time( 'mysql' )` (site time), so on a UTC-7 site every step ran 7 hours late, and on sites east of UTC early. Both now use `wp_date()` (site time).
- **Journeys kept emailing people who unsubscribed**: the journey processor loaded each subscriber's status but never checked it. An enrollment whose subscriber is no longer `active` (unsubscribed, bounced, complained) is now set to `cancelled` before any step runs.

### Added
- **Public signups, including from other domains** (`includes/class-bomb-bag-forms-rest.php`): only lists with the new `allow_public_signup` flag (lists table column; `allow_public_signup` on list create/update) accept signups, others answer 403 and write nothing. A filled `website` honeypot field gets a normal success and writes nothing. At most 5 signups per client address per 10 minutes (429 after). Emails are trimmed and lowercased; `source` is stored on new subscribers (default `public_form`). Signing up again reactivates an unsubscribed address (an explicit opt-in); bounced and complained addresses are left alone. `bomb_bag_subscriber_created` fires once per new list membership, so list-triggered journeys enroll the subscriber. WordPress's REST CORS headers let a browser on another origin read the reply; post form-encoded to avoid a preflight.
- **`Bomb_Bag_Signup_IP`** (`includes/class-bomb-bag-signup-ip.php`): the client address for rate limiting. `CF-Connecting-IP` is trusted only when `REMOTE_ADDR` is in Cloudflare's published ranges.
- The shortcode form has the honeypot field too.

### Fixed
- **Test emails didn't look like the real send**: `POST /bomb-bag/campaigns/{id}/test` only wrapped the content in its template, so test emails had no unsubscribe link or postal address and showed raw `{{first_name}}`, `{{unsubscribe_url}}` and `{{physical_address}}` tags. It now renders through `Xophz_Compass_Bomb_Bag_Email_Handler::render_test_content()`: template, merge tags (the recipient's subscriber name when on file) and the compliance footer, the same steps as a campaign send. The test unsubscribe link uses the tracking id `test`, which matches no subscriber.

## [2026-11-29]

### Fixed
- **Schema changes never reached existing sites**: every table in `Xophz_Compass_Bomb_Bag_Activator::activate()` was written as `CREATE TABLE IF NOT EXISTS`, which `dbDelta()` does not parse (it reads "IF" as the table name), so the "automatic database migration" on version change created missing tables but never added new columns to existing ones. Sites installed before `is_suppression` existed (mycompassconsulting.com, the local Docker site) could not create a list ("Failed to create list", unknown column). The statements are now plain `CREATE TABLE`, which `dbDelta()` creates or alters as needed; running it twice reports no database error.
