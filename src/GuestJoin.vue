<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!--
  Guided path for guests: 1 Welcome (name) → 2 Microphone and camera (one screen, explained before the
  browser asks) → 3 Ready. Help screens: browser blocked us, the system blocks the browser, device busy.
-->
<script setup lang="ts">
import { type Brand, textOn } from './brand.ts'
import axios from '@nextcloud/axios'
import { getLanguage, n, t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef, watch, watchEffect } from 'vue'
import { useMediaPreview } from './composables/useMediaPreview.ts'
import { handoff, roomExists } from './talkHandoff.ts'

const props = defineProps<{
	token: string | null
	meeting: { title: string, organizer: string | null, start: number | null, end: number | null } | null
	brand: Brand
	/** 'test': "Test my microphone and camera" before the day, no meeting at the end */
	mode?: 'join' | 'test'
}>()
const isTest = computed(() => props.mode === 'test')
/** the organisation's colour drives the buttons; text colour picked for contrast */
const brandStyle = computed(() => ({ '--ta-primary': props.brand.color, '--ta-primary-text': textOn(props.brand.color) }))
const logoFailed = ref(false)

function load(key: string, storage: Storage = localStorage): string | null {
	try {
		return storage.getItem(key)
	} catch {
		return null
	}
}
function save(key: string, value: string | null, storage: Storage = localStorage) {
	try {
		if (value === null) {
			storage.removeItem(key)
		} else {
			storage.setItem(key, value)
		}
	} catch {
		// private mode or blocked storage
	}
}

const host = window.location.host
function escapeHtml(text: string): string {
	const div = document.createElement('div')
	div.textContent = text
	return div.innerHTML
}

type Step = 'welcome' | 'devices' | 'ready'
const RESUME = 'talk_assistant.resume' // sessionStorage: survive the reload after fixing a blocked permission

const room = ref<'checking' | 'ready' | 'notfound' | 'joining'>('checking')
const step = ref<Step>('welcome')
const name = ref(load('talk_assistant.guestName') ?? '')
const firstName = computed(() => name.value.trim().split(/\s+/)[0] ?? '')
const micOn = ref(true)
const camOn = ref(true)
/** "I'd rather join without my camera" */
const noCamera = ref(false)

const media = useMediaPreview({
	audioInputId: load('talk_assistant.audioInputId'),
	videoInputId: load('talk_assistant.videoInputId'),
})
const state = media.state
const granted = computed(() => state.value === 'granted')
/** Browser asked, waiting for the user's answer */
const requested = ref(false)
/** Asked without explaining first, because the browser already remembers "Allow" */
const autoAsked = ref(false)
const trouble = ref(false)

// ---------- meeting card ----------
const locale = getLanguage()
const when = computed(() => {
	const m = props.meeting
	if (!m?.start) {
		return ''
	}
	const start = new Date(m.start * 1000)
	const day = start.toLocaleDateString(locale, { weekday: 'long', day: 'numeric', month: 'long' })
	const time = (d: Date) => d.toLocaleTimeString(locale, { hour: '2-digit', minute: '2-digit' })
	const text = day.charAt(0).toUpperCase() + day.slice(1) + ' · ' + time(start)
	return m.end ? text + ' – ' + time(new Date(m.end * 1000)) : text
})

// ---------- who is already there ----------
type Presence = { known: false } | { known: true, active: boolean, hosts: string[], others: number, lobby: boolean }
const presence = ref<Presence>({ known: false })
let presenceTimer = 0
async function refreshPresence() {
	if (!props.token || document.visibilityState !== 'visible' || step.value === 'devices') {
		return
	}
	try {
		const { data } = await axios.get<Presence>(generateUrl('/apps/talk_assistant/api/m/{token}/presence', { token: props.token }))
		presence.value = data
	} catch {
		// rate limited or offline: keep the last answer
	}
}
function startPresence() {
	if (!props.token || isTest.value) {
		return
	}
	refreshPresence()
	presenceTimer = window.setInterval(refreshPresence, 20_000)
	document.addEventListener('visibilitychange', refreshPresence)
}
onBeforeUnmount(() => {
	window.clearInterval(presenceTimer)
	document.removeEventListener('visibilitychange', refreshPresence)
})
watch(() => step.value, (now) => now !== 'devices' && refreshPresence())

function names(list: string[]): string {
	if (list.length < 2) {
		return list[0] ?? ''
	}
	return t('talk_assistant', '{first} and {last}', { first: list.slice(0, -1).join(', '), last: list[list.length - 1] })
}
const presenceText = computed(() => {
	const p = presence.value
	if (!p.known) {
		return ''
	}
	if (!p.active || (p.hosts.length === 0 && p.others === 0)) {
		return t('talk_assistant', 'Nobody has arrived yet. You can go in and wait: you will see the others as soon as they arrive.')
	}
	const who = names(p.hosts)
	if (who && p.others === 0) {
		return n('talk_assistant', 'The meeting has started: {names} is waiting for you.', 'The meeting has started: {names} are waiting for you.', p.hosts.length, { names: who })
	}
	if (who) {
		return n('talk_assistant', 'The meeting has started: {names} and %n other person are there.', 'The meeting has started: {names} and %n other people are there.', p.others, { names: who })
	}
	return n('talk_assistant', 'The meeting has started: %n person is already there.', 'The meeting has started: %n people are already there.', p.others)
})
const presenceLive = computed(() => presence.value.known && presence.value.active && (presence.value.hosts.length > 0 || presence.value.others > 0))
const presenceLobby = computed(() => presence.value.known && presence.value.lobby)

// ---------- steps ----------
const steps = computed(() => [
	{ id: 'welcome', label: t('talk_assistant', 'Welcome') },
	{ id: 'devices', label: t('talk_assistant', 'Microphone and camera') },
	{ id: 'ready', label: isTest.value ? t('talk_assistant', 'Done') : t('talk_assistant', 'Ready') },
] as const)
const stepIndex = computed(() => steps.value.findIndex((s) => s.id === step.value))

const nameError = ref(false)
async function start() {
	if (!name.value.trim()) {
		nameError.value = true
		return
	}
	save('talk_assistant.guestName', name.value.trim())
	await goToDevices()
}

async function goToDevices() {
	step.value = 'devices'
	testResult.value = null
	trouble.value = false
	// Nothing to explain when the browser already remembers "Allow": test straight away.
	if (!granted.value && await media.alreadyAllowed()) {
		autoAsked.value = true
		ask()
	}
}

function ask() {
	if (state.value !== 'asking') {
		autoAsked.value = false
	}
	requested.value = true
	media.request()
}

