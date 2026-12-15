# AssisTalk (Talk Assistant)

A Nextcloud app that guides people into Nextcloud Talk meetings, step by step, for users who are not comfortable with computers. Talk still runs the calls; AssisTalk only replaces the screens around them.

App id: `talk_assistant`. Licence: AGPL-3.0-or-later. Built on the QuickMeet proof of concept (first commit of this repository).

## What it does

- **Meetings page** (`/apps/talk_assistant/`, signed-in users)
  - **Start an instant meeting**: straight into the call, the share link is copied.
  - **Create a meeting for later**: title and date shown to guests, optional **permanent link** for recurring meetings.
  - Hidden when the Talk admin settings do not allow the user to use Talk or create conversations.
  - **Your coming meetings**: those created here and those found in the user's calendars (any event whose location, description or URL holds a public Talk link), each with an **Invitation** button.
- **Ready-to-send invitation** (owner or moderators of the conversation), built in the browser:
  - **the message**, "click this link, a page will guide you", with the date, the link and the equipment test link, to copy into an e-mail or into the description of the Calendar event (so it goes out with the Calendar's own invitation);
  - **a QR code** (image), for phones and printed letters;
  - **a one-page PDF guide**: title, date, organizer, QR code and link, how to join in 4 steps, the test link, the 3 buttons to remember. jsPDF, loaded only when the PDF is made.
- **Guest path** (`/apps/talk_assistant/m/{token}`, public, no Nextcloud chrome), three steps:
  1. **Welcome**: meeting title, organizer, date, and the guest's name. **Who is already there**, refreshed every 20 s: "The meeting has started: Ms Martin is waiting for you", "…and 2 other people are there", or "Nobody has arrived yet, you can go in and wait"; a note when Talk's lobby is on. Hosts (owner, moderators) are named, other participants only counted.
  2. **Microphone and camera on one screen**: what the browser is about to ask is explained first (skipped when the browser already allows it), then camera preview, microphone level bar, device lists, "Can you see yourself, and does the bar move?".
     Help pages: **"I clicked Block by mistake"** with instructions for the guest's own browser (Chrome/Edge, Firefox, Safari, iPhone, Android), the operating system blocking the browser (macOS, Windows), device busy, no device. There is always a way to join without microphone or camera.
  3. **Ready**: summary, who is already there, microphone and camera on or off on arrival, the three buttons to remember.
- **Equipment test** (`/apps/talk_assistant/test`, public): the same steps without a meeting, to send the day before. The name and devices are remembered for the day. One link for all meetings, shown on the Meetings page and in the admin settings.
- **Plain Talk links** (`/call/{token}`), such as the one the **Calendar** adds with "Add Talk conversation": guests who open them go through the same guided path first. Admins choose which links in *Administration > Talk > AssisTalk*:
  - **Meetings** (default): public conversations created by the Calendar, by AssisTalk or as Talk instant meetings, **and any public conversation whose link is in a calendar event**;
  - **All public conversations**;
  - **Only AssisTalk links** (off).

  Signed-in users, private conversations and Talk's other pages are never redirected. Talk's e-mail invitation parameters are kept.

  Where meeting links come from, and how each is covered in the default mode:

  | Link created by | Talk room | Covered because |
  |---|---|---|
  | Calendar, "Add Talk conversation" → new public conversation | `event` | room type |
  | Calendar appointments (booking pages) | `event` | room type |
  | Calendar meeting proposals | `event` | room type |
  | Talk / AssisTalk instant meeting | `instant_meeting` | room type |
  | AssisTalk "meeting for later" (dated or permanent) | `event` or plain | AssisTalk's table |
  | Calendar, "Add Talk conversation" → **existing** conversation | plain public | link found in the event |
  | Talk, "Schedule a meeting" in a conversation | plain public | link found in the event |
  | Link pasted into an event (Thunderbird, Outlook, phone… over CalDAV) | plain public | link found in the event |
  | Link copied from Talk and sent by hand, never in a calendar | plain public | only with "All public conversations" |

  Calendar events are read when they are created, changed, moved, deleted or restored (`CalendarObject*Event`), and once for existing events after install or upgrade (background job, or `occ talk_assistant:scan-calendars`). Nothing is ever written to a calendar.
- **Your organisation** (*Administration > Talk*, "AssisTalk: your organisation"): name, colour and logo (PNG or JPEG, 1 MB) shown to guests on the guided pages, in the invitation text (signature) and on the PDF guide (header band, logo, footer). Left empty, Nextcloud's own name and colour (Theming) are used.
- **Signed-in users** opening a link get a quick single screen (Meet style) instead.
- **In Talk**: the guest lands in the call with their name and devices, without Talk's own device dialog; the camera is turned on if they asked for it. Talk's own "check devices" setting is restored once in the call, so other Talk calls are unaffected.
- **In the call, for guests who came through the guided path** (this browser tab only):
  - one look for the whole call bar: every control the same height on the same background, microphone and camera as one pill with their device menu attached, labelled in plain words ("Turn my microphone off", "Turn my microphone on"…) and red while off, Talk's red leave button at the same height. Labels are shown whenever the bar has room (checked live: window, chat sidebar, on/off text), then the bar steps down to tighter buttons, icons only, and phone size. CSS only, Talk is not changed;
  - **talking while muted**: a bubble on the microphone button ("Nobody can hear you… Click here to turn it on"); clicking it unmutes. Chrome, Edge and Firefox: the page listens to the microphone level locally while it is muted (nothing is sent or recorded) and stops when it is back on. Safari and iPhone: Talk's own warning is used instead, because a second microphone capture there can silence Talk's.

French translation included (`l10n/fr.*`, regenerated by `tools/gen_l10n_fr.py`).

## Compatibility

Nextcloud 30 to 36 with Talk. Runtime-tested with Chromium (fake devices) on:

| Nextcloud / Talk | Hand-off |
|---|---|
| 35 / Talk 25.0.8 | `#direct-call`: straight into the call |
| 32 / Talk 22.0.20 | plain link; the app presses Talk's "Join call" button itself |

Calendar redirect checked with Calendar 6.7.1 (NC 35) and 6.6.7 (NC 32), which mark their Talk conversations as meetings (`event`). With an older Calendar, choose "All public conversations".

In-call skin and talking-while-muted bubble checked on both. Unknown Talk versions get the plain link, which always works. Not yet tested: Firefox, Safari, iOS, Android, the high-performance backend, lobby, password-protected rooms.

## Build and install

```sh
npm ci
npm run build
```

Copy or symlink the folder as `talk_assistant` into the instance's `apps/` (or `custom_apps/`) folder, then:

```sh
php occ app:enable talk_assistant
```

### Local development

```sh
docker compose -f docker-compose.dev.yml -p ta35 up -d
NC_VERSION=32 NC_PORT=8091 docker compose -f docker-compose.dev.yml -p ta32 up -d
```

Then install Talk in the container (`php occ app:install spreed`, as `www-data`; `chown www-data custom_apps` first) and enable the app. Use `localhost`: browsers only allow camera and microphone on `localhost` or HTTPS.

## Code map

| Path | What |
|---|---|
| `lib/Service/MeetingService.php` | **All server-side Talk calls** (`OCP\Talk\IBroker`), permission checks, the meetings table. |
| `lib/Controller/*` | Meetings API (rate-limited), Meetings page, public guest page. |
| `lib/Middleware/GuestRedirectMiddleware.php` | Sends guests from Talk's `/call/{token}` page to the guided path (`GuestRedirect` decides which rooms, `TalkRooms` reads Talk's tables read-only). `?assistalk=1` marks our own hand-off. |
| `lib/Settings/Admin.php`, `src/AdminSettings.vue` | The admin setting, in Talk's admin section. |
| `lib/Listener/TalkPageListener.php` | Loads the small helper script on Talk's pages (does nothing without a hand-off flag). |
| `lib/Listener/CleanupListener.php` | Deletes rows when Talk deletes the room or the user is deleted. |
| `lib/Listener/CalendarListener.php`, `lib/Service/CalendarLinks.php` | Public Talk links found in calendar events (redirect, date on the welcome page, coming meetings). |
| `lib/Service/MeetingDirectory.php` | One view of a meeting whatever made its link: welcome page details, coming meetings, who may prepare an invitation. |
| `lib/Service/Branding.php`, `lib/Controller/BrandingController.php`, `src/brand.ts` | The organisation shown to guests; the logo is served publicly at `/apps/talk_assistant/branding/logo`. |
| `src/invitation.ts`, `src/InvitationDialog.vue` | Invitation text, QR code (`qrcode-generator`), one-page PDF (`jspdf`). |
| `src/callAssist.ts` | In-call skin and the talking-while-muted bubble (guests from the guided path only). |
| `src/talkHandoff.ts` | **All client-side Talk internals**: storage keys, direct join, camera, bubbles, restoring Talk's setting. |
| `src/GuestJoin.vue` | Guided guest path. |
| `src/PreJoin.vue` | Quick screen for signed-in users. |
| `src/composables/useMediaPreview.ts` | Permissions, devices, microphone level. |
| `docs/handoff-findings.md` | How the hand-off to Talk works, keys and versions. **Read before touching Talk-related code.** |

