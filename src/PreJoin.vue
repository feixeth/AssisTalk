<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup lang="ts">
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { computed, onMounted, ref, useTemplateRef, watch, watchEffect } from 'vue'
import NcActionCaption from '@nextcloud/vue/components/NcActionCaption'
import NcActionRadio from '@nextcloud/vue/components/NcActionRadio'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionSeparator from '@nextcloud/vue/components/NcActionSeparator'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import IconAccount from 'vue-material-design-icons/Account.vue'
import IconMicrophone from 'vue-material-design-icons/Microphone.vue'
import IconChevronUp from 'vue-material-design-icons/ChevronUp.vue'
import IconMicrophoneOff from 'vue-material-design-icons/MicrophoneOff.vue'
import IconVideo from 'vue-material-design-icons/Video.vue'
import IconVideoOff from 'vue-material-design-icons/VideoOff.vue'
import { useMediaPreview } from './composables/useMediaPreview.ts'
import { handoff, roomExists } from './talkHandoff.ts'

const { token, userDisplayName } = loadState<{ token: string | null, userDisplayName: string | null }>('talk_assistant', 'prejoin')
const isGuest = !userDisplayName

function load(key: string): string | null {
	try {
		return localStorage.getItem(key)
	} catch {
		return null
	}
}
function save(key: string, value: string) {
	try {
		localStorage.setItem(key, value)
	} catch {
		// ignore: private mode or blocked storage
	}
}

const room = ref<'checking' | 'ready' | 'notfound' | 'joining'>('checking')
const name = ref(load('talk_assistant.guestName') ?? '')
const micOn = ref(load('talk_assistant.micEnabled') !== 'false')
const camOn = ref(load('talk_assistant.camEnabled') !== 'false')
const canJoin = computed(() => room.value === 'ready' && (!isGuest || name.value.trim() !== ''))

const media = useMediaPreview({
	audioInputId: load('talk_assistant.audioInputId'),
	videoInputId: load('talk_assistant.videoInputId'),
})
const audioOutputId = media.audioOutputId
audioOutputId.value = load('talk_assistant.audioOutputId')
const deviceGroups = computed(() => [
	{ kind: 'videoinput' as const, label: t('talk_assistant', 'Camera'), selected: media.videoInputId.value },
	{ kind: 'audioinput' as const, label: t('talk_assistant', 'Microphone'), selected: media.audioInputId.value },
	...(media.canPickSpeaker ? [{ kind: 'audiooutput' as const, label: t('talk_assistant', 'Speaker'), selected: audioOutputId.value }] : []),
].map((group) => ({
	...group,
	devices: media.devices.value.filter((d) => d.kind === group.kind && d.deviceId),
})).filter((group) => group.devices.length))
const meterLevel = computed(() => (granted.value && micOn.value ? media.level.value : 0))
const controls = computed(() => {
	const groups = (kinds: MediaDeviceKind[]) => (granted.value ? deviceGroups.value.filter((g) => kinds.includes(g.kind)) : [])
	return [
		{
			id: 'mic' as const,
			on: micOn.value,
			available: media.hasAudio.value,
			icon: IconMicrophone,
			iconOff: IconMicrophoneOff,
			label: !granted.value ? t('talk_assistant', 'Allow microphone') : micOn.value ? t('talk_assistant', 'Turn off microphone') : t('talk_assistant', 'Turn on microphone'),
			menuLabel: t('talk_assistant', 'Audio settings'),
			groups: groups(['audioinput', 'audiooutput']),
		},
		{
			id: 'cam' as const,
			on: camOn.value,
			available: media.hasVideo.value,
			icon: IconVideo,
			iconOff: IconVideoOff,
			label: !granted.value ? t('talk_assistant', 'Allow camera') : camOn.value ? t('talk_assistant', 'Turn off camera') : t('talk_assistant', 'Turn on camera'),
			menuLabel: t('talk_assistant', 'Video settings'),
			groups: groups(['videoinput']),
		},
	]
})
function deviceLabel(device: MediaDeviceInfo, index: number) {
	return device.label || t('talk_assistant', 'Device {n}', { n: index + 1 })
}
function findDevice(kind: MediaDeviceKind, id: string | null) {
	return media.devices.value.find((d) => d.kind === kind && d.deviceId === id)
}
const granted = computed(() => media.state.value === 'granted')
const video = useTemplateRef<HTMLVideoElement>('video')
const showVideo = computed(() => granted.value && media.hasVideo.value && camOn.value)
const initials = computed(() => ((isGuest ? name.value : userDisplayName) ?? '').trim().slice(0, 1).toUpperCase())

