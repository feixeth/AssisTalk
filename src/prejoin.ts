// SPDX-License-Identifier: AGPL-3.0-or-later
import { loadState } from '@nextcloud/initial-state'
import { createApp } from 'vue'
import type { Brand } from './brand.ts'
import GuestJoin from './GuestJoin.vue'
import PreJoin from './PreJoin.vue'

const state = loadState<{
	token: string | null
	userDisplayName: string | null
	meeting: { title: string, organizer: string | null, start: number | null, end: number | null } | null
	brand: Brand
	mode?: 'join' | 'test'
}>('talk_assistant', 'prejoin')

// Guests get the guided path; signed-in users keep the quick, single Meet-style screen.
if (state.userDisplayName) {
	createApp(PreJoin).mount('#talk_assistant-prejoin')
} else {
	createApp(GuestJoin, { token: state.token, meeting: state.meeting, brand: state.brand, mode: state.mode ?? 'join' }).mount('#talk_assistant-prejoin')
}