function goToReady(withoutCamera = false) {
	noCamera.value = withoutCamera
	if (withoutCamera) {
		camOn.value = false
	}
	step.value = 'ready'
	if (isTest.value) {
		rememberDevices() // on the day, the same microphone and camera are picked
		// Keep the result, then release the devices (camera light off) on the last screen.
		testResult.value = { mic: granted.value && media.hasAudio.value, cam: granted.value && media.hasVideo.value && !noCamera.value }
		media.stop()
	}
}
/** Test mode: what worked, kept after the devices are released */
const testResult = ref<{ mic: boolean, cam: boolean } | null>(null)

function rememberDevices() {
	save('talk_assistant.guestName', name.value.trim())
	save('talk_assistant.audioInputId', media.audioInputId.value)
	save('talk_assistant.videoInputId', media.videoInputId.value)
}

// ---------- microphone check ----------
const SEGMENTS = 16
const heard = ref(false)
let loudFrames = 0
watch(media.level, (level) => {
	if (level > 0.2) {
		loudFrames++
		if (loudFrames > 12) { // about 200 ms of speech
			heard.value = true
		}
	}
})
const litSegments = computed(() => Math.round(Math.min(1, media.level.value * 1.4) * SEGMENTS))

// ---------- camera preview ----------
const video = useTemplateRef<HTMLVideoElement>('video')
watchEffect(() => {
	if (video.value) {
		video.value.srcObject = media.stream.value
	}
})
watch([micOn, camOn, media.stream], () => {
	media.setEnabled('audio', micOn.value)
	media.setEnabled('video', camOn.value)
}, { immediate: true })

const microphones = computed(() => media.devices.value.filter((d) => d.kind === 'audioinput' && d.deviceId))
const cameras = computed(() => media.devices.value.filter((d) => d.kind === 'videoinput' && d.deviceId))
function label(device: MediaDeviceInfo, index: number, kind: 'mic' | 'cam') {
	if (device.label) {
		return device.label.replace(/\s*\([0-9a-f]{4}:[0-9a-f]{4}\)\s*$/i, '') // drop USB ids
	}
	return kind === 'mic' ? t('talk_assistant', 'Microphone {n}', { n: index + 1 }) : t('talk_assistant', 'Camera {n}', { n: index + 1 })
}
function pick(kind: 'audioinput' | 'videoinput', event: Event) {
	heard.value = false
	loudFrames = 0
	media.selectDevice(kind, (event.target as HTMLSelectElement).value)
}

// ---------- help when blocked ----------
const ua = navigator.userAgent
const isIOS = /iPad|iPhone|iPod/.test(ua) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1)
const isAndroid = /Android/.test(ua)
const browser = isIOS
	? 'ios'
	: /Firefox\//.test(ua) ? 'firefox'
		: /Edg\//.test(ua) ? 'edge'
			: /Chrome\//.test(ua) ? (isAndroid ? 'android' : 'chrome')
				: /Safari\//.test(ua) ? 'safari' : 'other'
const isMac = /Mac OS X/.test(ua) && !isIOS
const isWindows = /Windows/.test(ua)

const blockedSteps = computed(() => {
	switch (browser) {
	case 'firefox':
		return [
			t('talk_assistant', 'Look at the left end of the address bar, at the top of the window: there is a crossed-out camera or microphone icon. Click it.'),
			t('talk_assistant', 'Next to "Blocked", click the small cross to remove the block.'),
			t('talk_assistant', 'Click "Done, try again" below.'),
		]
	case 'safari':
		return [
			t('talk_assistant', 'In the menu bar at the top of the screen, click "Safari", then "Settings for this website…".'),
			t('talk_assistant', 'Next to "Camera" and "Microphone", choose "Allow".'),
			t('talk_assistant', 'Click "Done, try again" below.'),
		]
	case 'ios':
		return [
			t('talk_assistant', 'Tap the "aA" button (or the page menu) at the left of the address bar.'),
			t('talk_assistant', 'Tap "Website Settings".'),
			t('talk_assistant', 'Set "Camera" and "Microphone" to "Allow".'),
			t('talk_assistant', 'Tap "Done, try again" below.'),
		]
	case 'android':
		return [
			t('talk_assistant', 'Tap the icon at the left of the address bar, at the top of the screen.'),
			t('talk_assistant', 'Tap "Permissions", then set "Camera" and "Microphone" to "Allow".'),
			t('talk_assistant', 'Tap "Done, try again" below.'),
		]
	default: // Chrome, Edge and the rest
		return [
			t('talk_assistant', 'Look at the left end of the address bar, at the top of the window: click the small icon just before the address.'),
			t('talk_assistant', 'Set "Camera" and "Microphone" to "Allow".'),
			t('talk_assistant', 'Click "Done, try again" below.'),
		]
	}
})

const systemSteps = computed(() => {
	if (isMac) {
		return [
			t('talk_assistant', 'Open the Apple menu , then "System Settings".'),
			t('talk_assistant', 'Go to "Privacy & Security", then "Camera": turn on your browser. Do the same in "Microphone".'),
			t('talk_assistant', 'Quit the browser completely and open this link again.'),
		]
	}
	if (isWindows) {
		return [
			t('talk_assistant', 'Open the Start menu, then "Settings".'),
			t('talk_assistant', 'Go to "Privacy & security", then "Camera": turn on "Let apps access your camera" and "Let desktop apps access your camera". Do the same in "Microphone".'),
			t('talk_assistant', 'Click "Done, try again" below.'),
		]
	}
	return [
		t('talk_assistant', 'Open your device settings and allow your browser to use the camera and microphone.'),
		t('talk_assistant', 'Click "Done, try again" below.'),
	]
})

/** Most browsers only apply a changed site permission after a reload. */
function retryAfterFix() {
	save(RESUME, 'devices', sessionStorage)
	window.location.reload()
}

function joinWithoutDevices() {
	micOn.value = false
	camOn.value = false
	noCamera.value = true
	step.value = 'ready'
}

// ---------- ready ----------
const micWorks = computed(() => testResult.value ? testResult.value.mic : granted.value && media.hasAudio.value)
const camWorks = computed(() => testResult.value ? testResult.value.cam : granted.value && media.hasVideo.value && !noCamera.value)

async function join() {
	if (room.value !== 'ready') {
		return
	}
	room.value = 'joining'
	rememberDevices()
	const find = (kind: MediaDeviceKind, id: string | null) => media.devices.value.find((d) => d.kind === kind && d.deviceId === id)
	const devices = granted.value
		? { audioInput: find('audioinput', media.audioInputId.value), videoInput: find('videoinput', media.videoInputId.value) }
		: {}
	const joinMicOn = micOn.value && (!granted.value || media.hasAudio.value)
	const joinCamOn = camOn.value && camWorks.value
	media.stop() // release devices so Talk can claim them
	await handoff(props.token!, { guestName: name.value.trim(), micOn: joinMicOn, camOn: joinCamOn, devices, assist: true })
}