watchEffect(() => {
	if (video.value) {
		video.value.srcObject = media.stream.value
	}
})
watch([micOn, camOn, media.stream], () => {
	media.setEnabled('audio', micOn.value)
	media.setEnabled('video', camOn.value)
}, { immediate: true })

onMounted(async () => {
	if (!token) {
		room.value = 'notfound'
		return
	}
	media.request()
	room.value = await roomExists(token).catch(() => true) ? 'ready' : 'notfound'
	if (room.value === 'notfound') {
		media.stop()
	}
})

function toggle(device: 'mic' | 'cam') {
	if (!granted.value) {
		media.request() // the badge means "no access": clicking asks again
		return
	}
	if (device === 'mic') {
		micOn.value = !micOn.value
	} else {
		camOn.value = !camOn.value
	}
}

async function join() {
	if (!canJoin.value) {
		return
	}
	room.value = 'joining'
	save('talk_assistant.micEnabled', String(micOn.value))
	save('talk_assistant.camEnabled', String(camOn.value))
	for (const [key, id] of [['audioInputId', media.audioInputId.value], ['videoInputId', media.videoInputId.value], ['audioOutputId', audioOutputId.value]] as const) {
		if (id) {
			save('talk_assistant.' + key, id)
		}
	}
	const devices = granted.value
		? {
				audioInput: findDevice('audioinput', media.audioInputId.value),
				videoInput: findDevice('videoinput', media.videoInputId.value),
				audioOutput: findDevice('audiooutput', audioOutputId.value),
			}
		: {}
	if (isGuest) {
		save('talk_assistant.guestName', name.value.trim())
	}
	// Read the stream state before stopping it: stop() clears the stream.
	const joinMicOn = micOn.value && (!granted.value || media.hasAudio.value)
	const joinCamOn = camOn.value && granted.value && media.hasVideo.value
	media.stop() // release devices so Talk can claim them
	await handoff(token!, {
		guestName: isGuest ? name.value.trim() : undefined,
		micOn: joinMicOn,
		camOn: joinCamOn,
		devices,
	})
}
</script>

