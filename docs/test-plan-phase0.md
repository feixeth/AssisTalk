# Phase 0 manual test plan

Steps to reproduce every claim in `handoff-findings.md` by hand. Each test lists what to do and what you should see.

## Setup

**Instance:** <http://localhost:8080>. Nextcloud 35.0.3, Talk 25.0.8, user `admin` with the password you set at install (`export ADMIN_PASS=...` for the curl commands below).
- It runs as `php -S` in the background. If it's down, restart it:
  ```sh
  cd /path/to/nextcloud
  CI=1 PHP_CLI_SERVER_WORKERS=8 php -d memory_limit=1G -S localhost:8080
  ```
- `localhost` counts as a secure context, so camera and mic work over plain http.
- The first-run wizard is disabled.

**Create a meeting.** Make a fresh one for each test. Easiest: log in as admin, open <http://localhost:8080/index.php/apps/talk_assistant/> and click **New meeting**. It shows the token and the link. Or use the terminal; both call `IBroker` the same way (public room, `setMeetingDate(now, now)`, admin as moderator):

```sh
NC=/path/to/nextcloud
cd $NC && CI=1 php -d memory_limit=1G /path/to/talk_assistant/docs/spike/create-meeting.php $NC 2>/dev/null | grep -E 'TOKEN|URL'
```

Below, `TOKEN` means the printed token.

**Browsers.** Every guest needs a separate, clean browser storage:
- Chrome incognito: all incognito tabs share one storage, so use one guest per incognito session.
- For a second guest at the same time, use another browser (Safari private window, Firefox private window) or a separate Chrome profile.
- The host uses a normal window, logged in as admin.

**Preseed snippet.** This is Plan A and is what the app's `talkHandoff.ts` will do. In the guest window:
1. Open <http://localhost:8080/status.php>. This just puts you on the right origin.
2. Open DevTools → Console, edit the first three lines, and paste:

```js
const T = 'TOKEN'          // meeting token
const NAME = 'Alice'       // guest name
const MIC_ON = false       // mic choice
const P = 'nextcloud_per_dGFsaw==_'                       // Talk's storage prefix (btoa('talk'))
localStorage.setItem(P + 'showMediaSettings', 'false')    // skip Talk's device check
if (MIC_ON) localStorage.removeItem(P + 'audioDisabled_' + T)
else localStorage.setItem(P + 'audioDisabled_' + T, 'true')
localStorage.setItem('nextcloud_per_cHVibGlj_guestNickname', NAME) // btoa('public')
location.href = '/index.php/call/' + T + '#direct-call'
```

**Check who is in the call.** Run this from a terminal. `inCall` = 7 means in the call with audio and video flags; 0 means connected but not in the call.

```sh
curl -s -u admin:$ADMIN_PASS -H 'OCS-APIRequest: true' -H 'Accept: application/json' \
  http://localhost:8080/ocs/v2.php/apps/spreed/api/v4/room/TOKEN/participants \
  | python3 -c "import sys,json;[print(p['attendeeId'],p['displayName'],'inCall=',p['inCall']) for p in json.load(sys.stdin)['ocs']['data']]"
```

---

## A. App scaffold

| # | Do | Expect |
|---|---|---|
| A1 | Log in as admin, open <http://localhost:8080/index.php/apps/talk_assistant/> and click **New meeting** | A "Meetings" entry appears in the app menu. Clicking shows "admin's meeting", the token and the Talk link. **Copy link** shows "Link copied". **Open in Talk** opens the room. |

## G. Real flow through the the app pre-join page (start here)

Uses the pre-join page `/apps/talk_assistant/m/{token}`; no console snippet is needed.