Rule: the app must never break Talk. Every Talk internal it relies on has a fallback, and all of them live in `MeetingService.php`, `TalkRooms.php` (fails closed: on any doubt the guest stays in Talk) and `talkHandoff.ts`.

## Data and privacy

Two tables.
- `talk_assistant_meetings`: Talk token, title, organizer user id, optional start and end. The organizer's name is looked up when shown, never copied.
- `talk_assistant_cal_links`: for calendar events holding a public Talk link of this server, the token, calendar id, event file name, calendar owner, and the event's title, start and end. For **private or confidential** events the title and times are not stored, and guests only see the Talk conversation name. Recurring events show no date to guests.

Rows are deleted with the Talk room, the event or the user. App settings: `guest_redirect`, and `brand_name`, `brand_color`, `brand_logo_*`; the logo file is in the app's data folder (`appdata_…/talk_assistant/branding/logo`), checked to be a real PNG or JPEG, and served with `nosniff`. For other Talk meetings, the guest page shows the Talk conversation name and owner, which any guest with the link sees in Talk anyway. Invitations (text, QR code, PDF) are made in the organizer's browser and not stored. The public `…/api/m/{token}/presence` endpoint (rate-limited, public conversations only) returns whether a call is running, host names and a count, read from Talk's tables; nothing is stored. While a guided guest is muted in a call (Chrome, Edge, Firefox), the page measures the microphone level in the browser only. In the browser, a few `localStorage` entries (`talk_assistant.*`, and Talk's own keys listed in the findings doc). No analytics, nothing loaded from external sites.
