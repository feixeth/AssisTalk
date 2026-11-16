// SPDX-License-Identifier: AGPL-3.0-or-later
/**
 * All Talk frontend internals QuickMeet depends on. See docs/handoff-findings.md.
 * Keys verified against Talk 22-25 source (@nextcloud/browser-storage 0.5, @nextcloud/auth 2.6).
 */
import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'

const TALK = `nextcloud_per_${btoa('talk')}_`
const GUEST_NICKNAME = `nextcloud_per_${btoa('public')}_guestNickname`
const START_VIDEO = 'quickmeet.startVideo'
const SHARE_NOTICE = 'quickmeet.shareNotice'
const OCS = { headers: { 'OCS-APIRequest': 'true' } }

function store(key: string, value: string | null) {
	try {
		if (value === null) {
			localStorage.removeItem(key)
		} else {
			localStorage.setItem(key, value)
		}
	} catch (e) {
		console.warn('quickmeet: storage unavailable', e)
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
 * ponytail: camera always starts off on Talk 24+ (Talk forces it when the device check is skipped).
 */
export async function handoff(token: string, { guestName, micOn, camOn = false, devices = {}, shareLink, linkCopied = false }: {
	guestName?: string
	micOn: boolean
	camOn?: boolean
	devices?: ChosenDevices
	/** QuickMeet link to show on Talk's page (host of an instant meeting) */
	shareLink?: string
	linkCopied?: boolean
}) {
	// Global Talk flag, not per room: also skips the device check for other Talk calls in this browser.
	store(TALK + 'showMediaSettings', 'false')
	store(TALK + 'audioDisabled_' + token, micOn ? null : 'true')
	if (guestName) {
		store(GUEST_NICKNAME, guestName)
	}
	// Talk joins with the camera off when its device check is skipped; talk.ts turns it on after joining.
	store(START_VIDEO, camOn ? token : null)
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
	// Talk 24+ joins the call on #direct-call; 22/23 would open its device dialog instead,
	// so there the user lands in the conversation and clicks Talk's "Join call".
	const hash = (await talkMajor()) >= 24 ? '#direct-call' : ''
	window.location.href = generateUrl('/call/{token}', { token }) + hash
}

/**
 * Runs on Talk's own page (loaded by TalkPageListener). If the pre-join page asked for the
 * camera, press Talk's "v" hotkey once its in-call camera button is ready.
 * ponytail: drives Talk through its keyboard shortcut (language-independent); does nothing if
 * the user disabled keyboard shortcuts in Nextcloud's accessibility settings.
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

	const deadline = Date.now() + 60_000
	const timer = window.setInterval(() => {
		// Talk 25 LocalVideoControlButton: wrapper > NcButton, with .no-video-available until the camera is usable
		const button = document.querySelector<HTMLButtonElement>('.local-video-control-wrapper > button')
		if (button && !button.disabled && !button.classList.contains('no-video-available')) {
			window.clearInterval(timer)
			document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'v', code: 'KeyV', bubbles: true }))
		} else if (Date.now() > deadline) {
			window.clearInterval(timer)
		}
	}, 300)
}

/**
 * Runs on Talk's own page: show the QuickMeet link (Talk's "Copy link" gives Talk's own URL).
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
	title.textContent = t('quickmeet', 'Your meeting\'s ready')
	title.style.cssText = 'margin:0;padding-inline-end:32px;font-size:20px;font-weight:bold;'

	const text = document.createElement('p')
	text.textContent = notice.copied
		? t('quickmeet', 'The link is copied. Share it with the people you want in the meeting.')
		: t('quickmeet', 'Share this link with the people you want in the meeting.')
	text.style.cssText = 'margin:0;color:var(--color-text-maxcontrast);'

	const row = document.createElement('div')
	row.style.cssText = 'display:flex;gap:8px;align-items:center;'
	const link = document.createElement('input')
	link.readOnly = true
	link.value = url
	link.setAttribute('aria-label', t('quickmeet', 'Meeting link'))
	link.style.cssText = 'flex:1;min-width:0;margin:0;'
	link.addEventListener('focus', () => link.select())
	const copy = document.createElement('button')
	copy.type = 'button'
	copy.className = 'primary'
	copy.textContent = t('quickmeet', 'Copy link')
	copy.style.cssText = 'margin:0;flex:none;'
	copy.addEventListener('click', async () => {
		try {
			await navigator.clipboard.writeText(url)
			copy.textContent = t('quickmeet', 'Link copied')
		} catch {
			link.focus()
		}
	})
	row.append(link, copy)

	const close = document.createElement('button')
	close.type = 'button'
	close.textContent = '✕'
	close.setAttribute('aria-label', t('quickmeet', 'Close'))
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
			style.textContent = '[data-quickmeet-covered] > :not([data-quickmeet-share]) { visibility: hidden !important; }'
			document.head.append(style)
			panel.dataset.quickmeetCovered = ''
			overlay.dataset.quickmeetShare = ''
			close.addEventListener('click', () => {
				delete panel.dataset.quickmeetCovered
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
