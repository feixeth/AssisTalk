<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup lang="ts">
import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { computed, onMounted, ref } from 'vue'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import IconLink from 'vue-material-design-icons/Link.vue'
import IconVideo from 'vue-material-design-icons/Video.vue'
import InvitationDialog from './InvitationDialog.vue'
import { when } from './invitation.ts'
import { handoff } from './talkHandoff.ts'

// ---------- coming meetings (created here or found in the user's calendars) ----------
interface Upcoming { token: string, title: string, start: number | null, end: number | null, recurring: boolean, source: 'assistalk' | 'calendar', url: string }
const upcoming = ref<Upcoming[] | null>(null)
const inviting = ref<{ token: string, fromCalendar: boolean } | null>(null)
async function loadUpcoming() {
	try {
		const { data } = await axios.get<{ meetings: Upcoming[] }>(generateUrl('/apps/talk_assistant/api/meetings'))
		upcoming.value = data.meetings
	} catch (e) {
		upcoming.value = []
		console.error(e)
	}
}
onMounted(loadUpcoming)
const upcomingRows = computed(() => (upcoming.value ?? []).map((m) => ({
	...m,
	date: m.start ? when(m) : (m.recurring ? t('talk_assistant', 'Recurring meeting') : t('talk_assistant', 'No date')),
})))