onMounted(async () => {
	if (isTest.value) {
		room.value = 'ready'
		if (load(RESUME, sessionStorage) === 'devices' && name.value.trim()) {
			save(RESUME, null, sessionStorage)
			step.value = 'devices'
			ask()
		}
		return
	}
	if (!props.token) {
		room.value = 'notfound'
		return
	}
	room.value = await roomExists(props.token).catch(() => true) ? 'ready' : 'notfound'
	if (room.value === 'ready' && load(RESUME, sessionStorage) === 'devices' && name.value.trim()) {
		save(RESUME, null, sessionStorage)
		step.value = 'devices'
		ask()
	}
	if (room.value === 'ready') {
		startPresence()
	}
})
</script>

<template>
	<div class="ta" :style="brandStyle">
		<div class="ta__header" role="banner">
			<div class="ta__brand">
				<img v-if="brand.logoUrl && !logoFailed"
					class="ta__logo-img"
					:src="brand.logoUrl"
					alt=""
					@error="logoFailed = true">
				<span v-else class="ta__logo" aria-hidden="true">{{ brand.name.slice(0, 1).toUpperCase() }}</span>
				<span class="ta__brand-name">{{ brand.name }}</span>
				<span class="ta__brand-sub">{{ isTest ? t('talk_assistant', 'Equipment test') : t('talk_assistant', 'Online meeting') }}</span>
			</div>
			<ol v-if="room === 'ready' || room === 'joining'" class="ta__steps" :aria-label="t('talk_assistant', 'Steps')">
				<li v-for="(s, i) in steps"
					:key="s.id"
					class="ta__step"
					:class="{ 'ta__step--done': i < stepIndex, 'ta__step--current': i === stepIndex }"
					:aria-current="i === stepIndex ? 'step' : undefined">
					<span class="ta__step-dot">
						<svg v-if="i < stepIndex"
							viewBox="0 0 24 24"
							width="16"
							height="16"
							aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" /></svg>
						<template v-else>{{ i + 1 }}</template>
					</span>
					<span class="ta__step-label">{{ s.label }}</span>
				</li>
			</ol>
		</div>

		<div class="ta__main" role="main">
			<!-- loading / errors -->
			<div v-if="room === 'checking'" class="ta__card ta__card--center">
				<span class="ta__spinner" :aria-label="t('talk_assistant', 'Loading')" />
			</div>

			<div v-else-if="room === 'notfound'" class="ta__card ta__card--center">
				<h1>{{ t('talk_assistant', 'This meeting has ended or the link is wrong') }}</h1>
				<p class="ta__lead">
					{{ t('talk_assistant', 'Check the link you received, or ask the person who invited you for a new one.') }}
				</p>
			</div>

			<div v-else-if="state === 'insecure'" class="ta__card ta__card--center">
				<h1>{{ t('talk_assistant', 'Video calls need a secure connection') }}</h1>
				<p class="ta__lead">
					{{ t('talk_assistant', 'Open this link with https:// to join.') }}
				</p>
			</div>

			<!-- 1. Welcome -->
			<form v-else-if="step === 'welcome'" class="ta__card" @submit.prevent="start">
				<h1>{{ t('talk_assistant', 'Hello!') }}</h1>
				<p class="ta__lead">
					{{ isTest
						? t('talk_assistant', 'Let\'s check your microphone and camera before the meeting, so that everything is ready on the day. We will guide you step by step.')
						: t('talk_assistant', 'You are invited to an online meeting. We will guide you step by step.') }}
				</p>

				<div v-if="meeting" class="ta__meeting">
					<h2>{{ meeting.title }}</h2>
					<p v-if="meeting.organizer" class="ta__meeting-row">
						<svg viewBox="0 0 24 24"
							width="22"
							height="22"
							aria-hidden="true"><circle cx="12" cy="8" r="4" fill="none" stroke="currentColor" stroke-width="2" /><path d="M4 21c0-4 3.6-7 8-7s8 3 8 7" fill="none" stroke="currentColor" stroke-width="2" /></svg>
						<span v-html="t('talk_assistant', 'Organised by {name}', { name: '<strong>' + escapeHtml(meeting.organizer) + '</strong>' }, undefined, { escape: false })" />
					</p>
					<p v-if="when" class="ta__meeting-row">
						<svg viewBox="0 0 24 24"
							width="22"
							height="22"
							aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" fill="none" stroke="currentColor" stroke-width="2" /><path d="M3 10h18M8 3v4M16 3v4" stroke="currentColor" stroke-width="2" /></svg>
						<span>{{ when }}</span>
					</p>
				</div>

				<div v-if="presenceText" class="ta__presence" :class="{ 'ta__presence--live': presenceLive }" role="status">
					<span class="ta__presence-dot" aria-hidden="true" />
					<div>
						<p>{{ presenceText }}</p>
						<p v-if="presenceLobby" class="ta__presence-lobby">
							{{ t('talk_assistant', 'When you enter, you will first wait in a waiting room until the organizer lets you in.') }}
						</p>
					</div>
				</div>

				<label class="ta__label" for="ta-name">{{ t('talk_assistant', 'What is your name?') }}</label>
				<input id="ta-name"
					v-model="name"
					class="ta__input"
					:class="{ 'ta__input--error': nameError && !name.trim() }"
					type="text"
					autocomplete="name"
					maxlength="64"
					autofocus
					:aria-describedby="'ta-name-help'"
					@input="nameError = false">
				<p id="ta-name-help" class="ta__help" :class="{ 'ta__help--error': nameError && !name.trim() }">
					{{ nameError && !name.trim()
						? t('talk_assistant', 'Please type your name to continue.')
						: t('talk_assistant', 'This is the name the other participants will see.') }}
				</p>

				<button type="submit" class="ta__primary">
					{{ t('talk_assistant', 'Start') }} <span aria-hidden="true">→</span>
				</button>
				<p class="ta__note">
					{{ isTest
						? t('talk_assistant', 'Nothing is recorded. Nobody can see or hear you during the test.')
						: t('talk_assistant', 'No account or software to install. It takes about a minute.') }}
				</p>
			</form>

			<!-- 2. Microphone and camera -->
			<template v-else-if="step === 'devices'">
				<div v-if="autoAsked && state === 'asking'" class="ta__card ta__card--center">
					<span class="ta__spinner" aria-hidden="true" />
					<p class="ta__lead" role="status">
						{{ t('talk_assistant', 'Starting your microphone and camera…') }}
					</p>
				</div>

				<!-- 2a. explain before the browser asks -->
				<section v-else-if="!granted && (state === 'asking' || state === 'dismissed')" class="ta__card">
					<h1>{{ t('talk_assistant', 'Your browser is going to ask you a question') }}</h1>
					<p class="ta__lead">
						{{ t('talk_assistant', 'So that the others can hear and see you, it must be allowed to use your microphone and camera.') }}
					</p>

					<div class="ta__mock" aria-hidden="true">
						<div class="ta__mock-bar">
							<span /><span /><span />
							<div class="ta__mock-url">
								{{ host }}
							</div>
						</div>
						<div class="ta__mock-body">
							<div class="ta__mock-prompt">
								<strong>{{ t('talk_assistant', 'Allow {host} to use your microphone and camera?', { host }) }}</strong>
								<div class="ta__mock-buttons">
									<span class="ta__mock-block">{{ t('talk_assistant', 'Block') }}</span>
									<span class="ta__mock-allow">{{ t('talk_assistant', 'Allow') }}</span>
								</div>
							</div>
							<div class="ta__mock-hint">
								↑ {{ t('talk_assistant', 'Click here') }}
							</div>
						</div>
					</div>

					<ul class="ta__checks">
						<li v-html="t('talk_assistant', 'Answer {allow}. The question may appear twice: once for the microphone, once for the camera.', { allow: '<strong>' + escapeHtml(t('talk_assistant', '“Allow”')) + '</strong>' }, undefined, { escape: false })" />
						<li>{{ t('talk_assistant', 'You can turn your microphone or camera off at any time during the meeting.') }}</li>
					</ul>

					<p v-if="state === 'dismissed'" class="ta__alert" role="alert">
						{{ t('talk_assistant', 'The question was closed without an answer. Click the button to see it again, then answer "Allow".') }}
					</p>

					<button v-if="!requested || state === 'dismissed'" type="button" class="ta__primary" @click="ask">
						{{ state === 'dismissed' ? t('talk_assistant', 'Ask me again') : t('talk_assistant', 'Got it, continue') }} <span aria-hidden="true">→</span>
					</button>
					<p v-else class="ta__waiting" role="status">
						<span class="ta__spinner ta__spinner--small" aria-hidden="true" />
						{{ t('talk_assistant', 'Waiting for your answer in the browser window…') }}
					</p>

					<button type="button" class="ta__link ta__center" @click="state = 'blocked'">
						{{ t('talk_assistant', 'I clicked "Block" by mistake') }}
					</button>
				</section>

				<!-- 2b. browser said no: the famous "I clicked Block by mistake" page -->
				<section v-else-if="state === 'blocked'" class="ta__card">
					<div class="ta__icon ta__icon--warn" aria-hidden="true">
						<svg viewBox="0 0 24 24" width="34" height="34"><path d="M12 3a3 3 0 0 0-3 3v6a3 3 0 0 0 6 0V6a3 3 0 0 0-3-3zM5 11a7 7 0 0 0 14 0M12 18v3M4 4l16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" /></svg>
					</div>
					<h1>{{ t('talk_assistant', 'Your browser is blocking your microphone') }}</h1>
					<p class="ta__lead">
						{{ t('talk_assistant', 'No problem, it happens often. It can be fixed in a few seconds:') }}
					</p>
					<ol class="ta__howto">
						<li v-for="(line, i) in blockedSteps" :key="i">
							{{ line }}
						</li>
					</ol>
					<button type="button" class="ta__primary" @click="retryAfterFix">
						{{ t('talk_assistant', 'Done, try again') }}
					</button>
					<div class="ta__or">
						<button type="button" class="ta__secondary" @click="joinWithoutDevices">
							{{ t('talk_assistant', 'Join without microphone or camera') }}
						</button>
						<p class="ta__note">
							{{ t('talk_assistant', 'You will hear the others and can write in the chat, but they will not hear you.') }}
						</p>
					</div>
				</section>

				<!-- 2c. operating system blocks the browser -->
				<section v-else-if="state === 'system'" class="ta__card">
					<div class="ta__icon ta__icon--warn" aria-hidden="true">
						!
					</div>
					<h1>{{ t('talk_assistant', 'Your computer is blocking the camera and microphone') }}</h1>
					<p class="ta__lead">
						{{ t('talk_assistant', 'The website is allowed, but your computer does not let the browser use them yet:') }}
					</p>
					<ol class="ta__howto">
						<li v-for="(line, i) in systemSteps" :key="i">
							{{ line }}
						</li>
					</ol>
					<button type="button" class="ta__primary" @click="retryAfterFix">
						{{ t('talk_assistant', 'Done, try again') }}
					</button>
					<div class="ta__or">
						<button type="button" class="ta__secondary" @click="joinWithoutDevices">
							{{ t('talk_assistant', 'Join without microphone or camera') }}
						</button>
					</div>
				</section>

				<!-- 2d. device busy / none -->
				<section v-else-if="state === 'busy' || state === 'nodevice'" class="ta__card">
					<div class="ta__icon ta__icon--warn" aria-hidden="true">
						!
					</div>
					<h1 v-if="state === 'busy'">
						{{ t('talk_assistant', 'Your camera or microphone is already in use') }}
					</h1>
					<h1 v-else>
						{{ t('talk_assistant', 'No microphone or camera found') }}
					</h1>
					<p class="ta__lead">
						{{ state === 'busy'
							? t('talk_assistant', 'Close the other programs that may use them (Teams, Zoom, Skype, another browser tab…), then try again.')
							: t('talk_assistant', 'Check that your headset or webcam is plugged in, then try again.') }}
					</p>
					<button type="button" class="ta__primary" @click="ask">
						{{ t('talk_assistant', 'Try again') }}
					</button>
					<div class="ta__or">
						<button type="button" class="ta__secondary" @click="joinWithoutDevices">
							{{ t('talk_assistant', 'Join without microphone or camera') }}
						</button>
					</div>
				</section>

				<!-- 2e. the test: camera and microphone on one screen -->
				<section v-else class="ta__card">
					<h1>{{ t('talk_assistant', 'Let\'s check your microphone and camera') }}</h1>
					<p class="ta__lead">
						{{ t('talk_assistant', 'Say a few words, for example "Hello, I am testing my microphone". The bar must move when you speak.') }}
					</p>

					<div class="ta__preview">
						<video v-show="media.hasVideo.value"
							ref="video"
							autoplay
							muted
							playsinline />
						<div v-if="!media.hasVideo.value" class="ta__preview-empty">
							{{ t('talk_assistant', 'No camera found. You can join with your microphone only.') }}
						</div>
						<span class="ta__preview-tag">{{ t('talk_assistant', 'Preview: only you can see it') }}</span>
					</div>

					<div v-if="media.hasAudio.value" class="ta__meter">
						<span class="ta__meter-icon" aria-hidden="true">
							<svg viewBox="0 0 24 24" width="26" height="26"><path d="M12 3a3 3 0 0 0-3 3v6a3 3 0 0 0 6 0V6a3 3 0 0 0-3-3zM5 11a7 7 0 0 0 14 0M12 18v3" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" /></svg>
						</span>
						<div class="ta__meter-bars"
							role="meter"
							:aria-label="t('talk_assistant', 'Microphone level')"
							aria-valuemin="0"
							:aria-valuemax="SEGMENTS"
							:aria-valuenow="litSegments">
							<span v-for="i in SEGMENTS"
								:key="i"
								:class="{ on: i <= litSegments }"
								:style="{ height: (30 + i * 4) + '%' }" />
						</div>
					</div>
					<p v-if="media.hasAudio.value"
						class="ta__status"
						:class="{ 'ta__status--ok': heard }"
						role="status">
						<template v-if="heard">
							✓ {{ t('talk_assistant', 'Perfect, we can hear you!') }}
						</template>
						<template v-else>
							{{ t('talk_assistant', 'Speak now: the bar should move…') }}
						</template>
					</p>

					<div class="ta__selects">
						<label v-if="microphones.length > 1" class="ta__select">
							<span class="ta__label">{{ t('talk_assistant', 'Microphone used') }}</span>
							<select class="ta__input" :value="media.audioInputId.value ?? ''" @change="pick('audioinput', $event)">
								<option v-for="(d, i) in microphones" :key="d.deviceId" :value="d.deviceId">{{ label(d, i, 'mic') }}</option>
							</select>
						</label>
						<label v-if="cameras.length > 1" class="ta__select">
							<span class="ta__label">{{ t('talk_assistant', 'Camera used') }}</span>
							<select class="ta__input" :value="media.videoInputId.value ?? ''" @change="pick('videoinput', $event)">
								<option v-for="(d, i) in cameras" :key="d.deviceId" :value="d.deviceId">{{ label(d, i, 'cam') }}</option>
							</select>
						</label>
					</div>

					<template v-if="!trouble">
						<p class="ta__question">
							{{ media.hasVideo.value
								? t('talk_assistant', 'Can you see yourself, and does the bar move when you speak?')
								: t('talk_assistant', 'Does the bar move when you speak?') }}
						</p>
						<div class="ta__choice">
							<button type="button" class="ta__primary" @click="goToReady()">
								✓ {{ t('talk_assistant', 'Yes, it works') }}
							</button>
							<button type="button" class="ta__secondary" @click="trouble = true">
								{{ t('talk_assistant', 'No, something is wrong') }}
							</button>
						</div>
					</template>
					<div v-else class="ta__trouble" role="region" :aria-label="t('talk_assistant', 'Help')">
						<h2>{{ t('talk_assistant', 'Let\'s sort it out') }}</h2>
						<ul>
							<li v-if="microphones.length > 1 || cameras.length > 1">
								{{ t('talk_assistant', 'Choose another microphone or camera in the lists above.') }}
							</li>
							<li>{{ t('talk_assistant', 'If you use a headset, check that its mute button is not pressed.') }}</li>
							<li>{{ t('talk_assistant', 'Close the other programs that may use the camera (Teams, Zoom, Skype…).') }}</li>
							<li>{{ t('talk_assistant', 'Some laptops have a small cover or a key that turns the camera off.') }}</li>
						</ul>
						<div class="ta__choice">
							<button type="button" class="ta__secondary" @click="ask(); trouble = false">
								{{ t('talk_assistant', 'Try again') }}
							</button>
							<button type="button" class="ta__primary" @click="goToReady()">
								{{ t('talk_assistant', 'It works now') }}
							</button>
						</div>
					</div>

					<p v-if="media.hasVideo.value" class="ta__center">
						<button type="button" class="ta__link" @click="goToReady(true)">
							{{ t('talk_assistant', 'I\'d rather join without my camera') }}
						</button>
					</p>
				</section>
			</template>

			<!-- 3. Ready -->
			<section v-else-if="step === 'ready'" class="ta__card">
				<div class="ta__icon ta__icon--ok" aria-hidden="true">
					<svg viewBox="0 0 24 24" width="40" height="40"><path d="M5 12.5l4.5 4.5L19 7.5" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" /></svg>
				</div>
				<h1 class="ta__center">
					{{ isTest
						? t('talk_assistant', 'Test finished, {name}!', { name: firstName })
						: t('talk_assistant', 'All set, {name}!', { name: firstName }) }}
				</h1>
				<div v-if="presenceText" class="ta__presence" :class="{ 'ta__presence--live': presenceLive }" role="status">
					<span class="ta__presence-dot" aria-hidden="true" />
					<div>
						<p>{{ presenceText }}</p>
						<p v-if="presenceLobby" class="ta__presence-lobby">
							{{ t('talk_assistant', 'When you enter, you will first wait in a waiting room until the organizer lets you in.') }}
						</p>
					</div>
				</div>

				<ul class="ta__summary">
					<li>
						<span>{{ t('talk_assistant', 'Your name:') }} <strong>{{ name.trim() }}</strong></span>
						<button type="button" class="ta__link" @click="step = 'welcome'">
							{{ t('talk_assistant', 'Change') }}
						</button>
					</li>
					<li>
						<span v-if="micWorks">{{ t('talk_assistant', 'Microphone:') }} <strong>{{ t('talk_assistant', 'works') }}</strong></span>
						<span v-else>{{ t('talk_assistant', 'Microphone:') }} <strong>{{ t('talk_assistant', 'not available') }}</strong></span>
						<label v-if="micWorks && !isTest" class="ta__switch">
							<input v-model="micOn" type="checkbox">
							<span>{{ micOn ? t('talk_assistant', 'on when I arrive') : t('talk_assistant', 'off when I arrive') }}</span>
						</label>
						<button v-else-if="!micWorks" type="button" class="ta__link" @click="goToDevices">
							{{ t('talk_assistant', 'Try again') }}
						</button>
					</li>
					<li>
						<span v-if="camWorks">{{ t('talk_assistant', 'Camera:') }} <strong>{{ t('talk_assistant', 'works') }}</strong></span>
						<span v-else-if="noCamera && granted && media.hasVideo.value">{{ t('talk_assistant', 'Camera:') }} <strong>{{ t('talk_assistant', 'camera off') }}</strong></span>
						<span v-else>{{ t('talk_assistant', 'Camera:') }} <strong>{{ t('talk_assistant', 'not available') }}</strong></span>
						<label v-if="camWorks && !isTest" class="ta__switch">
							<input v-model="camOn" type="checkbox">
							<span>{{ camOn ? t('talk_assistant', 'camera on when I arrive') : t('talk_assistant', 'camera off when I arrive') }}</span>
						</label>
						<button v-else-if="noCamera && granted && media.hasVideo.value && !isTest"
							type="button"
							class="ta__link"
							@click="noCamera = false; camOn = true">
							{{ t('talk_assistant', 'Turn on') }}
						</button>
						<button v-else-if="!camWorks" type="button" class="ta__link" @click="goToDevices">
							{{ t('talk_assistant', 'Try again') }}
						</button>
					</li>
				</ul>

				<template v-if="isTest">
					<p class="ta__lead ta__center">
						{{ micWorks
							? t('talk_assistant', 'On the day of the meeting, just open the invitation link you received: we will remember your name, your microphone and your camera.')
							: t('talk_assistant', 'You can still join the meeting without a microphone, or try again with another device.') }}
					</p>
					<p class="ta__note ta__center">
						{{ t('talk_assistant', 'You can close this page.') }}
					</p>
				</template>
				<button v-else type="button" class="ta__primary ta__primary--big" :disabled="room === 'joining'" @click="join">
					<span v-if="room === 'joining'" class="ta__spinner ta__spinner--small ta__spinner--light" aria-hidden="true" />
					<span v-else aria-hidden="true">→</span>
					{{ t('talk_assistant', 'Enter the meeting') }}
				</button>

				<div class="ta__legend">
					<p><strong>{{ t('talk_assistant', 'In the meeting, remember these 3 buttons:') }}</strong></p>
					<div class="ta__legend-row">
						<div>
							<span class="ta__round" aria-hidden="true"><svg viewBox="0 0 24 24" width="22" height="22"><path d="M12 3a3 3 0 0 0-3 3v6a3 3 0 0 0 6 0V6a3 3 0 0 0-3-3zM5 11a7 7 0 0 0 14 0M12 18v3" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" /></svg></span>
							{{ t('talk_assistant', 'Turn your microphone off or on') }}
						</div>
						<div>
							<span class="ta__round" aria-hidden="true"><svg viewBox="0 0 24 24" width="22" height="22"><rect x="3" y="7" width="12" height="10" rx="2" fill="none" stroke="currentColor" stroke-width="2" /><path d="M15 11l6-3v8l-6-3z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" /></svg></span>
							{{ t('talk_assistant', 'Turn your camera on or off') }}
						</div>
						<div>
							<span class="ta__round ta__round--red" aria-hidden="true"><svg viewBox="0 0 24 24" width="22" height="22"><path d="M3 14c5-5 13-5 18 0l-2.5 2.5-3-1.5v-2.5c-2.3-.8-4.7-.8-7 0V15l-3 1.5z" fill="currentColor" /></svg></span>
							{{ t('talk_assistant', 'Leave the meeting') }}
						</div>
					</div>
				</div>
			</section>
		</div>

		<div class="ta__footer" role="contentinfo">
			<button v-if="step === 'devices' && room === 'ready'" type="button" class="ta__link" @click="step = 'welcome'">
				{{ t('talk_assistant', 'Back') }}
			</button>
			<button v-else-if="step === 'ready' && room === 'ready'" type="button" class="ta__link" @click="goToDevices">
				{{ t('talk_assistant', 'Back') }}
			</button>
			<span>{{ t('talk_assistant', 'Nothing is recorded during the checks.') }}</span>
		</div>
	</div>
