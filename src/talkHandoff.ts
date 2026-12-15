// SPDX-License-Identifier: AGPL-3.0-or-later
/**
 * All Talk frontend internals TalkAssistant depends on. See docs/handoff-findings.md.
 * Keys verified against Talk 22-25 source (@nextcloud/browser-storage 0.5, @nextcloud/auth 2.6).
 */
import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'

const TALK = `nextcloud_per_${btoa('talk')}_`
const GUEST_NICKNAME = `nextcloud_per_${btoa('public')}_guestNickname`
// Older Talk kept the guest name in its own scope: written too, harmless on newer versions.
const GUEST_NICKNAME_LEGACY = TALK + 'guestNickname'
const START_VIDEO = 'talk_assistant.startVideo'
const SHARE_NOTICE = 'talk_assistant.shareNotice'
/** one-shot: older Talk, show a bubble on Talk's "Join call" button */
const JOIN_HINT = 'talk_assistant.joinHint'
/** {token, value}: Talk's own showMediaSettings before we switched it off, restored once in the call */
const RESTORE_SETTINGS = 'talk_assistant.restoreMediaSettings'
const OCS = { headers: { 'OCS-APIRequest': 'true' } }
/** sessionStorage, this tab only: token of the call joined through the guided path (help + skin in the call) */
export const ASSIST = 'talk_assistant.assist'

function store(key: string, value: string | null) {
	try {
		if (value === null) {
			localStorage.removeItem(key)
		} else {
			localStorage.setItem(key, value)
		}
	} catch (e) {
		console.warn('talk_assistant: storage unavailable', e)
	}
}

/**
 * Put a device first in Talk's preference list ({deviceId, groupId, kind, label}[], most preferred first).
 * Talk then picks the first listed device that is plugged in.
 */
function prefer(key: string, device?: MediaDeviceInfo) {
	if (!device) {
		return
	}
	let list: { deviceId: string }[] = []
	try {
		list = JSON.parse(localStorage.getItem(TALK + key) ?? '[]')
	} catch {
		// unreadable or blocked storage: start a fresh list
	}
	const { deviceId, groupId, kind, label } = device
	store(TALK + key, JSON.stringify([{ deviceId, groupId, kind, label }, ...list.filter((d) => d.deviceId !== deviceId)]))
}

export interface ChosenDevices {
	audioInput?: MediaDeviceInfo
	videoInput?: MediaDeviceInfo
	audioOutput?: MediaDeviceInfo
}

/** false when the room does not exist (deleted, expired or wrong link) */
export async function roomExists(token: string): Promise<boolean> {
	try {
		await axios.get(generateOcsUrl('apps/spreed/api/v4/room/{token}', { token }), OCS)
		return true
	} catch (e) {
		if ((e as { response?: { status?: number } }).response?.status === 404) {
			return false
		}
		throw e
	}
}

async function talkMajor(): Promise<number> {
	try {
		const { data } = await axios.get(generateOcsUrl('cloud/capabilities'), OCS)
		return parseInt(data.ocs.data.capabilities.spreed?.version ?? '0', 10)
	} catch {
		return 0
	}
}

/**
 * Plan A: preseed Talk's own browser storage, then open the call.
 * Talk 24+: #direct-call joins at once, but Talk forces the camera off; talk.ts turns it back on.
 * Older or unknown Talk: plain link, the user clicks Talk's "Join call" (talk.ts points at it),
 * and Talk honours videoDisabled_<token> itself.
 */
