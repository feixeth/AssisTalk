<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup lang="ts">
import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { ref } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'

type Mode = 'meetings' | 'all' | 'off'
const mode = ref<Mode>(loadState<{ mode: Mode }>('talk_assistant', 'admin').mode)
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

.ta-admin__error {
	color: var(--color-error-text, var(--color-error));
}
</style>
