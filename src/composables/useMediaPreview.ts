// SPDX-License-Identifier: AGPL-3.0-or-later
import { computed, onBeforeUnmount, ref, shallowRef } from 'vue'

/**
 * insecure: no secure context (WebRTC impossible)
 * asking: waiting for the browser prompt
 * dismissed: prompt closed without a choice, asking again re-prompts
 * blocked: denied for this site, only the browser settings can undo it
 * system: the site is allowed but the operating system blocks the browser (macOS / Windows privacy settings)
 * busy: the device is used by another application (or broken)
 * granted / nodevice
 */
export type MediaState = 'insecure' | 'asking' | 'dismissed' | 'blocked' | 'system' | 'busy' | 'granted' | 'nodevice'

async function permissionState(name: 'camera' | 'microphone'): Promise<PermissionState | null> {
	try {
		return (await navigator.permissions.query({ name: name as PermissionName })).state
	} catch {
		return null // not queryable (older Firefox/Safari)
	}
}

function deviceConstraint(id: string | null): MediaTrackConstraints | true {
	return id ? { deviceId: { exact: id } } : true
}

export function useMediaPreview(initial: { audioInputId?: string | null, videoInputId?: string | null } = {}) {
	const supported = window.isSecureContext && !!navigator.mediaDevices?.getUserMedia
	const state = ref<MediaState>(supported ? 'asking' : 'insecure')
	const stream = shallowRef<MediaStream | null>(null)
	const hasAudio = computed(() => !!stream.value?.getAudioTracks().length)
	const hasVideo = computed(() => !!stream.value?.getVideoTracks().length)

	const devices = shallowRef<MediaDeviceInfo[]>([])
	const audioInputId = ref<string | null>(initial.audioInputId ?? null)
	const videoInputId = ref<string | null>(initial.videoInputId ?? null)
	const audioOutputId = ref<string | null>(null)
	// Safari and Firefox (by default) can't route audio to a chosen output.
	const canPickSpeaker = 'setSinkId' in HTMLMediaElement.prototype

	/** Mic input level, 0..1 */
	const level = ref(0)
	let audioContext: AudioContext | null = null
	let frame = 0

	function stopMeter() {
		cancelAnimationFrame(frame)
		audioContext?.close().catch(() => {})
		audioContext = null
		level.value = 0
	}

	function startMeter(media: MediaStream) {
		stopMeter()
		if (!media.getAudioTracks().length || !window.AudioContext) {
			return
		}
		audioContext = new AudioContext()
		const analyser = audioContext.createAnalyser()
		analyser.fftSize = 512
		audioContext.createMediaStreamSource(media).connect(analyser)
		const samples = new Float32Array(analyser.fftSize)
		const tick = () => {
			analyser.getFloatTimeDomainData(samples)
			let sum = 0
			for (const s of samples) {
				sum += s * s
			}
			// RMS speech sits around 0.01-0.2: scale and smooth so the ring moves visibly but calmly.
			const target = Math.min(1, Math.sqrt(sum / samples.length) * 6)
			level.value = level.value * 0.7 + target * 0.3
			frame = requestAnimationFrame(tick)
		}
		tick()
	}

	/** Browsers may start an AudioContext suspended until a user gesture. */
	function resumeMeter() {
		if (audioContext?.state === 'suspended') {
			audioContext.resume().catch(() => {})
		}
	}
	window.addEventListener('pointerdown', resumeMeter)
	window.addEventListener('keydown', resumeMeter)

	async function refreshDevices() {
		try {
			devices.value = await navigator.mediaDevices.enumerateDevices()
		} catch {
			devices.value = []
		}
		// Forget a saved device that is no longer plugged in.
		const ids = new Set(devices.value.map((d) => d.deviceId))
		if (audioInputId.value && !ids.has(audioInputId.value)) {
			audioInputId.value = null
		}
		if (videoInputId.value && !ids.has(videoInputId.value)) {
			videoInputId.value = null
		}
	}

	function stop() {
		stopMeter()
		stream.value?.getTracks().forEach((track) => track.stop())
		stream.value = null
	}

	async function request() {
		if (!supported) {
			return
		}
		stop()
		state.value = 'asking'
		const audio = deviceConstraint(audioInputId.value)
		const video = deviceConstraint(videoInputId.value)
		// Fall back to one device when the other is missing (e.g. no webcam).
		for (const constraints of [{ audio, video }, { audio }, { video }]) {
			try {
				stream.value = await navigator.mediaDevices.getUserMedia(constraints)
				state.value = 'granted'
				// Labels are only exposed once access is granted; record what we actually got.
				audioInputId.value = stream.value.getAudioTracks()[0]?.getSettings().deviceId ?? audioInputId.value
				videoInputId.value = stream.value.getVideoTracks()[0]?.getSettings().deviceId ?? videoInputId.value
				startMeter(stream.value)
				await refreshDevices()
				return
			} catch (e) {
				const name = (e as DOMException).name
				if (name === 'OverconstrainedError') {
					// A saved device vanished: retry with the defaults.
					audioInputId.value = null
					videoInputId.value = null
					return request()
				}
				if (name === 'NotFoundError') {
					continue
				}
				if (name === 'NotAllowedError') {
					const perms = await Promise.all([permissionState('camera'), permissionState('microphone')])
					state.value = perms.includes('prompt')
						? 'dismissed'
						: perms.every((p) => p === 'granted') ? 'system' : 'blocked'
				} else if (name === 'NotReadableError' || name === 'AbortError') {
					state.value = 'busy'
				} else {
					state.value = 'blocked'
				}
				return
			}
		}
		state.value = 'nodevice'
	}

	async function selectDevice(kind: MediaDeviceKind, id: string) {
		if (kind === 'audiooutput') {
			audioOutputId.value = id
			return
		}
		if (kind === 'audioinput') {
			audioInputId.value = id
		} else {
			videoInputId.value = id
		}
		await request()
	}

	function setEnabled(kind: 'audio' | 'video', enabled: boolean) {
		stream.value?.getTracks().filter((track) => track.kind === kind).forEach((track) => {
			track.enabled = enabled
		})
	}

	navigator.mediaDevices?.addEventListener?.('devicechange', refreshDevices)
	onBeforeUnmount(() => {
		stop()
		navigator.mediaDevices?.removeEventListener?.('devicechange', refreshDevices)
		window.removeEventListener('pointerdown', resumeMeter)
		window.removeEventListener('keydown', resumeMeter)
	})

	/** true when the browser already remembers an "Allow" for both devices (no prompt will show) */
	async function alreadyAllowed(): Promise<boolean> {
		const perms = await Promise.all([permissionState('camera'), permissionState('microphone')])
		return perms.every((p) => p === 'granted')
	}

	return {
		alreadyAllowed,
		state, stream, hasAudio, hasVideo,
		devices, audioInputId, videoInputId, audioOutputId, canPickSpeaker, level,
		request, stop, setEnabled, selectDevice,
	}
}