</template>

<style scoped>
.ta {
	/* ponytail: escape the base template's layout instead of fighting it */
	--ta-primary: var(--color-primary-element, #0e6e6b);
	--ta-primary-text: var(--color-primary-element-text, #fff);
	--ta-bg: #f2f6f6;
	--ta-card: #fff;
	--ta-text: #14252a;
	--ta-muted: #44575c;
	--ta-soft: #ecf4f3;
	--ta-line: #c9d4d5;
	--ta-ok: #1e9e6a;
	--ta-ok-soft: #e4f4ec;
	--ta-warn: #a65b00;
	--ta-warn-soft: #fff4e2;
	--ta-red: #c9302c;
	position: fixed;
	inset: 0;
	z-index: 1;
	overflow: auto;
	display: flex;
	flex-direction: column;
	background: var(--ta-bg);
	color: var(--ta-text);
	font-size: 18px;
	line-height: 1.5;
}

@media (prefers-color-scheme: dark) {
	.ta {
		--ta-bg: #101a1c;
		--ta-card: #18262a;
		--ta-text: #e8f0f0;
		--ta-muted: #a9bbbe;
		--ta-soft: #1f3337;
		--ta-line: #3a4d51;
		--ta-ok-soft: #173a2c;
		--ta-warn-soft: #3a2a12;
	}
}

.ta__header {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 12px 24px;
	padding: 14px 24px;
	background: var(--ta-card);
	border-bottom: 1px solid var(--ta-line);
}

.ta__brand {
	display: flex;
	align-items: center;
	gap: 12px;
}

.ta__logo {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	width: 40px;
	height: 40px;
	border-radius: 10px;
	background: var(--ta-primary);
	color: var(--ta-primary-text);
	font-weight: 700;
}

.ta__logo-img {
	display: block;
	max-width: 160px;
	height: 40px;
	object-fit: contain;
}

@media (prefers-color-scheme: dark) {
	/* logos are usually drawn for light backgrounds */
	.ta__logo-img {
		padding: 4px 6px;
		border-radius: 8px;
		background: #fff;
	}
}

.ta__brand-name {
	font-weight: 700;
}

.ta__brand-sub {
	color: var(--ta-muted);
}

.ta__steps {
	display: flex;
	gap: 20px;
	margin: 0;
	padding: 0;
	list-style: none;
}

.ta__step {
	display: flex;
	align-items: center;
	gap: 8px;
	color: var(--ta-muted);
}

.ta__step-dot {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	width: 30px;
	height: 30px;
	border: 2px solid var(--ta-line);
	border-radius: 50%;
	font-size: 15px;
	font-weight: 700;
}

.ta__step--done .ta__step-dot,
.ta__step--current .ta__step-dot {
	border-color: var(--ta-primary);
	background: var(--ta-primary);
	color: var(--ta-primary-text);
}

.ta__step--current {
	color: var(--ta-text);
	font-weight: 600;
}

.ta__step--current .ta__step-dot {
	box-shadow: 0 0 0 4px color-mix(in srgb, var(--ta-primary) 25%, transparent);
}

@media (max-width: 640px) {
	.ta__step:not(.ta__step--current) .ta__step-label,
	.ta__brand-sub {
		display: none;
	}
}

.ta__header,
.ta__footer {
	flex: none;
}

.ta__main {
	flex: 1 0 auto;
	display: flex;
	justify-content: center;
	padding: 32px 16px;
}

.ta__card {
	box-sizing: border-box;
	width: min(640px, 100%);
	height: fit-content;
	padding: 40px 44px;
	border-radius: 20px;
	background: var(--ta-card);
	box-shadow: 0 6px 30px rgba(20, 37, 42, .08);
	display: flex;
	flex-direction: column;
	gap: 18px;
}

@media (max-width: 640px) {
	.ta__card {
		padding: 28px 20px;
	}
}

.ta__card--center {
	align-items: center;
	text-align: center;
}

.ta h1 {
	margin: 0;
	font-size: 34px;
	line-height: 1.2;
	font-weight: 800;
}

.ta h2 {
	margin: 0;
	font-size: 22px;
	font-weight: 700;
}

.ta__lead {
	margin: 0;
	color: var(--ta-muted);
	font-size: 20px;
}

.ta__center {
	text-align: center;
	align-self: center;
}

.ta__meeting {
	padding: 22px 26px;
	border-radius: 16px;
	background: var(--ta-soft);
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.ta__meeting-row {
	display: flex;
	align-items: center;
	gap: 12px;
	margin: 0;
}

.ta__meeting-row svg {
	flex: none;
	color: var(--ta-primary);
}

.ta__label {
	font-weight: 700;
	margin-bottom: -10px;
}

.ta__input {
	box-sizing: border-box;
	width: 100%;
	min-height: 58px;
	margin: 0;
	padding: 0 18px;
	border: 2px solid var(--ta-line);
	border-radius: 12px;
	background: var(--ta-card);
	color: var(--ta-text);
	font-size: 20px;
}

.ta__input:focus {
	border-color: var(--ta-primary);
	outline: 3px solid color-mix(in srgb, var(--ta-primary) 30%, transparent);
}

.ta__input--error {
	border-color: var(--ta-red);
}

.ta__help {
	margin: -8px 0 0;
	color: var(--ta-muted);
	font-size: 16px;
}

.ta__help--error {
	color: var(--ta-red);
	font-weight: 600;
}

.ta__primary,
.ta__secondary {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	gap: 10px;
	width: 100%;
	min-height: 60px;
	margin: 0;
	padding: 10px 20px;
	border-radius: 14px;
	font-size: 20px;
	font-weight: 700;
	cursor: pointer;
}

.ta__primary {
	border: none;
	background: var(--ta-primary);
	color: var(--ta-primary-text);
}

.ta__primary:hover:not(:disabled) {
	filter: brightness(1.08);
}

.ta__primary:disabled {
	opacity: .7;
	cursor: wait;
}

.ta__primary--big {
	min-height: 68px;
	font-size: 22px;
}

.ta__secondary {
	border: 2px solid var(--ta-line);
	background: var(--ta-card);
	color: var(--ta-text);
}

.ta__secondary:hover {
	border-color: var(--ta-primary);
}

.ta__primary:focus-visible,
.ta__secondary:focus-visible,
.ta__link:focus-visible {
	outline: 3px solid var(--ta-text);
	outline-offset: 3px;
}

.ta__link {
	margin: 0;
	padding: 4px;
	border: none;
	background: none;
	color: var(--ta-primary);
	font-size: inherit;
	text-decoration: underline;
	text-underline-offset: 3px;
	cursor: pointer;
	min-height: auto;
}

.ta__note {
	margin: 0;
	color: var(--ta-muted);
	font-size: 16px;
	text-align: center;
}

.ta__mock {
	border: 1px solid var(--ta-line);
	border-radius: 16px;
	overflow: hidden;
	background: var(--ta-bg);
}

.ta__mock-bar {
	display: flex;
	align-items: center;
	gap: 8px;
	padding: 12px 16px;
	background: var(--ta-soft);
}

.ta__mock-bar > span {
	width: 12px;
	height: 12px;
	border-radius: 50%;
	background: var(--ta-line);
}

.ta__mock-url {
	flex: 1;
	margin-inline-start: 8px;
	padding: 6px 14px;
	border-radius: 8px;
	background: var(--ta-card);
	font-size: 16px;
}

.ta__mock-body {
	padding: 20px 24px 16px;
}

.ta__mock-prompt {
	max-width: 420px;
	padding: 18px 20px;
	border-radius: 12px;
	background: var(--ta-card);
	box-shadow: 0 6px 20px rgba(0, 0, 0, .1);
	font-size: 17px;
}

.ta__mock-buttons {
	display: flex;
	justify-content: flex-end;
	gap: 10px;
	margin-top: 14px;
}

.ta__mock-block,
.ta__mock-allow {
	padding: 6px 16px;
	border-radius: 8px;
	font-size: 16px;
}

.ta__mock-block {
	border: 1px solid var(--ta-line);
}

.ta__mock-allow {
	background: var(--ta-primary);
	color: var(--ta-primary-text);
	font-weight: 700;
	box-shadow: 0 0 0 3px #f5b335;
}

.ta__mock-hint {
	max-width: 420px;
	margin-top: 8px;
	text-align: end;
	color: var(--ta-warn);
	font-weight: 700;
}

.ta__checks {
	margin: 0;
	padding: 0;
	list-style: none;
	display: flex;
	flex-direction: column;
	gap: 10px;
}

.ta__checks li {
	position: relative;
	padding-inline-start: 34px;
}

.ta__checks li::before {
	content: '✓';
	position: absolute;
	left: 4px;
	color: var(--ta-primary);
	font-weight: 700;
}

.ta__alert {
	margin: 0;
	padding: 14px 18px;
	border-radius: 12px;
	background: var(--ta-warn-soft);
	color: var(--ta-text);
	font-weight: 600;
}

.ta__waiting {
	display: flex;
	align-items: center;
	justify-content: center;
	gap: 12px;
	min-height: 60px;
	margin: 0;
	border-radius: 14px;
	background: var(--ta-soft);
	font-weight: 600;
}

.ta__icon {
	display: flex;
	align-items: center;
	justify-content: center;
	align-self: center;
	width: 84px;
	height: 84px;
	border-radius: 50%;
	font-size: 40px;
	font-weight: 800;
}

.ta__icon--ok {
	background: var(--ta-ok);
	color: #fff;
}

.ta__icon--warn {
	background: var(--ta-warn-soft);
	color: var(--ta-warn);
}

.ta__howto {
	margin: 0;
	padding: 0;
	list-style: none;
	counter-reset: howto;
	display: flex;
	flex-direction: column;
	gap: 14px;
}

.ta__howto li {
	position: relative;
	counter-increment: howto;
	padding-inline-start: 50px;
	min-height: 36px;
}

.ta__howto li::before {
	content: counter(howto);
	position: absolute;
	left: 0;
	top: -2px;
	display: flex;
	align-items: center;
	justify-content: center;
	width: 36px;
	height: 36px;
	border-radius: 50%;
	background: var(--ta-primary);
	color: var(--ta-primary-text);
	font-weight: 700;
}

.ta__or {
	display: flex;
	flex-direction: column;
	gap: 8px;
	padding-top: 6px;
	border-top: 1px solid var(--ta-line);
}

.ta__preview {
	position: relative;
	aspect-ratio: 16 / 9;
	border-radius: 16px;
	overflow: hidden;
	background: #22373b;
	color: #fff;
}

.ta__preview video {
	width: 100%;
	height: 100%;
	object-fit: cover;
	transform: scaleX(-1); /* selfie view */
}

.ta__preview-empty {
	position: absolute;
	inset: 0;
	display: flex;
	align-items: center;
	justify-content: center;
	padding: 24px;
	text-align: center;
}

.ta__preview-tag {
	position: absolute;
	top: 12px;
	left: 12px;
	padding: 4px 12px;
	border-radius: 999px;
	background: rgba(0, 0, 0, .6);
	font-size: 15px;
}

.ta__meter {
	display: flex;
	align-items: center;
	gap: 18px;
	padding: 14px 18px;
	border-radius: 16px;
	background: var(--ta-soft);
}

.ta__meter-icon {
	display: flex;
	align-items: center;
	justify-content: center;
	flex: none;
	width: 56px;
	height: 56px;
	border-radius: 50%;
	background: var(--ta-primary);
	color: var(--ta-primary-text);
}

.ta__meter-bars {
	flex: 1;
	display: flex;
	align-items: flex-end;
	gap: 5px;
	height: 48px;
}

.ta__meter-bars span {
	flex: 1;
	border-radius: 4px;
	background: var(--ta-line);
	transition: background 80ms linear;
}

.ta__meter-bars span.on {
	background: var(--ta-ok);
}

.ta__status {
	margin: 0;
	padding: 12px 18px;
	border-radius: 12px;
	background: var(--ta-soft);
	color: var(--ta-muted);
	font-weight: 600;
}

.ta__status--ok {
	background: var(--ta-ok-soft);
	color: var(--ta-text);
}

.ta__selects {
	display: flex;
	flex-direction: column;
	gap: 16px;
}

.ta__selects:empty {
	display: none;
}

.ta__select {
	display: flex;
	flex-direction: column;
	gap: 14px;
}

.ta__question {
	margin: 4px 0 -4px;
	font-size: 21px;
	font-weight: 700;
}

.ta__choice {
	display: grid;
	grid-template-columns: 1fr 1fr;
	gap: 12px;
}

@media (max-width: 520px) {
	.ta__choice {
		grid-template-columns: 1fr;
	}
}

.ta__trouble {
	padding: 20px 22px;
	border-radius: 16px;
	background: var(--ta-warn-soft);
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.ta__trouble ul {
	margin: 0;
	padding-inline-start: 22px;
	list-style: disc;
	display: flex;
	flex-direction: column;
	gap: 6px;
}

.ta__summary {
	margin: 0;
	padding: 0;
	list-style: none;
	border: 1px solid var(--ta-line);
	border-radius: 16px;
}

.ta__summary li {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 8px 16px;
	padding: 16px 22px;
}

.ta__summary li + li {
	border-top: 1px solid var(--ta-line);
}

.ta__switch {
	display: inline-flex;
	align-items: center;
	gap: 10px;
	color: var(--ta-muted);
	cursor: pointer;
}

.ta__switch input {
	width: 22px;
	height: 22px;
	margin: 0;
	accent-color: var(--ta-primary);
	cursor: pointer;
}

.ta__legend {
	padding: 20px 22px;
	border-radius: 16px;
	background: var(--ta-bg);
}

.ta__legend p {
	margin: 0 0 14px;
}

.ta__legend-row {
	display: grid;
	grid-template-columns: repeat(3, 1fr);
	gap: 12px;
	text-align: center;
	font-size: 16px;
}

.ta__legend-row > div {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 8px;
}

.ta__round {
	display: flex;
	align-items: center;
	justify-content: center;
	width: 52px;
	height: 52px;
	border: 1px solid var(--ta-line);
	border-radius: 50%;
	background: var(--ta-card);
}

.ta__round--red {
	border-color: var(--ta-red);
	background: var(--ta-red);
	color: #fff;
}

.ta__footer {
	display: flex;
	flex-wrap: wrap;
	justify-content: center;
	align-items: center;
	gap: 8px 28px;
	padding: 8px 16px 32px;
	color: var(--ta-muted);
	font-size: 16px;
}

.ta__spinner {
	display: inline-block;
	width: 44px;
	height: 44px;
	border: 4px solid var(--ta-line);
	border-top-color: var(--ta-primary);
	border-radius: 50%;
	animation: ta-spin 900ms linear infinite;
}

.ta__spinner--small {
	width: 22px;
	height: 22px;
	border-width: 3px;
}

.ta__spinner--light {
	border-color: rgba(255, 255, 255, .4);
	border-top-color: #fff;
}

@keyframes ta-spin {
	to {
		transform: rotate(360deg);
	}
}

@media (prefers-reduced-motion: reduce) {
	.ta__spinner {
		animation-duration: 3s;
	}
}

.ta__presence {
	display: flex;
	gap: 12px;
	align-items: flex-start;
	margin: 0 0 20px;
	padding: 14px 16px;
	border-radius: 12px;
	background: var(--ta-soft);
	color: var(--ta-text);
	font-size: 17px;
	line-height: 1.45;
}

.ta__presence p {
	margin: 0;
}

.ta__presence-lobby {
	margin-top: 6px !important;
	color: var(--ta-muted);
	font-size: 15px;
}

.ta__presence-dot {
	flex: none;
	width: 12px;
	height: 12px;
	margin-top: 6px;
	border-radius: 50%;
	background: var(--ta-muted);
}

.ta__presence--live {
	background: var(--ta-ok-soft);
}

.ta__presence--live .ta__presence-dot {
	background: var(--ta-ok);
	box-shadow: 0 0 0 0 var(--ta-ok);
	animation: ta-pulse 2s infinite;
}

@keyframes ta-pulse {
	0% { box-shadow: 0 0 0 0 rgba(30, 158, 106, .55); }
	70% { box-shadow: 0 0 0 10px rgba(30, 158, 106, 0); }
	100% { box-shadow: 0 0 0 0 rgba(30, 158, 106, 0); }
}

@media (prefers-reduced-motion: reduce) {
	.ta__presence--live .ta__presence-dot {
		animation: none;
	}
}
</style>
