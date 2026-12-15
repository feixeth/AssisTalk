# Phase 0 findings: Talk integration and hand-off

Tested on 2026-11-16 against **Nextcloud 35.0.3 + Talk (spreed) 25.0.8**, a throwaway instance
(SQLite, `php -S localhost:8080`, internal signaling, no HPB) and Chromium 155 with fake media devices.
Source was also read for Talk 22.0.20 / 23.0.14 / 24.0.8 (NC 32 / 33 / 34). Those were **not** run.

## Verdict

**Plan A works on Talk 24+ (NC 34+), with one limit: the camera always starts off.**
Plan B isn't needed and causes harm. Talk 22/23 need a different variant (see the version map).

| Acceptance criterion | Talk 25 result |
|---|---|
| Guest lands in call, no second name prompt | ✅ runtime-verified (desktop and 400px wide) |
| No second device check | ✅ runtime-verified |
| Mic on/off carries over | ✅ runtime-verified |
| Cam on/off carries over | ❌ **Talk forces the camera off** whenever its device dialog is skipped |
| Guest joining an already-running call | ✅ no forced dialog (runtime-verified) |
| Logged-in host joins directly | ✅ (`inCall=7` on the server) |

## Server: `OCP\Talk\IBroker` (NC 35 source, runtime-verified)

```php
$broker->hasBackend(): bool
$broker->newConversationOptions(): IConversationOptions            // throws NoBackendException
$options->setPublic(bool $isPublic = true): self
$options->setMeetingDate(DateTimeInterface $start, DateTimeInterface $end): self  // TWO args; @since 32.0.9 / 33.0.3 / 34.0.0
$broker->createConversation(string $name, IUser[] $moderators, ?IConversationOptions $options): IConversation
$conversation->getId(): string            // = the Talk room token (e.g. "uachiyzf")
$conversation->getAbsoluteUrl(): string   // .../index.php/call/{token}
$broker->deleteConversation(string $id): void                      // @since 26; id = token
$broker->isAllowedToCreateConversations(): bool                    // @since 34 only, so feature-detect
$broker->isEnabledForUser(): bool                                  // @since 34 only, so feature-detect
```

Things that surprised me:

- **The creator becomes a moderator (participantType 2), not the owner.** They can still delete the room (`canDeleteConversation: true`).
- **`setMeetingDate` turns the room into `objectType: "event"`**, with `objectId = "<start>#<end>"`.
  - **Event rooms can't be renamed** (`PUT /room/{token}` → 400 `{"error":"event"}`) or have a description set. The spec said "the host can rename it in Talk"; that's false for these rooms.
  - Expiry runs in `ExpireObjectRooms` (hourly). A room is deleted when `last_activity` **and** the end time are both older than `retention_event_rooms` days (default **28**, Talk app config) and no call is active. So the expiry date moves with activity, and there's no exact `expiresAt` to show. Suggestion: show "Link stops working after 4 weeks of inactivity", or nothing.
- Talk also has an `objectType: "instant_meeting"` (used by its dashboard "start meeting now", retention `retention_instant_meetings`, default **1 day**). It **can't be reached through `IBroker`**. Not needed, just for awareness.
- There's **no broker method to look up a room by token** (§5.2 option 1 doesn't exist).
- **A guest who hasn't joined gets a stripped room from `GET /room/{token}`:** `name: ""`, `displayName: ""`, `objectType: ""`, `hasCall: false` even while a call is running. Unknown token → 404. Consequences:
  - The pre-join page **must take the meeting name from our `talk_assistant_meetings` table** (§5.2 option 2). Talk's API can't provide it to guests.
  - **§5.3 "a call is in progress" can't be done for guests** without joining first. Drop it, or do it server-side later if Talk gets an API for it.

## Client: Talk's browser storage (same in Talk 22–25 per source)

Talk uses `@nextcloud/browser-storage` 0.5.0 `getBuilder('talk').persist()`, so localStorage keys are
`nextcloud_per_${btoa('talk')}_<key>` = **`nextcloud_per_dGFsaw==_<key>`**.
The guest nickname comes from `@nextcloud/auth` 2.6.0: **`nextcloud_per_cHVibGlj_guestNickname`** (`btoa('public')`).