| # | Do | Expect |
|---|---|---|
| G1 | **Admin, instant.** On the Meetings page, click **New meeting** → **Start an instant meeting**. | **2 clicks**: admin is in the call, with no pre-join page and no Talk device dialog. The mic follows the last pre-join choice (on by default). |
| G1c | **Instant link.** Right after G1, paste the clipboard somewhere. | It holds the the app link `…/apps/talk_assistant/m/TOKEN`, not Talk's. On Talk's page, a "Your meeting's ready" card replaces Talk's "Waiting for others to join" panel. It shows the link, **Copy link** and ✕. ✕ brings Talk's panel back. The card disappears when someone joins. Talk's own blue **Copy link** still copies Talk's URL. |
| G1b | **Admin, for later.** **New meeting** → **Create a meeting for later**. | Shows the name, token and the `/m/TOKEN` link, with **Copy link** and **Join now**. **Join now** opens the pre-join page ("Joining as admin"), then the call. |
| G2 | **Guest.** Copy the link (`…/apps/talk_assistant/m/TOKEN`). Open it in a private window. | A clean page with no Nextcloud header, a "Your name" field and **Join now** disabled until a name is entered. |
| G3 | Type a name, optionally switch the mic off, then press **Join now** or Enter. | The guest lands **in the running call**. No Talk name prompt, no device dialog. The admin sees the guest's name. The mic follows the choice. The camera is off (Talk limit). |
| G2b | **Permissions: prompt.** Fresh private window (no camera or mic decision saved for localhost:8080), open the link. | The browser prompt appears. The dark tile says "Allow access to your camera and microphone… Click Allow". Mic and camera buttons show a yellow **!** badge. |
| G2c | **Allow.** Click **Allow** in the browser prompt. | Mirrored camera preview. Badges gone. The toggles turn the mic or camera off (red) and back on. Camera off shows your initial, or a person icon if no name yet. |
| G2d | **Dismiss.** In a new private window, close the prompt with ✕ instead of choosing. | "Do you want people to see and hear you in the meeting?" with **Allow microphone and camera**. Clicking it (or a badged toggle) shows the prompt again. |
| G2e | **Block.** In a new private window, click **Block** or **Don't allow**. | "Your browser is blocking your camera and microphone", a **How to allow them** section, **Try again**, and "You can still join…". Join still works; you enter with the mic off. |
| G2f | **Mic level.** With access allowed and the mic on, speak. | A green ring around the mic button grows with your voice. No ring when the mic is off. |
| G2g | **Device picker.** Click the **chevron** next to the mic (mics + speakers) or the camera (cameras). | The current device is selected. Speakers appear in Chrome/Edge only. Picking another camera or mic switches the preview within a second. |
| G2h | **Choice carries into Talk.** Pick a non-default mic, keep the mic on, join. In Talk, open the **^** next to the mic button. | Your picked mic is ticked, and the mic is on. Repeat with the mic off: you enter muted. |
| G2i | **Camera carries into Talk.** Keep the camera on, join. | In Talk, self-view is on and the camera button says "Disable video" a second or two after joining. Repeat with the camera off: it stays off. Admin's **Start an instant meeting** uses the last pre-join camera and mic choice. |
| G4 | Open `…/apps/talk_assistant/m/zzzzzzzz`. | "This meeting has ended or the link is wrong". Logged-in users also get **Back to home**. |
| G5 | Reopen the link in the same private window. | The name is prefilled. |

Known with this local setup: pages and Talk can take 5–20 s to load, because SQLite under `php -S` hits "database is locked". Also, the two tiles may show a spinner or "muted" on the *remote* side, because the media connection between two browsers on one machine without TURN or HPB is unreliable. Server-side `inCall=7` is the hand-off signal.

## B. Baseline: Talk without the app

This shows what the app is trying to remove.

| # | Do | Expect |
|---|---|---|
| B1 | Create a meeting. In a clean guest window, open `http://localhost:8080/index.php/call/TOKEN` directly, without the snippet. | Talk asks for a name, and/or shows its device-check dialog before joining. Joining takes several clicks. |

## C. Plan A hand-off (the main result)

