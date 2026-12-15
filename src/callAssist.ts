// SPDX-License-Identifier: AGPL-3.0-or-later
/**
 * In-call help for guests who came through the guided path (flag set by handoff(), this tab only):
 * - the three essential buttons (microphone, camera, leave) bigger and labelled in plain words;
 * - a bubble on the microphone button when they talk while muted.
 * Plain DOM + one style sheet; nothing in Talk is changed. Depends on Talk 22-25 class names
 * (audio-control-button, video-control-button, leave-call) and icon classes; when they are
 * missing, the buttons simply stay as Talk draws them.
 */
import { t } from '@nextcloud/l10n'
import { ASSIST, showBubble } from './talkHandoff.ts'

const ROOT_CLASS = 'talk-assistant-assist'
const LABEL = 'data-talk-assistant-label'

const audioButton = () => document.querySelector<HTMLButtonElement>('button.audio-control-button')
const videoButton = () => document.querySelector<HTMLButtonElement>('button.video-control-button')
const leaveButton = () => document.querySelector<HTMLButtonElement>('button.leave-call')

/** Talk draws `microphone-icon` / `video-icon` only while the device is on (verified Talk 22 and 25). */
const micOn = (button: HTMLElement) => button.querySelector('.microphone-icon') !== null
const camOn = (button: HTMLElement) => button.querySelector('.video-icon') !== null

const STYLE = `
html.${ROOT_CLASS} button.audio-control-button,
html.${ROOT_CLASS} button.video-control-button,
html.${ROOT_CLASS} button.leave-call {
	min-height: 52px !important;
	min-width: 52px !important;
	border-radius: 26px !important;
	font-size: 16px !important;
}
html.${ROOT_CLASS} button.audio-control-button .material-design-icon svg,
html.${ROOT_CLASS} button.video-control-button .material-design-icon svg,
html.${ROOT_CLASS} button.leave-call .material-design-icon svg {
	width: 26px !important;
	height: 26px !important;
}
html.${ROOT_CLASS} button.audio-control-button,
html.${ROOT_CLASS} button.video-control-button {
	background: rgba(255, 255, 255, .14) !important;
}
html.${ROOT_CLASS} button.audio-control-button[${LABEL}="off"],
html.${ROOT_CLASS} button.video-control-button[${LABEL}="off"] {
	background: #c62828 !important;
	color: #fff !important;
}
@media (min-width: 1100px) {
	/* :not(#…) outranks NcButton's own icon-only width rule */
	html.${ROOT_CLASS} button.audio-control-button[${LABEL}]:not(#talk-assistant),
	html.${ROOT_CLASS} button.video-control-button[${LABEL}]:not(#talk-assistant) {
		width: auto !important;
		max-width: none !important;
		padding-inline: 12px 16px !important;
	}
	/* Talk sizes the boxes around these buttons to one icon */
	html.${ROOT_CLASS} :has(> button.audio-control-button[${LABEL}]),
	html.${ROOT_CLASS} :has(> button.video-control-button[${LABEL}]) {
		width: auto !important;
		max-width: none !important;
		flex: none !important;
	}
	html.${ROOT_CLASS} button.audio-control-button[${LABEL}] .button-vue__wrapper,
	html.${ROOT_CLASS} button.video-control-button[${LABEL}] .button-vue__wrapper {
		width: auto !important;
		max-width: none !important;
	}
	html.${ROOT_CLASS} button.audio-control-button[${LABEL}] .button-vue__wrapper::after,
	html.${ROOT_CLASS} button.video-control-button[${LABEL}] .button-vue__wrapper::after {
		margin-inline-start: 4px;
		font-weight: bold;
		white-space: nowrap;
	}
	html.${ROOT_CLASS} button.audio-control-button[${LABEL}="on"] .button-vue__wrapper::after { content: var(--talk-assistant-mic-on); }
	html.${ROOT_CLASS} button.audio-control-button[${LABEL}="off"] .button-vue__wrapper::after { content: var(--talk-assistant-mic-off); }
	html.${ROOT_CLASS} button.video-control-button[${LABEL}="on"] .button-vue__wrapper::after { content: var(--talk-assistant-cam-on); }
	html.${ROOT_CLASS} button.video-control-button[${LABEL}="off"] .button-vue__wrapper::after { content: var(--talk-assistant-cam-off); }
}
`

/** CSS string literal for a translated label */
const css = (text: string) => JSON.stringify(text)

function skin() {
	const style = document.createElement('style')
	style.dataset.talkAssistant = 'assist'
	style.textContent = STYLE
	document.head.append(style)
	const root = document.documentElement
	root.classList.add(ROOT_CLASS)
	root.style.setProperty('--talk-assistant-mic-on', css(t('talk_assistant', 'Turn my microphone off')))
	root.style.setProperty('--talk-assistant-mic-off', css(t('talk_assistant', 'Turn my microphone on')))
	root.style.setProperty('--talk-assistant-cam-on', css(t('talk_assistant', 'Turn my camera off')))
	root.style.setProperty('--talk-assistant-cam-off', css(t('talk_assistant', 'Turn my camera on')))
}