| Purpose | Key (after prefix) | Value |
|---|---|---|
| Skip Talk's device-check dialog | `showMediaSettings` | `'false'` |
| Mic off for this room | `audioDisabled_<token>` | `'true'` (remove the key for "on") |
| Cam off for this room | `videoDisabled_<token>` | `'true'`. Only honoured on Talk 22/23; see below |
| Chosen devices | `audioInputPreferences`, `videoInputPreferences` | JSON array of `{deviceId, groupId, kind, label}`, **most preferred first**. Talk picks the first entry that's plugged in. (`audioInputId`/`videoInputId` are only used to store the "none" sentinel.) |
| Guest name | `nextcloud_per_cHVibGlj_guestNickname` | plain string |

## How the hand-off works on Talk 25 (from source, confirmed at runtime)

1. `/call/{token}#direct-call` → `MainView.handleDirectCall()`. If `showMediaSettings` is false, there's no recording warning or consent, and the room isn't a phone room, it waits for the conversation join and then calls `joinCall(token, { directCall: true })`. **This is the direct-join URL.**
2. `useJoinCall.ts`: `if (!showMediaSettings || directCall) options.videoOn = false`. **This is why the camera is always off.** The mic follows `audioDisabled_<token>` (unless the user's "start without media" setting is on, which turns it off).
3. Guest name: `SetGuestUsername.vue` reads the stored nickname, sets it locally and POSTs `guest/{token}/name` after `joined-conversation`. It's mounted in the right sidebar's **Details** tab, which is mounted on load at desktop and at 400px width (verified: names "Carol" and "Dave" reached the server).
4. Not covered: if **recording consent** is required or a recording is running, Talk always shows its dialog. That's fine; it's a legal prompt.

## Camera workaround (added after Phase 0)

The pre-join page stores a one-shot `talk_assistant.startVideo = <token>` flag when the camera is on.
`TalkPageListener` loads `talk_assistant-talk.mjs` on every Talk page (`BeforeTemplateRenderedEvent`, app `spreed`).
The script is a no-op unless the flag matches the `/call/{token}` being opened. If it matches, it waits until
`.local-video-control-wrapper > button` exists without `no-video-available`, then dispatches a `v` keydown.
That's Talk's own camera hotkey (`useHotKey('v', toggleVideo)` in `LocalVideoControlButton.vue`).

- Language-independent. It breaks if Talk renames that class or drops the hotkey.
- Does nothing if the user turned off keyboard shortcuts in Nextcloud's accessibility settings.

## In the call for real (0.5.0)

The camera button (`.local-video-control-wrapper > button`) already exists while Talk is still joining. Two things must wait for Talk's red "Leave call" button (`button.leave-call`, Talk 19–25), which only exists in the call:

- **Restoring `showMediaSettings`**: if Talk reads the restored value while still joining, it opens its "Check devices" dialog in the call. Restored 3 s after `button.leave-call` appears.
- **Pressing `v`** to start the camera: Talk's `toggleVideo()` opens the same dialog when video is not yet allowed or available.

Both were seen on a slow test run before the fix, never after (3/3 runs on Talk 25, Talk 22).

## In-call help (0.5.0, `callAssist.ts`)

- Buttons: `button.audio-control-button`, `button.video-control-button`, `button.leave-call` (Talk 22 and 25). On state: the button contains `.microphone-icon` / `.video-icon` only while the device is on.
- NcButton fixes icon-only widths with `.button-vue:has(.button-vue__text:empty):not(.button-vue--wide)`; the skin outranks it with `:not(#talk-assistant)`, and widens Talk's wrapper boxes with `:has(> button…)`.
- Talk's own "talking while muted" warning (`SpeakingWhileMutedWarner`, popover on the microphone button) only fires on a new start of speech after 3 s. It could not be triggered with Chrome's fake devices (Chrome refuses `--use-file-for-fake-audio-capture` files here), so our own level check carries the feature on Chromium/Firefox. Tested by giving our listener a synthetic voice.
- A second `getUserMedia` of the same microphone with echo cancellation on works in Chrome while Talk's track is disabled (level measured); with echo cancellation off Chrome returned silence, so it stays on.

## Where meeting links come from (0.6.0, read from Calendar 6.6/6.7 and Talk 22/25 source)

- Calendar "Add Talk conversation", new public conversation: Talk `POST room` with `objectType: event`. Appointment bookings (`AppointmentBookedListener`) and meeting proposals (`ProposalService`) also use `IBroker` with `setMeetingDate()` / `event` rooms.
- Calendar "Add Talk conversation", existing conversation: the picker lists group and public conversations **except** event rooms, and only writes the link into `LOCATION`. The room stays a plain one (`objectType ''`).
- Talk "Schedule a meeting" (`POST room/{token}/meeting`): creates the event through `ICreateFromString` with the link in `LOCATION`; the room is not changed.
- CalDAV clients: whatever the user pastes, usually in `LOCATION` or `DESCRIPTION`.

All of them end up in `CalDavBackend`, which dispatches `OCP\Calendar\Events\CalendarObject*Event` (NC 32+; the same names in `OCA\DAV\Events` on NC 30-31). The listener matches them by name, parses the ICS with Sabre VObject and keeps public rooms of this server only. Checked on NC 35 and 32: CalDAV PUT, update, private event, recurring event, delete, re-scan, and Talk's "Schedule a meeting".

## Call bar skin (0.6.0)

Same markup in Talk 22 and 25: `.bottom-bar` > `.bottom-bar-call-controls` > `.buttons-bar` > `.local-audio-control-wrapper` / `.local-video-control-wrapper` (main button + `.audio-selector-button` / `.video-selector-button` chevron), round buttons, `.reaction`, and `.bottom-bar-options` > `button.leave-call`. `.bottom-bar` has `overflow: hidden`, so labels that do not fit are cut: `fitBar()` tries levels 0-3 (`data-talk-assistant-fit` on `<html>`) synchronously whenever the bar width, the viewport, the on/off state or the button count changes. Below ~430 px Talk itself moves extra buttons into its "…" menu.

## Why Plan B is dropped

Calling `POST /room/{token}/participants/active` and `POST /guest/{token}/name` from the app did set the name, but
Talk's page then created a **second guest attendee** (different `attendeeId`), so the guest showed up twice in the
participant list until the stale session expired. The real attendee got its name from the stored
nickname anyway (step 3). Plan B adds nothing and does harm. No `409` was seen, because the pre-join session was never in the call.

## Version map for `talkHandoff.ts`

Read from `/ocs/v2.php/cloud/capabilities` → `spreed.version`.

| Talk major (NC) | Strategy | Notes |
|---|---|---|
| ≥ 24 (NC 34+) | Plan A + `#direct-call` | runtime-verified on 25. Camera starts off |
| 22, 23 (NC 32, 33) | `#direct-call` **always opens Talk's dialog** in these versions (`emit('talk:media-settings:show')`). Alternative: Plan A **without** the hash, so the user lands in the conversation and clicks Talk's **Join call** (one extra click; source says cam and mic both carry via `*Disabled_<token>`) | source-only, not run |
| unknown | Plan C | |

## Side effect to accept or mitigate

`showMediaSettings` is **one browser-wide flag**, not per room. Setting it to `false` also skips the device check for
every other Talk call in that browser, including a logged-in user's normal Talk calls. the app can't restore it after
the redirect. Options: accept it and document it; only set it for guests; or restore it later through the Phase 3 injection.

## Not tested

Firefox / Safari / iOS, Talk 22–24 at runtime, HPB, lobby, password-protected rooms, the recording-consent path.

## Screenshots

- `img/a1-guest-nocall.png`: guest "Alice" goes straight into an empty call. Mic off (preseeded), cam off (forced).
- `img/a2-guest-callrunning.png`: guest "Bob" joins a running call with no dialog.
- `img/a3-planA-only-settled.png`: Plan A only, guest "Carol": name reaches the server, mic off.
- `img/a4-mobile.png`: 400px-wide window, guest "Dave", same result.
