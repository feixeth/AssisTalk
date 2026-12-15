<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup lang="ts">
import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { ref } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextField from '@nextcloud/vue/components/NcTextField'

type Mode = 'meetings' | 'all' | 'off'
interface BrandingState { name: string, color: string, logoUrl: string | null, defaultName: string, defaultColor: string }
const initial = loadState<{ mode: Mode, branding: BrandingState }>('talk_assistant', 'admin')
const mode = ref<Mode>(initial.mode)

// ---------- organisation shown to guests ----------
const branding = ref<BrandingState>(initial.branding)
const brandName = ref(initial.branding.name)
const brandColor = ref(initial.branding.color)
const brandStatus = ref<'' | 'saved' | 'error' | 'size' | 'type'>('')
const brandBusy = ref(false)
const logoInput = ref<HTMLInputElement | null>(null)

async function brandRequest(run: () => Promise<{ data: BrandingState }>) {
	brandBusy.value = true
	brandStatus.value = ''
	try {
		branding.value = (await run()).data
		brandStatus.value = 'saved'
	} catch (e) {
		const code = (e as { response?: { data?: { error?: string } } }).response?.data?.error
		brandStatus.value = code === 'size' || code === 'type' ? code : 'error'
		console.error(e)
	}
	brandBusy.value = false
}

function saveBrand() {
	brandRequest(() => axios.put(generateUrl('/apps/talk_assistant/api/settings/branding'), { name: brandName.value, color: brandColor.value }))
}

function resetColor() {
	brandColor.value = ''
	saveBrand()
}

function uploadLogo(event: Event) {
	const file = (event.target as HTMLInputElement).files?.[0]
	if (!file) {
		return
	}
	const form = new FormData()
	form.append('logo', file)
	brandRequest(() => axios.post(generateUrl('/apps/talk_assistant/api/settings/logo'), form))
	;(event.target as HTMLInputElement).value = ''
}

function removeLogo() {
	brandRequest(() => axios.delete(generateUrl('/apps/talk_assistant/api/settings/logo')))
}
const saving = ref(false)
const testUrl = window.location.origin + generateUrl('/apps/talk_assistant/test')
const status = ref<'' | 'saved' | 'error'>('')

const options: { value: Mode, label: string, help: string }[] = [
	{
		value: 'meetings',
		label: t('talk_assistant', 'Meetings (recommended)'),
		help: t('talk_assistant', 'Meetings created in the Calendar ("Add Talk conversation", public), with AssisTalk or as instant meetings in Talk.'),
	},
	{
		value: 'all',
		label: t('talk_assistant', 'All public conversations'),
		help: t('talk_assistant', 'Every public Talk link, including conversations shared with "Copy link". Not file or password-share conversations.'),
	},
	{
		value: 'off',
		label: t('talk_assistant', 'Only AssisTalk links'),
		help: t('talk_assistant', 'Plain Talk links open Talk as usual.'),
	},
]

async function save(value: Mode) {
	const previous = mode.value
	mode.value = value
	saving.value = true
	status.value = ''
	try {
		await axios.put(generateUrl('/apps/talk_assistant/api/settings'), { guestRedirect: value })
		status.value = 'saved'
	} catch (e) {
		mode.value = previous
		status.value = 'error'
		console.error(e)
	}
	saving.value = false
}
</script>