| # | Do | Expect |
|---|---|---|
| C1 | **Guest, empty meeting.** Fresh meeting. Clean guest window. Run the snippet with `NAME='Alice'`, `MIC_ON=false`. | You land **in the call** ("Waiting for others to join…"). **No name prompt, no device-check dialog.** Mic button is off. **Camera is off** (expected limit: Talk forces it off). Chat says "Alice (guest) started a call". Participants check: `Alice inCall= 7`. |
| C2 | **Guest joins a running call.** Keep C1 in its call. In a *second* clean browser, run the snippet with the same token, `NAME='Bob'`, `MIC_ON=true`. | Bob goes straight into the call. No dialog. Mic is on. Alice and Bob see each other's tiles. Chat says "Bob (guest) joined the call". |
| C3 | **Camera limit (snippet only; the pre-join page works around it, see G2i).** In C1 or C2, before redirecting, also run `localStorage.removeItem(P+'videoDisabled_'+T)` (meaning "camera on"). | The camera still starts **off**. Turning it on in the call works. This confirms the source finding (`useJoinCall.ts`: `if (!showMediaSettings \|\| directCall) videoOn = false`). |
| C4 | **Phone width.** Clean guest window resized to about 400px wide (or DevTools device toolbar, *then reload*). Run the snippet with `NAME='Dave'`. | In the call, mobile layout, no dialogs. Participants check shows `Dave`, not "Guest", so the name reached the server even with the sidebar closed. |
| C5 | **Logged-in host.** Fresh meeting. In the admin window, on any Nextcloud page, run the snippet but skip the nickname line (or leave it; it's ignored for users). | Admin lands directly in the call with no device check. |
| C6 | **Real phone (optional).** Not reachable from the phone over plain http (not a secure context). Skip for now. Covered by Phase 1 on a real HTTPS instance. | |

## D. Plan B (rejected): shows the duplicate-guest problem

| # | Do | Expect |
|---|---|---|
| D1 | Fresh meeting, clean guest window on `/status.php`. In the console, *before* the snippet, run the code below. Then run the snippet with `NAME='Eve'`. Then run the participants check. | Both calls return `200 200`. The participants check lists **Eve twice**, with different `attendeeId`s: one `inCall= 0` (the app's pre-join session) and one `inCall= 7`. The stale row disappears after a few minutes. That's why Plan B is dropped. |

D1 console code:

```js
const T = 'TOKEN', h = {'OCS-APIRequest':'true','Accept':'application/json','Content-Type':'application/json'}
const a = await fetch(`/ocs/v2.php/apps/spreed/api/v4/room/${T}/participants/active`, {method:'POST', headers:h, body:'{}'})
const b = await fetch(`/ocs/v2.php/apps/spreed/api/v1/guest/${T}/name`, {method:'POST', headers:h, body:JSON.stringify({displayName:'Eve'})})
console.log(a.status, b.status)
```

## E. Server and API facts

Run these from a terminal. Replace `TOKEN`.

```sh
H=(-H 'OCS-APIRequest: true' -H 'Accept: application/json')
```

| # | Command | Expect |
|---|---|---|
| E1 | `curl -s "${H[@]}" http://localhost:8080/ocs/v2.php/apps/spreed/api/v4/room/TOKEN` (no login, so you're a guest) | `"name":""`, `"displayName":""`, `"objectType":""`. The guest can't see the meeting name. Run it while C1 is in progress: `"hasCall":false` anyway. |
| E2 | Same with `-u admin:$ADMIN_PASS` | `"name":"admin's meeting"`, `"objectType":"event"`, `"objectId":"<ts>#<ts>"`, `"participantType":2` (moderator, not owner 1), `"canDeleteConversation":true` |
| E3 | `curl -s -o /dev/null -w '%{http_code}\n' "${H[@]}" http://localhost:8080/ocs/v2.php/apps/spreed/api/v4/room/zzzzzzzz` | `404` |
| E4 | Rename: `curl -s -u admin:$ADMIN_PASS -X PUT "${H[@]}" -H 'Content-Type: application/json' -d '{"roomName":"x"}' http://localhost:8080/ocs/v2.php/apps/spreed/api/v4/room/TOKEN` | `400`, `{"error":"event"}`. Meeting rooms can't be renamed. |
| E5 | `cd $NC && CI=1 php occ config:app:get spreed retention_event_rooms` | Prints nothing (exit code 1), which means the default of 28 days. Expiry happens 28 days after both last activity and the meeting end. |
| E6 | Delete: `cd $NC && CI=1 php occ talk:room:delete TOKEN`, then E3 with that token | `404`. This is the "meeting not found" path. (the app will call `IBroker::deleteConversation`; `occ` is only a shortcut for the test.) |

## F. Side effect to observe

| # | Do | Expect |
|---|---|---|
| F1 | After C5, as admin, open Talk normally (<http://localhost:8080/index.php/apps/spreed/>), pick any conversation and click **Start call**. | **No device check** here either. `showMediaSettings=false` applies to the whole browser, not one room. Reset it in the console: `localStorage.removeItem('nextcloud_per_dGFsaw==_showMediaSettings')` |

## Not covered here

These are blocked by the local setup and belong to Phase 1 on a real HTTPS instance:
- Talk 22–24 at runtime
- Firefox and Safari behaviour beyond a smoke test
- iOS
- The high-performance backend (HPB)
- Lobby
- Password-protected rooms
- The recording-consent dialog