export async function handoff(token: string, { guestName, micOn, camOn = false, devices = {}, shareLink, linkCopied = false, assist = false }: {
	guestName?: string
	micOn: boolean
	camOn?: boolean
	devices?: ChosenDevices
	/** TalkAssistant link to show on Talk's page (host of an instant meeting) */
	shareLink?: string
	linkCopied?: boolean
	/** Guided guest path: bigger labelled buttons and help bubbles in the call (callAssist.ts) */
	assist?: boolean
}) {
	const direct = (await talkMajor()) >= 24
	// Global Talk flag, not per room: remember the user's own value so talk.ts can put it back
	// once this call is joined, and other Talk calls in this browser keep Talk's device check.
	let previous: string | null = null
	try {
		previous = localStorage.getItem(TALK + 'showMediaSettings')
	} catch {
		// storage blocked: nothing to restore
	}
	if (previous !== 'false') {
		store(RESTORE_SETTINGS, JSON.stringify({ token, value: previous }))
	}
	store(TALK + 'showMediaSettings', 'false')
	store(TALK + 'audioDisabled_' + token, micOn ? null : 'true')
	if (guestName) {
		store(GUEST_NICKNAME, guestName)
		store(GUEST_NICKNAME_LEGACY, guestName)
	}
	store(TALK + 'videoDisabled_' + token, camOn ? null : 'true')
	// Talk 24+ joins with the camera off when its device check is skipped; talk.ts turns it on after joining.
	// Not on older Talk: the camera already starts on there, and the hotkey would turn it off.
	store(START_VIDEO, camOn && direct ? token : null)
	store(SHARE_NOTICE, shareLink ? JSON.stringify({ token, url: shareLink, copied: linkCopied }) : null)
	prefer('audioInputPreferences', devices.audioInput)
	prefer('videoInputPreferences', devices.videoInput)
	prefer('audioOutputPreferences', devices.audioOutput)
	if (devices.audioInput) {
		store(TALK + 'audioInputId', null) // drop a previous "no microphone" choice
	}
	if (devices.videoInput) {
		store(TALK + 'videoInputId', null) // drop a previous "no camera" choice
	}
	if (devices.audioOutput) {
		store(TALK + 'audioOutputId', null)
		store(TALK + 'audioOutputDevicePreferred', 'true')
	}
	try {
		if (assist) {
			sessionStorage.setItem(ASSIST, token)
		} else {
			sessionStorage.removeItem(ASSIST)
		}
	} catch {
		// no help in the call, the rest works
	}
	// Older versions would open their device dialog on #direct-call, so they get the plain link.
	store(JOIN_HINT, direct ? null : token)
	// ?assistalk=1 tells our server-side redirect (GuestRedirectMiddleware) to let this one through.
	// Talk's own parameters that brought the guest here (e-mail invitations: email, access) are passed back.
	const query = new URLSearchParams(window.location.search)
	query.set('assistalk', '1')
	window.location.href = generateUrl('/call/{token}', { token }) + '?' + query.toString() + (direct ? '#direct-call' : '')
}

/** Talk 22-25 LocalVideoControlButton: wrapper > NcButton, .no-video-available until the camera is usable */
function cameraButton(): HTMLButtonElement | null {
	return document.querySelector<HTMLButtonElement>('.local-video-control-wrapper > button')
}

/**
 * In the call for real: Talk 19-25 shows its red "Leave call" button only then (the camera button
 * already exists in the lobby and while joining, when Talk still reads its device-check setting).
 */
function inCall(): boolean {
	return document.querySelector('button.leave-call') !== null
}

/** Calls until it returns true, every 300 ms, up to `ms`. Then `onTimeout`. */
function poll(check: () => boolean, ms: number, onTimeout?: () => void) {
	const deadline = Date.now() + ms
	const timer = window.setInterval(() => {
		if (check()) {
			window.clearInterval(timer)
		} else if (Date.now() > deadline) {
			window.clearInterval(timer)
			onTimeout?.()
		}
	}, 300)
}

/**
 * A speech bubble above a Talk button. Plain DOM, removed when the button or the bubble is clicked,
 * after `ms`, or when the button disappears. Falls back to a centred banner when there is no button.
 */
export function showBubble(target: HTMLElement | null, text: string, ms = 30_000, onClick?: () => void): () => void {
	const bubble = document.createElement('div')
	bubble.setAttribute('role', 'status')
	bubble.dataset.talkAssistantBubble = ''
	bubble.style.cssText = 'position:fixed;z-index:10001;max-width:280px;padding:14px 40px 14px 16px;border-radius:14px;'
		+ 'background:#0e6e6b;color:#fff;font-size:16px;line-height:1.4;box-shadow:0 8px 28px rgba(0,0,0,.35);'
		+ 'cursor:pointer;'
	bubble.textContent = text
	const close = document.createElement('span')
	close.textContent = '✕'
	close.setAttribute('aria-hidden', 'true')
	close.style.cssText = 'position:absolute;top:10px;right:14px;font-size:14px;opacity:.85;'
	bubble.append(close)
	const arrow = document.createElement('span')
	arrow.style.cssText = 'position:absolute;width:16px;height:16px;background:#0e6e6b;transform:rotate(45deg);'
	bubble.append(arrow)

	let raf = 0
	const remove = () => {
		cancelAnimationFrame(raf)
		bubble.remove()
		target?.removeEventListener('click', remove)
	}
	bubble.addEventListener('click', () => {
		remove()
		onClick?.()
	})
	target?.addEventListener('click', remove)
	window.setTimeout(remove, ms)

	const place = () => {
		if (target && !target.isConnected) {
			remove()
			return
		}
		const box = target?.getBoundingClientRect()
		if (box && box.width) {
			const width = bubble.offsetWidth
			const left = Math.max(8, Math.min(window.innerWidth - width - 8, box.left + box.width / 2 - width / 2))
			const above = box.top - bubble.offsetHeight - 14
			const below = above < 8 // no room above (button in the top bar): show it underneath
			bubble.style.left = left + 'px'
			bubble.style.top = (below ? box.bottom + 14 : above) + 'px'
			arrow.style.left = (box.left + box.width / 2 - left - 8) + 'px'
			arrow.style.top = below ? '-8px' : ''
			arrow.style.bottom = below ? '' : '-8px'
			arrow.style.display = ''
		} else {
			bubble.style.left = '50%'
			bubble.style.top = '80px'
			bubble.style.transform = 'translateX(-50%)'
			arrow.style.display = 'none'
		}
		raf = requestAnimationFrame(place)
	}
	document.body.append(bubble)
	place()
	return remove
}

