<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup lang="ts">
import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { ref } from 'vue'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import IconLink from 'vue-material-design-icons/Link.vue'
import IconVideo from 'vue-material-design-icons/Video.vue'
import { handoff } from './talkHandoff.ts'

const meeting = ref<{ token: string, url: string, name: string } | null>(null)
const loading = ref(false)
const error = ref('')
const copied = ref(false)

/**
 * Start the clipboard write synchronously inside the click, with the text arriving later:
 * Safari only allows clipboard writes during the user gesture, and the URL needs a request first.
 */
function copyWhenReady(url: Promise<string>): Promise<boolean> {
	try {
		if (window.ClipboardItem) {
			const item = new ClipboardItem({ 'text/plain': url.then((u) => new Blob([u], { type: 'text/plain' })) })
			return navigator.clipboard.write([item]).then(() => true, () => false)
		}
	} catch {
		// fall through to writeText
	}
	return url.then((u) => navigator.clipboard.writeText(u)).then(() => true, () => false)
}

async function createMeeting(instant: boolean) {
	loading.value = true
	error.value = ''
	copied.value = false
	const request = axios.post(generateUrl('/apps/quickmeet/api/meetings')).then((response) => response.data)
	const linkCopied = instant ? copyWhenReady(request.then((data) => data.url)) : Promise.resolve(false)
	try {
		const data = await request
		if (instant) {
			// Host skips the pre-join page: no name to enter, mic and camera follow the last pre-join choice.
			let micOn = true
			let camOn = true
			try {
				micOn = localStorage.getItem('quickmeet.micEnabled') !== 'false'
				camOn = localStorage.getItem('quickmeet.camEnabled') !== 'false'
			} catch {
				// storage blocked: default to both on
			}
			// The QuickMeet link (not Talk's) is shown again on Talk's page by talk.ts.
			await handoff(data.token, { micOn, camOn, shareLink: data.url, linkCopied: await linkCopied })
			return // page navigates away; keep the button disabled
		}
		meeting.value = data
	} catch (e) {
		error.value = t('quickmeet', 'Could not create the meeting')
		console.error(e)
	}
	loading.value = false
}

async function copyLink() {
	await navigator.clipboard.writeText(meeting.value!.url)
	copied.value = true
}
</script>

<template>
	<NcContent appName="quickmeet">
		<NcAppContent>
			<main class="home">
				<h2>{{ t('quickmeet', 'Meetings') }}</h2>
				<NcActions :menuName="t('quickmeet', 'New meeting')"
					variant="primary"
					:disabled="loading">
					<NcActionButton closeAfterClick @click="createMeeting(true)">
						<template #icon>
							<IconVideo :size="20" />
						</template>
						{{ t('quickmeet', 'Start an instant meeting') }}
					</NcActionButton>
					<NcActionButton closeAfterClick @click="createMeeting(false)">
						<template #icon>
							<IconLink :size="20" />
						</template>
						{{ t('quickmeet', 'Create a meeting for later') }}
					</NcActionButton>
				</NcActions>
				<NcNoteCard v-if="error" type="error" :text="error" />
				<section v-if="meeting" class="home__result">
					<strong>{{ meeting.name }}</strong>
					<code>{{ meeting.token }}</code>
					<input :value="meeting.url" readonly :aria-label="t('quickmeet', 'Meeting link')" @focus="$event.target.select()">
					<div class="home__actions">
						<NcButton @click="copyLink">
							{{ copied ? t('quickmeet', 'Link copied') : t('quickmeet', 'Copy link') }}
						</NcButton>
						<NcButton variant="primary" :href="meeting.url">
							{{ t('quickmeet', 'Join now') }}
						</NcButton>
					</div>
				</section>
			</main>
		</NcAppContent>
	</NcContent>
</template>

<style scoped>
.home {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 16px;
	padding: 64px 16px;
}

.home__result {
	display: flex;
	flex-direction: column;
	gap: 8px;
	width: min(480px, 100%);
}

.home__result input {
	width: 100%;
}

.home__actions {
	display: flex;
	gap: 8px;
}
</style>