<template>
	<main class="prejoin">
		<div v-if="room === 'checking'" class="prejoin__center">
			<NcLoadingIcon :size="48" />
		</div>

		<div v-else-if="room === 'notfound'" class="prejoin__center">
			<h1>{{ t('talk_assistant', 'This meeting has ended or the link is wrong') }}</h1>
			<NcButton v-if="!isGuest" :href="generateUrl('/apps/talk_assistant/')">
				{{ t('talk_assistant', 'Back to home') }}
			</NcButton>
		</div>

		<div v-else-if="media.state.value === 'insecure'" class="prejoin__center">
			<h1>{{ t('talk_assistant', 'Video calls need a secure connection') }}</h1>
			<p>{{ t('talk_assistant', 'Open this link with https:// to join.') }}</p>
		</div>

		<div v-else class="prejoin__layout">
			<section class="tile" :aria-label="t('talk_assistant', 'Camera preview')">
				<video v-show="showVideo"
					ref="video"
					class="tile__video"
					autoplay
					muted
					playsinline />

				<div v-if="!showVideo" class="tile__message">
					<template v-if="media.state.value === 'asking'">
						<p class="tile__title">
							{{ t('talk_assistant', 'Allow access to your camera and microphone') }}
						</p>
						<p>{{ t('talk_assistant', 'Click "Allow" in your browser\'s prompt so others can see and hear you.') }}</p>
					</template>
					<template v-else-if="media.state.value === 'dismissed'">
						<p class="tile__title">
							{{ t('talk_assistant', 'Do you want people to see and hear you in the meeting?') }}
						</p>
						<NcButton variant="primary" @click="media.request()">
							{{ t('talk_assistant', 'Allow microphone and camera') }}
						</NcButton>
					</template>
					<template v-else-if="media.state.value === 'blocked'">
						<p class="tile__title">
							{{ t('talk_assistant', 'Your browser is blocking your camera and microphone') }}
						</p>
						<details class="tile__help">
							<summary>{{ t('talk_assistant', 'How to allow them') }}</summary>
							<ul>
								<li>{{ t('talk_assistant', 'Chrome, Edge: click the camera icon or the site settings icon in the address bar, then allow camera and microphone.') }}</li>
								<li>{{ t('talk_assistant', 'Firefox: click the permissions icon left of the address, then remove the block.') }}</li>
								<li>{{ t('talk_assistant', 'Safari: Safari menu, Settings for this website, then allow camera and microphone.') }}</li>
							</ul>
						</details>
						<NcButton @click="media.request()">
							{{ t('talk_assistant', 'Try again') }}
						</NcButton>
						<p class="tile__hint">
							{{ t('talk_assistant', 'You can still join with your camera and microphone off.') }}
						</p>
					</template>
					<template v-else-if="media.state.value === 'nodevice'">
						<p class="tile__title">
							{{ t('talk_assistant', 'No camera or microphone found') }}
						</p>
						<NcButton @click="media.request()">
							{{ t('talk_assistant', 'Try again') }}
						</NcButton>
					</template>
					<div v-else class="tile__avatar" aria-hidden="true">
						<template v-if="initials">
							{{ initials }}
						</template>
						<IconAccount v-else :size="48" />
					</div>
				</div>

				<div class="tile__controls">
					<div v-for="control in controls" :key="control.id" class="control">
						<button type="button"
							class="toggle"
							:class="{ 'toggle--off': granted && !control.on }"
							:style="control.id === 'mic' ? { '--level': meterLevel } : undefined"
							:aria-pressed="granted ? control.on : undefined"
							:aria-label="control.label"
							:title="control.label"
							:disabled="granted && !control.available"
							@click="toggle(control.id)">
							<component :is="granted && !control.on ? control.iconOff : control.icon" :size="24" />
							<span v-if="!granted" class="toggle__badge" aria-hidden="true">!</span>
						</button>
						<NcActions v-if="control.groups.length"
							class="control__chevron"
							:aria-label="control.menuLabel"
							:title="control.menuLabel"
							variant="tertiary-no-background">
							<template #icon>
								<IconChevronUp :size="20" fillColor="#fff" />
							</template>
							<template v-for="(group, groupIndex) in control.groups" :key="group.kind">
								<NcActionSeparator v-if="groupIndex > 0" />
								<NcActionCaption :name="group.label" />
								<NcActionRadio v-for="(device, index) in group.devices"
									:key="device.deviceId"
									:name="'talk_assistant-' + group.kind"
									:value="device.deviceId"
									:modelValue="group.selected ?? group.devices[0].deviceId"
									@update:modelValue="media.selectDevice(group.kind, String($event))">
									{{ deviceLabel(device, index) }}
								</NcActionRadio>
							</template>
						</NcActions>
					</div>
				</div>
			</section>

			<form class="panel" @submit.prevent="join">
				<h1>{{ isGuest ? t('talk_assistant', 'What\'s your name?') : t('talk_assistant', 'Ready to join?') }}</h1>
				<NcTextField v-if="isGuest"
					v-model="name"
					:label="t('talk_assistant', 'Your name')"
					autocomplete="name"
					maxlength="64"
					required
					autofocus />
				<p v-else>
					{{ t('talk_assistant', 'Joining as {name}', { name: userDisplayName }) }}
				</p>
				<NcButton type="submit"
					variant="primary"
					size="large"
					wide
					:disabled="!canJoin">
					{{ t('talk_assistant', 'Join now') }}
				</NcButton>
			</form>
		</div>
	</main>
