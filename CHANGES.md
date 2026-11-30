# Changes & New Features

## Vendor Payouts Switched to USD

- Vendor earnings are now paid at **$0.001 per stream** (`vendor_rate_per_stream`).
- Vendor wallets, earnings, and withdrawals are denominated in USD; listener/rental rewards remain in Naira.
- Existing vendor wallet balances and pending payouts are reset to zero by the migration.
- Vendor withdrawals use `vendor_min_payout` (default **$1.00**) and are converted to Naira at `usd_ngn_rate` (default **1,344.50**) when sent to Paystack.
- Vendor APK **v1.0.4** displays USD amounts and supports fractional payouts (published to `public/vendor-download/`).
- Vendor APK **v1.0.5** hardens device identity (hardware ID + no Android backup) so cloned/restored app data cannot make two phones share one fleet device or FCM token.
- Vendor APK **v1.0.6** fixes the identity-migration ordering so a restored phone regenerates its FCM token on the first launch after updating.
- Vendor APK **v1.0.7** adds persistent background execution, FCM token retry/re-registration, and heartbeat-driven pending-assignment recovery copied from the private controller app.
- Vendor APK **v1.0.8** adds the private app's permission panel (notifications, battery exemption, display over other apps, media control), background service toggle, keep-awake switch, background/earnings status card, and a working update download progress bar.
- Vendor APK **v1.0.9** enables keep-awake by default and adds shortcuts to Android screen-timeout and screen-lock settings.
- Device registration now tolerates re-keying/duplicate FCM tokens: `devices.fcm_token` is nullable and old/new fleet rows are merged, so phones no longer disappear from the vendor fleet after re-registering.
- The leftover unique index on `devices.fcm_token` is dropped. A removed (soft-deleted) device kept its token, so the next phone reusing it hit a duplicate-key error, received a 500, and never started its heartbeat. Fleet mirroring failures are also logged instead of aborting registration, and the migration re-syncs existing vendor phones so missing devices return without waiting for a re-login.
- Cloned app installations can no longer take over a live phone's fleet row. A `previous_fingerprint` is only migrated when it is a legacy random UUID and that phone has been quiet for 15+ minutes; hardware-ID previous values are ignored. Without this, restarting a phone could move another phone's name, token and campaign assignments onto it, so the fleet kept collapsing back to the same 1–2 rows.
- Vendor APK **v1.1.1** deletes the Firebase installation (not just the FCM token) once on first launch. Cloned app data shared the installation ID, so `deleteToken()` could return the same replacement token on several phones and pushes arrived on random phones. The release forces every vendor client onto 1.1.1.
- Vendor APK **v1.1.2** adds a random per-install suffix to the device fingerprint. Some fleet phones report the same `ANDROID_ID` (cloned firmware/app data), so every phone kept collapsing onto the same 1–2 fleet rows and names swapped on restart. Each phone now generates its own suffix once and keeps a distinct row. The release forces every vendor client onto 1.1.2.
- The APK update endpoint now selects the highest version in the folder instead of the newest file timestamp, so a fresh deploy cannot hand out an older build while claiming the new version.
- Vendor APK **v1.1.3** pauses the media app at the end of the assigned track if the next campaign command has not arrived, so Spotify/YouTube autoplay can no longer fill the gap with random songs. It also ignores stale/out-of-order FCM pushes and heartbeats every minute.
- Vendor heartbeats now run the campaign worker for that phone's due tracks. Campaigns keep advancing without the admin page being open and without relying on the server scheduler; the per-assignment lock prevents double advances when the scheduler is also running.
- If a phone somehow has more than one playing campaign, only the newest is advanced; older rows are marked stopped so one phone cannot switch between different artists' tracks.
- Vendor APK **v1.1.4** makes the end-of-track guard ask the backend to advance the phone's due track immediately, so the next campaign track resumes within seconds instead of waiting for the next minute heartbeat. The release forces every vendor client onto 1.1.4.
- Vendor APK **v1.1.5** verifies the phone's real media metadata before a stream can earn. A session only counts when the assigned track is playing (track ID/title match); autoplay recommendations, wrong tracks, ads, free-account interruptions and unreadable media sessions are rejected and never paid. The app now reports a live "now playing" title/artist plus `verified`/`mismatch`/`ads` and a best-effort Premium/Free hint on every heartbeat. A native end-of-track pause survives the FCM background isolate, so Spotify/YouTube autoplay is stopped even when the admin page or next command is late. The release forces every vendor client onto 1.1.5. The account hint is best-effort: Spotify does not expose its paid/free flag to other apps, so "Free/ads" means ad-like or wrong-track playback was detected, while "Premium/clean" means the assigned track played without interruption.
- The backend now requires `verified_seconds >= min_duration_seconds` before rewarding a vendor session, including sessions completed by the campaign worker at track advance. The vendor detail page shows verified seconds, playback status, account hint, and the last reported now-playing track per device/session.
- Added a token-protected web-cron endpoint at `GET /cron/run` for shared hosting. Send the existing `APP_API_KEY` as the `X-API-Key` header every minute (or run `php artisan schedule:run` via CLI cron) so `campaigns:execute` and the other scheduled jobs run without the admin page.
- Campaign advancement is no longer tied to the assignments page. Any normal backend request (phone heartbeat, app update check, dashboard poll) runs the campaign worker after its response, throttled to once every 20 seconds. Closing the browser or opening another backend page no longer stops FCM commands; the countdown on `/device-assignments` is now just a faster nudge, not the only worker trigger. The existing scheduler (`campaigns:execute` every minute) is still the best option for periods when no phone or browser is talking to the server.
- Vendor heartbeats now recreate or restore a missing/soft-deleted fleet device automatically, so a phone cannot go invisible while it keeps checking in.
- The `/device-assignments` countdown is now drift-resistant, fires at 00:00 even when the page loads late, retries failed advances, and shares a server lock with the campaign worker so a track cannot advance twice.
- Track advance no longer sends a stop command before the next play. That stale stop was being reported after the new track was already written, marking the new assignment `stopped` and ending the campaign after one track.
- Run `php artisan migrate` after deploying so the vendor rate, app version gate, and reset take effect.