/** Text of a Talk button (its aria-label or title change when its state changes; language-independent compare) */
function buttonState(button: HTMLElement): string {
	return (button.getAttribute('aria-label') ?? '') + '|' + (button.getAttribute('title') ?? '') + '|' + button.className
}

/**
 * Runs on Talk's own page (loaded by TalkPageListener). If the pre-join page asked for the
 * camera, press Talk's "v" hotkey once its in-call camera button is ready, then check it worked.
 * If it did not (shortcuts turned off, Talk changed), a bubble points at the camera button instead.
 */
export function startVideoInTalk(token: string) {
	let wanted: string | null = null
	try {
		wanted = localStorage.getItem(START_VIDEO)
	} catch {
		return
	}
	if (!wanted || wanted !== token) {
		return
	}
	store(START_VIDEO, null) // one-shot: a later reload keeps whatever the user chose in the call

	const askUser = () => showBubble(cameraButton(), t('talk_assistant', 'Your camera is off. Click here to turn it on.'))
	poll(() => {
		const button = cameraButton()
		if (!inCall() || !button || button.disabled || button.classList.contains('no-video-available')) {
			return false
		}
		const before = buttonState(button)
		document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'v', code: 'KeyV', bubbles: true }))
		window.setTimeout(() => {
			const now = cameraButton()
			if (now && buttonState(now) === before) {
				askUser()
			}
		}, 2500)
		return true
	}, 90_000)
}

/**
 * Runs on Talk's own page: once the user is in the call, put Talk's own "check devices before
 * joining" setting back to what it was, so their other Talk calls are not affected.
 */
export function restoreSettingsInTalk(token: string) {
	let saved: { token: string, value: string | null } | null = null
	try {
		saved = JSON.parse(localStorage.getItem(RESTORE_SETTINGS) ?? 'null')
	} catch {
		return
	}
	if (!saved || saved.token !== token) {
		return
	}
	const { value } = saved
	// Talk reads the setting when the page loads, so changing it once in the call only affects later calls.
	// Once really in the call (not when the camera button shows up: Talk may still be joining and
	// would open its device check if it read the restored value then), and a few seconds later.
	let since = 0
	poll(() => {
		if (!inCall()) {
			since = 0
			return false
		}
		since ||= Date.now()
		if (Date.now() - since < 3000) {
			return false
		}
		store(TALK + 'showMediaSettings', value)
		store(RESTORE_SETTINGS, null)
		return true
	}, 30 * 60_000)
}

/**
 * Runs on Talk's own page, older Talk only (no #direct-call): press Talk's own "Join call" button
 * for the user (the device check is already skipped). If that did not get them in, point at it.
 */
export function showJoinHintInTalk(token: string) {
	let wanted: string | null = null
	try {
		wanted = localStorage.getItem(JOIN_HINT)
	} catch {
		return
	}
	if (wanted !== token) {
		return
	}
	store(JOIN_HINT, null)
	// Talk 19-25 top bar: NcButton with the "join-call" class (verified on Talk 22).
	const joinButton = () => document.querySelector<HTMLButtonElement>('button.join-call')
	poll(() => {
		if (inCall()) {
			return true // already in the call
		}
		const button = joinButton()
		if (!button || button.disabled) {
			return false
		}
		button.click()
		window.setTimeout(() => {
			if (!inCall()) {
				showBubble(joinButton(), t('talk_assistant', 'Last step: click here to enter the meeting.'), 120_000)
			}
		}, 8000)
		return true
	}, 60_000)
}

