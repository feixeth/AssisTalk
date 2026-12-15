// SPDX-License-Identifier: AGPL-3.0-or-later
// Entry loaded on Talk's pages; see TalkPageListener. Does nothing unless the pre-join page left a flag.
import { assistInCall } from './callAssist.ts'
import { restoreSettingsInTalk, showJoinHintInTalk, showShareNoticeInTalk, startVideoInTalk } from './talkHandoff.ts'

const token = window.location.pathname.match(/\/call\/([a-z0-9]+)/)?.[1]
if (token) {
	restoreSettingsInTalk(token)
	showJoinHintInTalk(token)
	startVideoInTalk(token)
	showShareNoticeInTalk(token)
	assistInCall(token)
}
