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

/*
 * One look for the whole call bar: every control 48 px high on the same translucent background,
 * round icon buttons, microphone and camera as one pill with their device menu attached, red when
 * off, Talk's red leave button at the same height. `:not(#talk-assistant)` outranks NcButton's
 * own size rules without touching Talk's markup.
 */
const R = `html.${ROOT_CLASS}`
const N = ':not(#talk-assistant)'
const BAR = `${R} .bottom-bar`
const MAIN = `button.audio-control-button${N}, ${BAR} button.video-control-button${N}`
const PILL = '.local-audio-control-wrapper, .local-video-control-wrapper'
const FIT = 'data-talk-assistant-fit'
const STYLE = `
${R} { --ta-h: 48px; --ta-bg: rgba(255, 255, 255, .13); --ta-bg-hover: rgba(255, 255, 255, .24); --ta-off: #c62828; --ta-off-hover: #b71c1c; }
${BAR} { gap: 10px; }
${BAR} .bottom-bar-call-controls, ${BAR} .buttons-bar { gap: 10px !important; align-items: center !important; }

/* round icon buttons: fullscreen, background, screen share, reactions, raise hand… */
${BAR} button.button-vue${N} {
	height: var(--ta-h) !important;
	min-height: var(--ta-h) !important;
	width: var(--ta-h) !important;
	min-width: var(--ta-h) !important;
	border-radius: calc(var(--ta-h) / 2) !important;
	background: var(--ta-bg) !important;
	color: #fff !important;
	border: none !important;
}
${BAR} button.button-vue${N}:hover:not(:disabled) { background: var(--ta-bg-hover) !important; }
${BAR} button.button-vue${N}:focus-visible { outline: 3px solid #fff !important; outline-offset: 2px !important; }
${BAR} button.button-vue${N} .material-design-icon svg { width: 24px !important; height: 24px !important; }
/* buttons that cannot be used here only add noise */
${BAR} button.button-vue${N}:disabled:not(.audio-control-button):not(.video-control-button) { display: none !important; }
${BAR} .action-item, ${BAR} .v-popper { height: auto !important; }

/* microphone and camera: one pill = main button + device menu */
${BAR} :is(${PILL}) {
	display: flex !important;
	align-items: stretch !important;
	height: var(--ta-h) !important;
	border-radius: calc(var(--ta-h) / 2) !important;
	background: var(--ta-bg) !important;
	overflow: hidden !important;
	width: auto !important;
	max-width: none !important;
	flex: none !important;
	transition: background-color .15s;
}
${BAR} :is(${PILL}):has(button[${LABEL}="off"]) { background: var(--ta-off) !important; }
${BAR} :is(${PILL}) :is(.v-popper, .action-item) { display: flex !important; height: 100% !important; }
${BAR} ${MAIN} {
	width: auto !important;
	max-width: none !important;
	background: transparent !important;
	border-radius: calc(var(--ta-h) / 2) 0 0 calc(var(--ta-h) / 2) !important;
	padding-inline: 6px 8px !important;
}
${BAR} :is(${PILL}) :is(.audio-selector-button, .video-selector-button) button${N} {
	width: 34px !important;
	min-width: 34px !important;
	background: transparent !important;
	border-radius: 0 calc(var(--ta-h) / 2) calc(var(--ta-h) / 2) 0 !important;
	border-inline-start: 1px solid rgba(255, 255, 255, .22) !important;
}
${BAR} :is(${PILL}) button${N}:hover { background: rgba(255, 255, 255, .12) !important; }
${BAR} :is(${PILL}):has(button[${LABEL}="off"]) button${N}:hover { background: var(--ta-off-hover) !important; }
${BAR} ${MAIN} .button-vue__wrapper { width: auto !important; max-width: none !important; }

/* leave: Talk's red, same height and type */
${BAR} button.leave-call${N} {
	width: auto !important;
	padding-inline: 14px 18px !important;
	background: var(--ta-off) !important;
}
${BAR} button.leave-call${N}:hover { background: var(--ta-off-hover) !important; }

/* same type everywhere */
${BAR} ${MAIN},
${BAR} button.leave-call${N} { font-size: 16px !important; font-weight: 600 !important; }
${BAR} button.leave-call${N} .button-vue__text { font-weight: 600 !important; }

/* when Talk's pill markup is missing (other versions): the buttons alone stay round and readable */
${R} button.audio-control-button[${LABEL}="off"]${N},
${R} button.video-control-button[${LABEL}="off"]${N} { color: #fff !important; }

/* ${FIT} (set by fitBar): 0 = full size, 1 = labels kept with tighter icon buttons, 2 = icons only, 3 = icons only and smaller */
${R}:is([${FIT}="0"], [${FIT}="1"]) .bottom-bar :is(${MAIN}) { padding-inline: 12px 16px !important; }
${R}:is([${FIT}="0"], [${FIT}="1"]) .bottom-bar :is(${MAIN}) .button-vue__wrapper::after { margin-inline-start: 6px; white-space: nowrap; }
${R}:is([${FIT}="0"], [${FIT}="1"]) .bottom-bar button.audio-control-button[${LABEL}="on"] .button-vue__wrapper::after { content: var(--talk-assistant-mic-on); }
${R}:is([${FIT}="0"], [${FIT}="1"]) .bottom-bar button.audio-control-button[${LABEL}="off"] .button-vue__wrapper::after { content: var(--talk-assistant-mic-off); }
${R}:is([${FIT}="0"], [${FIT}="1"]) .bottom-bar button.video-control-button[${LABEL}="on"] .button-vue__wrapper::after { content: var(--talk-assistant-cam-on); }
${R}:is([${FIT}="0"], [${FIT}="1"]) .bottom-bar button.video-control-button[${LABEL}="off"] .button-vue__wrapper::after { content: var(--talk-assistant-cam-off); }
${R}[${FIT}="1"] .bottom-bar, ${R}[${FIT}="1"] .bottom-bar :is(.bottom-bar-call-controls, .buttons-bar) { gap: 6px !important; }
${R}[${FIT}="1"] .bottom-bar button.button-vue${N}:not(.audio-control-button):not(.video-control-button):not(.leave-call) { width: 42px !important; min-width: 42px !important; height: 42px !important; min-height: 42px !important; }
${R}[${FIT}="1"] .bottom-bar :is(${PILL}) :is(.audio-selector-button, .video-selector-button) button${N}${N} { width: 28px !important; min-width: 28px !important; height: var(--ta-h) !important; min-height: var(--ta-h) !important; }
${R}[${FIT}="1"] .bottom-bar :is(${MAIN}) { padding-inline: 10px 12px !important; }
${R}[${FIT}="1"] .bottom-bar button.leave-call${N} { padding-inline: 10px 14px !important; }
${R}[${FIT}="3"] { --ta-h: 40px; }
${R}[${FIT}="3"] .bottom-bar { padding-inline: 4px !important; }
${R}[${FIT}="3"] .bottom-bar button.button-vue${N}:not(.audio-control-button):not(.video-control-button):not(.leave-call) { width: 36px !important; min-width: 36px !important; height: 36px !important; min-height: 36px !important; }
${R}[${FIT}="3"] .bottom-bar :is(${PILL}) :is(.audio-selector-button, .video-selector-button) button${N}${N} { width: 24px !important; min-width: 24px !important; height: var(--ta-h) !important; min-height: var(--ta-h) !important; }
${R}[${FIT}="3"] .bottom-bar :is(${MAIN}) { padding-inline: 4px !important; }
${R}[${FIT}="3"] .bottom-bar, ${R}[${FIT}="3"] .bottom-bar :is(.bottom-bar-call-controls, .buttons-bar) { gap: 4px !important; }
${R}[${FIT}="3"] .bottom-bar button.leave-call${N} { width: var(--ta-h) !important; padding: 0 !important; }
${R}[${FIT}="3"] .bottom-bar button.leave-call${N} .button-vue__text { display: none !important; }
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

/**
 * Labels only when the whole bar fits: the chat sidebar, the window, the label text (on/off) and
 * Talk's own buttons all change the room. When one of them changes, try the levels from the
 * roomiest down in one go (synchronous layout, nothing is painted in between).
 */
let fitKey = ''
function fitBar() {
	const leave = leaveButton()
	const bar = leave?.closest<HTMLElement>('.bottom-bar')
	const root = document.documentElement
	if (!leave || !bar) {
		return
	}
	const key = [Math.round(bar.clientWidth), document.documentElement.clientWidth, audioButton()?.getAttribute(LABEL), videoButton()?.getAttribute(LABEL), bar.querySelectorAll('button').length].join('|')
	if (key === fitKey) {
		return
	}
	fitKey = key
	const overflows = () => {
		const box = bar.getBoundingClientRect()
		const first = bar.querySelector('button')?.getBoundingClientRect()
		return bar.scrollWidth > bar.clientWidth + 1
			|| leave.getBoundingClientRect().right > Math.min(box.right, document.documentElement.clientWidth) - 2
			|| (first !== undefined && first.left < Math.max(box.left, 0) + 2)
	}
	for (let level = 0; level <= 3; level++) {
		root.setAttribute(FIT, String(level))
		if (!overflows()) {
			break
		}
	}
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
		fitBar()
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