/**
 * Runs on Talk's own page: show the TalkAssistant link (Talk's "Copy link" gives Talk's own URL).
 * The card covers Talk's "Waiting for others to join" panel and goes away with it when someone joins.
 * Plain DOM; only depends on Talk's `.empty-call-view` class (same in Talk 22-25), else a top banner.
 */
export function showShareNoticeInTalk(token: string) {
	let notice: { token: string, url: string, copied: boolean } | null = null
	try {
		notice = JSON.parse(localStorage.getItem(SHARE_NOTICE) ?? 'null')
	} catch {
		return
	}
	if (!notice || notice.token !== token) {
		return
	}
	store(SHARE_NOTICE, null)
	const url = notice.url

	const overlay = document.createElement('div')
	const card = document.createElement('div')
	card.setAttribute('role', 'status')
	card.style.cssText = 'position:relative;box-sizing:border-box;width:min(440px,calc(100% - 32px));padding:24px;text-align:start;'
		+ 'border-radius:var(--border-radius-container-large,16px);background:var(--color-main-background);color:var(--color-main-text);'
		+ 'box-shadow:0 8px 32px rgba(0,0,0,.35);display:flex;flex-direction:column;gap:12px;'

	const title = document.createElement('h2')
	title.textContent = t('talk_assistant', 'Your meeting\'s ready')
	title.style.cssText = 'margin:0;padding-inline-end:32px;font-size:20px;font-weight:bold;'

	const text = document.createElement('p')
	text.textContent = notice.copied
		? t('talk_assistant', 'The link is copied. Share it with the people you want in the meeting.')
		: t('talk_assistant', 'Share this link with the people you want in the meeting.')
	text.style.cssText = 'margin:0;color:var(--color-text-maxcontrast);'

	const row = document.createElement('div')
	row.style.cssText = 'display:flex;gap:8px;align-items:center;'
	const link = document.createElement('input')
	link.readOnly = true
	link.value = url
	link.setAttribute('aria-label', t('talk_assistant', 'Meeting link'))
	link.style.cssText = 'flex:1;min-width:0;margin:0;'
	link.addEventListener('focus', () => link.select())
	const copy = document.createElement('button')
	copy.type = 'button'
	copy.className = 'primary'
	copy.textContent = t('talk_assistant', 'Copy link')
	copy.style.cssText = 'margin:0;flex:none;'
	copy.addEventListener('click', async () => {
		try {
			await navigator.clipboard.writeText(url)
			copy.textContent = t('talk_assistant', 'Link copied')
		} catch {
			link.focus()
		}
	})
	row.append(link, copy)

	const close = document.createElement('button')
	close.type = 'button'
	close.textContent = '✕'
	close.setAttribute('aria-label', t('talk_assistant', 'Close'))
	close.style.cssText = 'position:absolute;top:12px;right:12px;margin:0;min-width:32px;min-height:32px;padding:0;'
	close.addEventListener('click', () => overlay.remove())

	card.append(title, text, row, close)
	overlay.append(card)

	const deadline = Date.now() + 15_000
	const timer = window.setInterval(() => {
		const panel = document.querySelector<HTMLElement>('.empty-call-view:not(.empty-call-view--sidebar)')
		if (panel) {
			window.clearInterval(timer)
			// Hide Talk's own panel content while the card is up (a rule, not inline styles, because Talk
			// re-renders that content). Data attributes survive Vue's class patching. Close brings it back.
			const style = document.createElement('style')
			style.textContent = '[data-talk_assistant-covered] > :not([data-talk_assistant-share]) { visibility: hidden !important; }'
			document.head.append(style)
			panel.dataset.talk_assistantCovered = ''
			overlay.dataset.talk_assistantShare = ''
			close.addEventListener('click', () => {
				delete panel.dataset.talk_assistantCovered
				style.remove()
			})
			overlay.style.cssText = 'position:absolute;inset:0;z-index:2;display:flex;align-items:center;justify-content:center;'
			panel.append(overlay)
		} else if (Date.now() > deadline) {
			window.clearInterval(timer)
			// No empty-call panel (someone already in the call, or Talk changed): show it at the top instead.
			overlay.style.cssText = 'position:fixed;left:0;right:0;top:64px;z-index:10000;display:flex;justify-content:center;'
			document.body.append(overlay)
		}
	}, 300)
}