<template>
	<NcSettingsSection :name="t('talk_assistant', 'AssisTalk: guided path for guests')"
		:description="t('talk_assistant', 'Guests who open one of these Talk links (from an invitation, the Calendar…) first go through the AssisTalk steps: name, microphone and camera check, help if the browser blocks them. Signed-in users go straight to Talk.')">
		<NcCheckboxRadioSwitch v-for="option in options"
			:key="option.value"
			type="radio"
			name="talk_assistant_guest_redirect"
			:value="option.value"
			:modelValue="mode"
			:disabled="saving"
			@update:modelValue="save(option.value)">
			{{ option.label }}
		</NcCheckboxRadioSwitch>
		<p v-for="option in options.filter((o) => o.value === mode)" :key="option.value" class="ta-admin__help">
			{{ option.help }}
		</p>
		<p class="ta-admin__help">
			{{ t('talk_assistant', 'Equipment test page for guests, to send before a meeting:') }}
			<a :href="testUrl" target="_blank" rel="noopener">{{ testUrl }}</a>
		</p>
		<p class="ta-admin__status" role="status">
			<span v-if="status === 'saved'">{{ t('talk_assistant', 'Saved') }}</span>
			<span v-else-if="status === 'error'" class="ta-admin__error">{{ t('talk_assistant', 'Could not save the setting') }}</span>
		</p>
	</NcSettingsSection>

	<NcSettingsSection :name="t('talk_assistant', 'AssisTalk: your organisation')"
		:description="t('talk_assistant', 'Shown to guests on the guided pages, in the invitation text and on the one-page PDF guide. Left empty, the name and colour of this Nextcloud are used.')">
		<form class="ta-brand" @submit.prevent="saveBrand">
			<NcTextField v-model="brandName"
				:label="t('talk_assistant', 'Organisation name')"
				:placeholder="branding.defaultName"
				maxlength="80" />
			<div class="ta-brand__row">
				<label class="ta-brand__color">
					<span>{{ t('talk_assistant', 'Colour') }}</span>
					<input type="color" :value="brandColor || branding.defaultColor" @input="brandColor = ($event.target as HTMLInputElement).value">
				</label>
				<NcButton v-if="brandColor" :disabled="brandBusy" @click="resetColor">
					{{ t('talk_assistant', 'Use the Nextcloud colour') }}
				</NcButton>
				<NcButton type="submit" variant="primary" :disabled="brandBusy">
					{{ t('talk_assistant', 'Save') }}
				</NcButton>
			</div>
		</form>
		<div class="ta-brand__logo">
			<span class="ta-brand__label">{{ t('talk_assistant', 'Logo') }}</span>
			<div class="ta-brand__row">
				<img v-if="branding.logoUrl" :src="branding.logoUrl" :alt="t('talk_assistant', 'Current logo')" class="ta-brand__preview">
				<span v-else class="ta-admin__help">{{ t('talk_assistant', 'No logo: guests see the first letter of the name.') }}</span>
				<input ref="logoInput" type="file" accept="image/png,image/jpeg" hidden @change="uploadLogo">
				<NcButton :disabled="brandBusy" @click="logoInput?.click()">
					{{ branding.logoUrl ? t('talk_assistant', 'Replace the logo') : t('talk_assistant', 'Upload a logo') }}
				</NcButton>
				<NcButton v-if="branding.logoUrl" :disabled="brandBusy" @click="removeLogo">
					{{ t('talk_assistant', 'Remove') }}
				</NcButton>
			</div>
			<p class="ta-admin__help">
				{{ t('talk_assistant', 'PNG or JPEG, 1 MB at most. A wide logo on a white or transparent background works best.') }}
			</p>
		</div>
		<p class="ta-admin__status" role="status">
			<span v-if="brandStatus === 'saved'">{{ t('talk_assistant', 'Saved') }}</span>
			<span v-else-if="brandStatus === 'size'" class="ta-admin__error">{{ t('talk_assistant', 'The logo is too large (1 MB at most).') }}</span>
			<span v-else-if="brandStatus === 'type'" class="ta-admin__error">{{ t('talk_assistant', 'The logo must be a PNG or JPEG image.') }}</span>
			<span v-else-if="brandStatus === 'error'" class="ta-admin__error">{{ t('talk_assistant', 'Could not save the setting') }}</span>
		</p>
	</NcSettingsSection>
</template>

<style scoped>
.ta-admin__help {
	margin-top: 8px;
	color: var(--color-text-maxcontrast);
}
.ta-admin__status {
	min-height: 1.5em;
	margin-top: 4px;
}

.ta-brand {
	display: flex;
	flex-direction: column;
	gap: 12px;
	max-width: 480px;
}

.ta-brand__row {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 12px;
}

.ta-brand__color {
	display: flex;
	align-items: center;
	gap: 8px;
}

.ta-brand__color input {
	width: 48px;
	height: 36px;
	padding: 0;
	border: 1px solid var(--color-border-maxcontrast);
	border-radius: var(--border-radius);
	cursor: pointer;
}

.ta-brand__logo {
	margin-top: 20px;
}

.ta-brand__label {
	display: block;
	margin-bottom: 8px;
	font-weight: bold;
}

.ta-brand__preview {
	max-width: 200px;
	height: 48px;
	object-fit: contain;
	padding: 4px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius);
	background: #fff;
}

.ta-admin__error {
	color: var(--color-error-text, var(--color-error));
}
</style>