/** Keep the state attribute in step with Talk's buttons (Talk re-renders them). */
function trackState() {
	const mark = (button: HTMLButtonElement | null, on: (b: HTMLElement) => boolean) => {
		if (!button) {
			return
		}
		const value = button.disabled ? null : on(button) ? 'on' : 'off'
		if (value === null) {
			button.removeAttribute(LABEL)
		} else if (button.getAttribute(LABEL) !== value) {
			button.setAttribute(LABEL, value)
		}
	}
	window.setInterval(() => {
		mark(audioButton(), micOn)
		mark(videoButton(), camOn)
	}, 400)
}

/** Talk's own short message when someone talks while muted (Talk 8+), found through Talk's translation */
const talkWarningShown = () => document.body.textContent?.includes(
	t('spreed', 'You seem to be talking while muted, please unmute yourself for others to hear you'),
) ?? false

/**
 * Our own check, only while the microphone is off in Talk: listen to its level locally (nothing is
 * sent), stop as soon as it is back on. Not on Safari/iPhone, where a second capture of the
 * microphone can silence Talk's own; there Talk's own warning is the signal.
 */
const ua = navigator.userAgent
const SECOND_CAPTURE_OK = !/iPad|iPhone|iPod/.test(ua) && !(/Macintosh/.test(ua) && navigator.maxTouchPoints > 1)
	&& (/Chrome\/|Chromium\/|Firefox\//.test(ua)) && !!navigator.mediaDevices?.getUserMedia

class MutedListener {
	private stream: MediaStream | null = null
	private context: AudioContext | null = null
	private timer = 0
	private loud: number[] = []
	private starting = false

	constructor(private onSpeech: () => void) {}

	async start() {
		if (this.stream || this.starting) {
			return
		}
		this.starting = true
		try {
			let deviceId: string | null = null
			try {
				deviceId = localStorage.getItem('talk_assistant.audioInputId')
			} catch {
				// default microphone
			}
			// No noise suppression or gain: a raw level, so the threshold means the same everywhere.
			// Echo cancellation stays on, so the others' voices from the speakers do not count.
			const stream = await navigator.mediaDevices.getUserMedia({
				audio: {
					...(deviceId ? { deviceId: { ideal: deviceId } } : {}),
					echoCancellation: true,
					noiseSuppression: false,
					autoGainControl: false,
				},
			})
			if (!this.starting) { // stopped meanwhile
				stream.getTracks().forEach((track) => track.stop())
				return
			}
			this.stream = stream
			this.context = new AudioContext()
			const analyser = this.context.createAnalyser()
			analyser.fftSize = 1024
			this.context.createMediaStreamSource(stream).connect(analyser)
			const samples = new Float32Array(analyser.fftSize)
			this.loud = []
			this.timer = window.setInterval(() => {
				analyser.getFloatTimeDomainData(samples)
				let sum = 0
				for (const v of samples) {
					sum += v * v
				}
				const rms = Math.sqrt(sum / samples.length)
				if (import.meta.env.DEV || (window as { talkAssistantDebug?: boolean }).talkAssistantDebug) {
					console.debug('talk_assistant: muted level', rms.toFixed(3), this.context?.state)
				}
				// Last 3 s, every 100 ms: speech in at least half of it
				this.loud.push(rms > 0.03 ? 1 : 0)
				if (this.loud.length > 30) {
					this.loud.shift()
				}
				if (this.loud.length === 30 && this.loud.reduce((a, b) => a + b, 0) >= 15) {
					this.loud = []
					this.onSpeech()
				}
			}, 100)
		} catch {
			// no permission or device busy: Talk's own warning remains
		} finally {
			this.starting = false
		}
	}

	stop() {
		this.starting = false
		window.clearInterval(this.timer)
		this.stream?.getTracks().forEach((track) => track.stop())
		this.stream = null
		this.context?.close().catch(() => {})
		this.context = null
	}
}

/**
 * Bubble on the microphone button when the guest talks while muted (our check, or Talk's own
 * warning). Clicking the bubble turns the microphone back on.
 */
function talkingWhileMuted() {
	let close: (() => void) | null = null
	let lastShown = 0
	const show = () => {
		const button = audioButton()
		if (!button || close || Date.now() - lastShown < 20_000 || micOn(button)) {
			return
		}
		lastShown = Date.now()
		const closed = showBubble(button, t('talk_assistant', 'Nobody can hear you: your microphone is off. Click here to turn it on.'), 20_000, () => {
			const now = audioButton()
			if (now && !micOn(now)) {
				now.click()
			}
		})
		close = closed
		window.setTimeout(() => {
			if (close === closed) {
				close = null
			}
		}, 20_000)
	}
	const listener = SECOND_CAPTURE_OK ? new MutedListener(show) : null
	window.setInterval(() => {
		const button = audioButton()
		const muted = !!button && !button.disabled && !micOn(button)
		if (!muted) {
			listener?.stop()
			close?.()
			close = null
			return
		}
		listener?.start()
		if (talkWarningShown()) {
			show()
		}
	}, 1000)
	window.addEventListener('pagehide', () => listener?.stop())
}

export function assistInCall(token: string) {
	let wanted: string | null = null
	try {
		wanted = sessionStorage.getItem(ASSIST)
	} catch {
		return
	}
	if (wanted !== token) {
		return
	}
	skin()
	trackState()
	talkingWhileMuted()
}