const meeting = ref<{ token: string, url: string, name: string } | null>(null)
const { canCreate, talkAvailable } = loadState<{ canCreate: boolean, talkAvailable: boolean }>('talk_assistant', 'home', { canCreate: true, talkAvailable: true })
/** keep the link working for good (recurring meeting); otherwise Talk expires the room after inactivity */
const permanent = ref(false)
/** "for later" form: title and start shown to guests */
const planning = ref(false)
const title = ref('')
const startLocal = ref('')
const duration = ref(60)
const loading = ref(false)
const error = ref('')
const copied = ref(false)
/** "Test my microphone and camera": one link for every meeting, to send the day before */
const testUrl = window.location.origin + generateUrl('/apps/talk_assistant/test')
const testCopied = ref(false)
async function copyTestLink() {
	try {
		await navigator.clipboard.writeText(testUrl)
		testCopied.value = true
	} catch {
		// the field stays selectable
	}
}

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
	const start = !instant && startLocal.value ? Math.floor(new Date(startLocal.value).getTime() / 1000) : null
	const body = instant ? {} : { title: title.value.trim(), start, end: start ? start + duration.value * 60 : null, permanent: permanent.value }
	const request = axios.post(generateUrl('/apps/talk_assistant/api/meetings'), body).then((response) => response.data)
	const linkCopied = instant ? copyWhenReady(request.then((data) => data.url)) : Promise.resolve(false)
	try {
		const data = await request
		if (instant) {
			// Host skips the pre-join page: no name to enter, mic and camera follow the last pre-join choice.
			let micOn = true
			let camOn = true
			try {
				micOn = localStorage.getItem('talk_assistant.micEnabled') !== 'false'
				camOn = localStorage.getItem('talk_assistant.camEnabled') !== 'false'
			} catch {
				// storage blocked: default to both on
			}
			// The TalkAssistant link (not Talk's) is shown again on Talk's page by talk.ts.
			await handoff(data.token, { micOn, camOn, shareLink: data.url, linkCopied: await linkCopied })
			return // page navigates away; keep the button disabled
		}
		meeting.value = data
		loadUpcoming()
		planning.value = false
		title.value = ''
		startLocal.value = ''
		permanent.value = false
	} catch (e) {
		error.value = t('talk_assistant', 'Could not create the meeting')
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
	<NcContent appName="talk_assistant">
		<NcAppContent>
			<main class="home">
				<h2>{{ t('talk_assistant', 'Meetings') }}</h2>
				<NcNoteCard v-if="!canCreate"
					type="info"
					:text="talkAvailable
						? t('talk_assistant', 'Your administrator has not allowed you to create conversations in Talk.')
						: t('talk_assistant', 'Nextcloud Talk is not available on this server.')" />
				<NcActions v-else
					:menuName="t('talk_assistant', 'New meeting')"
					variant="primary"
					:disabled="loading">
					<NcActionButton closeAfterClick @click="createMeeting(true)">
						<template #icon>
							<IconVideo :size="20" />
						</template>
						{{ t('talk_assistant', 'Start an instant meeting') }}
					</NcActionButton>
					<NcActionButton closeAfterClick @click="planning = true; meeting = null">
						<template #icon>
							<IconLink :size="20" />
						</template>
						{{ t('talk_assistant', 'Create a meeting for later') }}
					</NcActionButton>
				</NcActions>
				<form v-if="planning" class="home__plan" @submit.prevent="createMeeting(false)">
					<NcTextField v-model="title"
						:label="t('talk_assistant', 'Meeting title (seen by your guests)')"
						maxlength="200" />
					<label class="home__field">
						<span>{{ t('talk_assistant', 'Date and time (optional)') }}</span>
						<input v-model="startLocal" type="datetime-local">
					</label>
					<label v-if="startLocal" class="home__field">
						<span>{{ t('talk_assistant', 'Duration') }}</span>
						<select v-model.number="duration">
							<option :value="30">{{ t('talk_assistant', '30 minutes') }}</option>
							<option :value="60">{{ t('talk_assistant', '1 hour') }}</option>
							<option :value="90">{{ t('talk_assistant', '1 hour 30') }}</option>
							<option :value="120">{{ t('talk_assistant', '2 hours') }}</option>
						</select>
					</label>
					<NcCheckboxRadioSwitch v-model="permanent" type="switch">
						{{ t('talk_assistant', 'Permanent link (recurring meeting)') }}
					</NcCheckboxRadioSwitch>
					<p class="home__hint">
						{{ permanent
							? t('talk_assistant', 'The link keeps working until you delete the conversation in Talk.')
							: t('talk_assistant', 'The link stops working after 4 weeks without activity once the meeting is over.') }}
					</p>
					<div class="home__actions">
						<NcButton @click="planning = false">
							{{ t('talk_assistant', 'Cancel') }}
						</NcButton>
						<NcButton type="submit" variant="primary" :disabled="loading">
							{{ t('talk_assistant', 'Create the link') }}
						</NcButton>
					</div>
				</form>
				<NcNoteCard v-if="error" type="error" :text="error" />
				<section v-if="meeting" class="home__result">
					<strong>{{ meeting.name }}</strong>
					<code>{{ meeting.token }}</code>
					<input :value="meeting.url" readonly :aria-label="t('talk_assistant', 'Meeting link')" @focus="$event.target.select()">
					<div class="home__actions">
						<NcButton @click="copyLink">
							{{ copied ? t('talk_assistant', 'Link copied') : t('talk_assistant', 'Copy link') }}
						</NcButton>
						<NcButton @click="inviting = { token: meeting.token, fromCalendar: false }">
							{{ t('talk_assistant', 'Prepare the invitation') }}
						</NcButton>
						<NcButton variant="primary" :href="meeting.url">
							{{ t('talk_assistant', 'Join now') }}
						</NcButton>
					</div>
				</section>
				<section v-if="upcomingRows.length" class="home__list">
					<h3>{{ t('talk_assistant', 'Your coming meetings') }}</h3>
					<p class="home__hint">
						{{ t('talk_assistant', 'Created here or in your Calendar with a Talk conversation. Prepare a ready-to-send invitation for each.') }}
					</p>
					<ul>
						<li v-for="m in upcomingRows" :key="m.token" class="home__item">
							<div class="home__item-text">
								<strong>{{ m.title }}</strong>
								<span>{{ m.date }}</span>
								<span class="home__badge">{{ m.source === 'calendar' ? t('talk_assistant', 'Calendar') : t('talk_assistant', 'AssisTalk') }}</span>
							</div>
							<NcButton @click="inviting = { token: m.token, fromCalendar: m.source === 'calendar' }">
								{{ t('talk_assistant', 'Invitation') }}
							</NcButton>
						</li>
					</ul>
				</section>
				<InvitationDialog v-if="inviting"
					:token="inviting.token"
					:fromCalendar="inviting.fromCalendar"
					@close="inviting = null" />
				<section class="home__test">
					<h3>{{ t('talk_assistant', 'Help your guests get ready') }}</h3>
					<p class="home__hint">
						{{ t('talk_assistant', 'Send this link the day before: your guests check their microphone and camera, step by step, without joining any meeting. It works for all meetings, including those created in the Calendar.') }}
					</p>
					<input :value="testUrl" readonly :aria-label="t('talk_assistant', 'Equipment test link')" @focus="$event.target.select()">
					<div class="home__actions">
						<NcButton @click="copyTestLink">
							{{ testCopied ? t('talk_assistant', 'Link copied') : t('talk_assistant', 'Copy link') }}
						</NcButton>
						<NcButton variant="tertiary" :href="testUrl" target="_blank">
							{{ t('talk_assistant', 'Try it') }}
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

.home__list {
	display: flex;
	flex-direction: column;
	gap: 8px;
	width: min(560px, 100%);
	margin-top: 24px;
}

.home__list h3,
.home__list .home__hint {
	margin: 0;
}

.home__list ul {
	display: flex;
	flex-direction: column;
	gap: 8px;
	margin: 0;
	padding: 0;
	list-style: none;
}

.home__item {
	display: flex;
	gap: 12px;
	align-items: center;
	justify-content: space-between;
	padding: 12px 14px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large, 10px);
}

.home__item-text {
	display: flex;
	flex-direction: column;
	gap: 2px;
	min-width: 0;
}

.home__item-text span {
	color: var(--color-text-maxcontrast);
}

.home__badge {
	align-self: flex-start;
	padding: 0 8px;
	border-radius: 10px;
	background: var(--color-background-dark);
	font-size: 12px;
}

.home__test {
	display: flex;
	flex-direction: column;
	gap: 8px;
	width: min(480px, 100%);
	margin-top: 24px;
	padding-top: 24px;
	border-top: 1px solid var(--color-border);
}

.home__test h3 {
	margin: 0;
}

.home__test .home__hint {
	margin: 0;
}

.home__test input {
	width: 100%;
}

.home__plan {
	display: flex;
	flex-direction: column;
	gap: 12px;
	width: min(480px, 100%);
}

.home__field {
	display: flex;
	flex-direction: column;
	gap: 4px;
}

.home__field input,
.home__field select {
	width: 100%;
	margin: 0;
}

.home__hint {
	margin: -8px 0 0;
	color: var(--color-text-maxcontrast);
}

.home__actions {
	display: flex;
	gap: 8px;
}
</style>
