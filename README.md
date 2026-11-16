# QuickMeet

A Nextcloud app that puts a simple video-meeting front door on top of Nextcloud Talk. Users get one click to create a meeting, one link to share and one screen to join. Talk still runs the calls; QuickMeet only replaces the screens around them.

Status: proof of concept. The Phase 0 spike is done, plus parts of Phase 1. Read `docs/handoff-findings.md` before changing anything that touches Talk.

## What works

- **Meetings page** (`/apps/quickmeet/`):
  - **New meeting → Start an instant meeting** takes you straight into the call and copies the share link.
  - **Create a meeting for later** shows the link instead.
- **Pre-join page** (`/apps/quickmeet/m/{token}`), public with no Nextcloud chrome:
  - camera preview and mic level ring
  - mic and camera toggles, with chevrons to pick devices
  - permission nudges
  - a name field for guests
  - **Join now**, which lands the user directly in the Talk call with their name, devices and mic/camera state
- **On Talk's page:** a small helper script turns the camera on after joining. For the host of an instant meeting, it also shows a "Your meeting's ready" card with the QuickMeet link.
- **Expiry:** meetings are Talk "event" rooms, which Talk deletes after 28 days without activity.

## Requirements

- Nextcloud 32.0.9+, 33.0.3+ or 34+. Only tested on 35.0.3.
- Talk (`spreed`) installed and enabled. Only tested on Talk 25.0.8.
- PHP 8.3+ (whatever your Nextcloud needs).
- Node.js 20+ and npm, to build the frontend.

## Getting started

### 1. Build the frontend

```sh
npm ci
npm run build      # one-off build into js/ and css/
npm run dev        # or: rebuild on every change
```

### 2. Put the app into a Nextcloud instance

The app folder must be named `quickmeet`. Symlink or copy this repository into the instance's `apps/` (or `custom_apps/`) folder:

```sh
ln -s "$PWD" /path/to/nextcloud/apps/quickmeet
php /path/to/nextcloud/occ app:enable quickmeet
```

Then open `https://<your-cloud>/apps/quickmeet/`.

### No Nextcloud handy? A throwaway local one

This needs no Docker: SQLite and PHP's built-in server. On macOS, `CI=1` gets past Nextcloud's "macOS is not supported" install check. Only use this for development.

```sh
curl -LO https://download.nextcloud.com/server/releases/latest.tar.bz2
mkdir nc && tar xjf latest.tar.bz2 -C nc --strip-components=1 && cd nc
CI=1 php occ maintenance:install --database=sqlite --admin-user=admin --admin-pass=<pick-one> --data-dir="$PWD/../nc-data"
CI=1 php occ app:install spreed
CI=1 php occ config:system:set trusted_domains 1 --value=localhost:8080
ln -s /path/to/this/repo apps/quickmeet && CI=1 php occ app:enable quickmeet
CI=1 PHP_CLI_SERVER_WORKERS=8 php -d memory_limit=1G -S localhost:8080
```

- **Use `http://localhost:8080`, not your machine's IP.** Browsers only allow camera and microphone access on `localhost` or over HTTPS.
- **Expect slowness.** SQLite under `php -S` hits "database is locked" when several requests arrive at once, so pages can take a while to load.
- **Testing with more than one person:** use separate browsers or profiles. All private windows of one browser share the same storage.
- **Rate limit:** QuickMeet allows each user 20 new meetings per hour. To raise that on a dev instance:
  ```sh
  php occ config:system:set ratelimit_overwrite quickmeet.meetingapi.create user limit --type=integer --value=1000
  php occ config:system:set ratelimit_overwrite quickmeet.meetingapi.create user period --type=integer --value=3600
  ```

## Code map

| Path | What |
|---|---|
| `appinfo/info.xml` | App metadata and navigation entry. Routes are PHP attributes on the controllers. |
| `lib/Service/MeetingService.php` | **All server-side Talk calls** (`OCP\Talk\IBroker`): creates a public room with a meeting date. |
| `lib/Controller/MeetingApiController.php` | `POST /api/meetings`, rate-limited to 20 per hour per user. |
| `lib/Controller/PageController.php` | The logged-in Meetings page. |
| `lib/Controller/PublicController.php` | The public pre-join page `/m/{token}`. |
| `lib/Listener/TalkPageListener.php` | Loads `quickmeet-talk.mjs` on Talk's pages. |
| `src/talkHandoff.ts` | **All client-side Talk internals**: storage keys, direct-join URL, the in-Talk camera and share-card helpers. |
| `src/PreJoin.vue`, `src/composables/useMediaPreview.ts` | Pre-join UI, camera preview, permissions, device list, mic meter. |
| `src/Home.vue` | Meetings page. |
| `docs/handoff-findings.md` | How the Talk hand-off works, with the exact keys, versions and risks. **Read this first.** |
| `docs/test-plan-phase0.md` | Manual browser test plan. |
| `docs/spike/create-meeting.php` | Creates a meeting from the command line (spike helper). |

Rule of thumb: every Talk-specific detail lives in `MeetingService.php` (server) or `talkHandoff.ts` (client). A Talk upgrade should only touch those two files.

## How the hand-off to Talk works

Talk's own screens are skipped by preparing Talk's settings in the browser before redirecting. QuickMeet writes Talk's browser-storage keys (skip the device check, mic state, preferred devices, guest name), then opens `/call/{token}#direct-call`. That URL makes Talk 24+ join the call directly.

Talk always joins with the camera off when its device check is skipped. QuickMeet's script on Talk's page then presses Talk's own `v` shortcut to turn the camera on.

All of this relies on Talk internals rather than a public API. Re-check `docs/handoff-findings.md` against every new Talk major version.

## Data and privacy

QuickMeet stores nothing on the server. The meeting itself is an ordinary Talk conversation.

In the browser it keeps a few `localStorage` entries:
- `quickmeet.*`: guest name, mic and camera choice, device IDs
- one-shot hand-off flags
- the Talk keys listed in the findings doc

QuickMeet adds no analytics and loads nothing from external sites; everything is bundled.

## Known gaps

- **Talk 22/23:** these need an extra "Join call" click. They're handled in code but untested.
- **Skipping Talk's device check affects all Talk calls:** it's one browser-wide Talk setting, not per meeting.
- **No meetings table yet:**
  - the pre-join page can't show the meeting name to guests
  - there's no "recent meetings" list
  - there's no cleanup job for servers without `setMeetingDate`
- **No automated tests, no French translation, no CI yet.**
- **Browsers:** only Chromium has been tested. Firefox, Safari and iOS still need a pass.

## License

AGPL-3.0-or-later