## Feature 1: Interstitial Content
Play content outside the playlist after X tracks, then return to the playlist.

### New Campaign Fields (UI)
- **Interstitial toggle** — enable/disable in campaign create/edit
- **Frequency** — "Play interstitial after every N playlist tracks"
- **Media URL** — the interstitial track/video to play
- **Duration** — how long to play the interstitial before resuming

### How it works
- `device_assignments.cycle_track_count` increments on each normal track advance
- When it reaches `campaigns.interstitial_every`, the system plays `interstitial_media_url` instead of the next playlist track
- `device_assignments.is_interstitial` is set to `true`
- On the next advance tick (when interstitial duration expires), the system resumes the playlist at the next track and resets `cycle_track_count` to 0

### Files changed
- `database/migrations/2026_06_10_000001_add_interstitial_and_channel_fields.php`
- `app/Console/Commands/ExecuteCampaigns.php` — interstitial logic in `processSingleAssignment()`
- `app/Http/Controllers/Api/AssignmentController.php` — interstitial logic in `nextTrack()`
- `app/Http/Controllers/CampaignController.php` — store/update accept interstitial fields

---

## Feature 2: Random Starting Track Per Device
When a campaign is deployed to multiple phones, each device starts at a **different random track** from the shuffled playlist.

### How it works
- Each device gets a deterministic shuffle based on `device_id + campaign_id + assigned_at` (same seed formula used by `ExecuteCampaigns`)
- A random starting index is picked per device using `abs(crc32(seed . '_start')) % trackCount`
- `shuffled_index` is stored on the assignment and used by both the cron command and the `nextTrack` endpoint

### Files changed
- `app/Http/Controllers/CampaignController.php` — `deploy()` picks per-device random start
- `app/Console/Commands/ExecuteCampaigns.php` — uses `shuffled_index` instead of searching by track ID
- `app/Http/Controllers/Api/AssignmentController.php` — uses `shuffled_index` + deterministic shuffle
- `app/Models/DeviceAssignment.php` — `shuffled_index` added to fillable

---

## Feature 3: YouTube Channel Mode
Mark tracks as **channel videos** or **similar videos** from other creators. The interstitial system interleaves them naturally.

### New Campaign Fields (UI)
- **Channel URL** — YouTube channel link (shown only when platform = YouTube)
- **Track Type dropdown** per track: `Playlist` / `Channel` / `Similar`

### How it works
- Tracks are tagged with `track_type` = `playlist`, `channel_video`, or `similar_video`
- Combined with the interstitial system: set "play interstitial every N tracks" and use similar videos as interstitial content
- Campaign cards display track type icons (YT logo for channel, users icon for similar)

### Display
- Track rows show `CH` or `SIM` badges with color coding
- Campaign list shows a channel badge when `channel_url` is set
- Campaign cards show interstitial interval info

### Files changed
- `database/migrations/2026_06_10_000001_add_interstitial_and_channel_fields.php`
- `resources/views/dashboard.blade.php` — campaign cards & track list
- `resources/views/_partials/modals.blade.php` — edit campaign modal
- `resources/views/_partials/scripts.blade.php` — create & edit campaign JS

---

## Database Changes (Migration)

| Table | Column | Type | Default |
|-------|--------|------|---------|
| `campaigns` | `channel_url` | varchar(191) nullable | null |
| `campaigns` | `interstitial_every` | unsigned int nullable | null |
| `campaigns` | `interstitial_media_url` | varchar(191) nullable | null |
| `campaigns` | `interstitial_duration_seconds` | unsigned int | 120 |
| `campaign_tracks` | `track_type` | varchar(20) | 'playlist' |
| `device_assignments` | `shuffled_index` | unsigned int | 0 |
| `device_assignments` | `cycle_track_count` | unsigned int | 0 |
| `device_assignments` | `is_interstitial` | boolean | false |

## No Android/APK Changes Needed
All features are server-side only. The FCM payload is unchanged — devices just receive `play` commands with URLs as before.
