<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup lang="ts">
import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { computed, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { download, fileName, type Invitation, invitationPdf, invitationText, qrPng, qrSvg, when } from './invitation.ts'

const props = defineProps<{ token: string, fromCalendar?: boolean }>()
const emit = defineEmits<{ close: [] }>()

const invitation = ref<Invitation | null>(null)
const failed = ref(false)
const text = ref('')
const copied = ref<'' | 'text' | 'link'>('')
const making = ref(false)

const svg = computed(() => (invitation.value ? qrSvg(invitation.value.url) : ''))
const date = computed(() => (invitation.value ? when(invitation.value) : ''))

onMounted(async () => {
	try {
		const { data } = await axios.get<Invitation>(generateUrl('/apps/talk_assistant/api/meetings/{token}/invitation', { token: props.token }))
		invitation.value = data
		text.value = invitationText(data)
	} catch (e) {
		failed.value = true
		console.error(e)
	}
})

async function copy(what: 'text' | 'link') {
	try {
		await navigator.clipboard.writeText(what === 'text' ? text.value : invitation.value!.url)
		copied.value = what
		window.setTimeout(() => (copied.value = ''), 3000)
	} catch {
		// the text stays selectable
	}
}

async function pdf() {
	making.value = true
	try {
		download(await invitationPdf(invitation.value!), fileName(invitation.value!, 'pdf'))
	} finally {
		making.value = false
	}
}

async function png() {
	download(await qrPng(invitation.value!.url), fileName(invitation.value!, 'png'))
}
</script>

<template>
	<NcDialog :name="invitation ? t('talk_assistant', 'Invitation: {title}', { title: invitation.title }, undefined, { escape: false }) : t('talk_assistant', 'Invitation')"
		size="normal"
		@closing="emit('close')"
		@update:open="(open) => !open && emit('close')">
		<NcLoadingIcon v-if="!invitation && !failed" :size="44" />
		<NcNoteCard v-else-if="failed" type="error" :text="t('talk_assistant', 'Only the organizer or a moderator of this conversation can prepare its invitation.')" />
		<div v-else-if="invitation" class="invite">
			<p v-if="date" class="invite__date">
				{{ date }}
			</p>

			<section class="invite__block">
				<h3>{{ t('talk_assistant', '1. The message') }}</h3>
				<p class="invite__hint">
					{{ fromCalendar
						? t('talk_assistant', 'Paste it into the description of the event in your Calendar, so it goes out with the invitation, or into an e-mail.')
						: t('talk_assistant', 'Paste it into an e-mail, or into the description of a Calendar event.') }}
				</p>
				<textarea v-model="text" class="invite__text" rows="14" :aria-label="t('talk_assistant', 'Invitation text')" />
				<div class="invite__actions">
					<NcButton variant="primary" @click="copy('text')">
						{{ copied === 'text' ? t('talk_assistant', 'Text copied') : t('talk_assistant', 'Copy the text') }}
					</NcButton>
					<NcButton @click="copy('link')">
						{{ copied === 'link' ? t('talk_assistant', 'Link copied') : t('talk_assistant', 'Copy the link only') }}
					</NcButton>
				</div>
			</section>

			<section class="invite__block invite__block--row">
				<!-- eslint-disable-next-line vue/no-v-html -->
				<div class="invite__qr" role="img" :aria-label="t('talk_assistant', 'QR code of the meeting link')" v-html="svg" />
				<div>
					<h3>{{ t('talk_assistant', '2. The QR code') }}</h3>
					<p class="invite__hint">
						{{ t('talk_assistant', 'Guests on a phone or tablet open their camera and point it at the code. Useful on a printed letter.') }}
					</p>
					<NcButton @click="png">
						{{ t('talk_assistant', 'Download the QR code (image)') }}
					</NcButton>
				</div>
			</section>

			<section class="invite__block">
				<h3>{{ t('talk_assistant', '3. The one-page guide (PDF)') }}</h3>
				<p class="invite__hint">
					{{ t('talk_assistant', 'To attach to the e-mail or print: the date, the link and QR code, how to join in 4 steps, the test link and the 3 buttons to remember.') }}
				</p>
				<NcButton :disabled="making" @click="pdf">
					<template v-if="making" #icon>
						<NcLoadingIcon :size="20" />
					</template>
					{{ t('talk_assistant', 'Download the guide (PDF)') }}
				</NcButton>
			</section>
		</div>
	</NcDialog>
</template>

<style scoped>
.invite {
	display: flex;
	flex-direction: column;
	gap: 20px;
	padding-bottom: 12px;
}

.invite__date {
	margin: 0;
	font-weight: bold;
}

.invite__block h3 {
	margin: 0 0 4px;
	font-size: 16px;
}

.invite__block--row {
	display: flex;
	gap: 16px;
	align-items: center;
}

.invite__hint {
	margin: 0 0 8px;
	color: var(--color-text-maxcontrast);
}

.invite__text {
	width: 100%;
	min-height: 220px;
	font-family: inherit;
	resize: vertical;
}

.invite__actions {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	margin-top: 8px;
}

.invite__qr {
	flex: none;
	width: 140px;
	height: 140px;
	border-radius: 8px;
	overflow: hidden;
}

.invite__qr :deep(svg) {
	display: block;
	width: 100%;
	height: 100%;
}

@media (max-width: 560px) {
	.invite__block--row {
		flex-direction: column;
		align-items: flex-start;
	}
}
</style>