</template>

<style scoped>
.prejoin {
	/* ponytail: escape the base template's layout instead of fighting it */
	position: fixed;
	inset: 0;
	z-index: 1;
	overflow: auto;
	display: flex;
	align-items: center;
	justify-content: center;
	padding: 16px;
	background: var(--color-main-background);
	color: var(--color-main-text);
}

.prejoin__center {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 16px;
	max-width: 480px;
	text-align: center;
}

h1 {
	font-size: 24px;
	font-weight: bold;
}

.prejoin__layout {
	display: grid;
	grid-template-columns: 1fr;
	gap: 32px;
	width: min(1100px, 100%);
	align-items: center;
}

@media (min-width: 900px) {
	.prejoin__layout {
		grid-template-columns: 3fr 2fr;
	}
}

.tile {
	position: relative;
	aspect-ratio: 16 / 9;
	border-radius: var(--border-radius-container-large, 16px);
	overflow: hidden;
	/* Always dark, like a video surface, in light and dark themes */
	background: #202124;
	color: #fff;
}

.tile__video {
	width: 100%;
	height: 100%;
	object-fit: cover;
	transform: scaleX(-1); /* selfie view */
}

.tile__message {
	position: absolute;
	inset: 0 0 88px;
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	gap: 12px;
	padding: 16px 24px 0;
	text-align: center;
	overflow: auto;
}

.tile__title {
	font-size: 18px;
	font-weight: bold;
}

.tile__help {
	max-width: 520px;
	text-align: start;
}

.tile__help summary {
	cursor: pointer;
	text-align: center;
	text-decoration: underline;
}

.tile__help ul {
	margin-top: 8px;
	padding-inline-start: 20px;
	list-style: disc;
}

.tile__hint {
	opacity: .8;
}

.tile__avatar {
	display: flex;
	align-items: center;
	justify-content: center;
	width: 96px;
	height: 96px;
	border-radius: 50%;
	background: var(--color-primary-element);
	color: var(--color-primary-element-text);
	font-size: 40px;
}

.tile__controls {
	position: absolute;
	bottom: 16px;
	left: 0;
	right: 0;
	display: flex;
	justify-content: center;
	gap: 16px;
}

.toggle {
	position: relative;
	display: flex;
	align-items: center;
	justify-content: center;
	width: 56px;
	height: 56px;
	margin: 0;
	padding: 0;
	border: 1px solid rgba(255, 255, 255, .6);
	border-radius: 50%;
	background: rgba(255, 255, 255, .15);
	color: #fff;
	cursor: pointer;
}

.toggle:not(.toggle--off) {
	/* mic level ring, driven by --level (0..1) */
	box-shadow: 0 0 0 calc(var(--level, 0) * 10px) rgba(52, 168, 83, .7);
	transition: box-shadow 60ms linear;
}

.toggle:hover:not(:disabled) {
	background: rgba(255, 255, 255, .3);
}

.toggle:focus-visible {
	outline: 3px solid #fff;
	outline-offset: 2px;
}

.toggle--off {
	border-color: #d93025;
	background: #d93025;
}

.toggle--off:hover:not(:disabled) {
	background: #b3261e;
}

.toggle:disabled {
	opacity: .5;
	cursor: not-allowed;
}

.control {
	display: flex;
	align-items: center;
	border-radius: 28px;
}

.control:has(.control__chevron) {
	/* pill: toggle + chevron, like Meet */
	background: rgba(255, 255, 255, .12);
}

.control__chevron {
	margin-inline: 2px 6px;
}

.toggle__badge {
	position: absolute;
	top: -2px;
	right: -2px;
	width: 20px;
	height: 20px;
	border-radius: 50%;
	background: #f9ab00;
	color: #202124;
	font-size: 14px;
	font-weight: bold;
	line-height: 20px;
}

.panel {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 16px;
	width: min(360px, 100%);
	justify-self: center;
	text-align: center;
}
</style>
