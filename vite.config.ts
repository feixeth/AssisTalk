// SPDX-License-Identifier: AGPL-3.0-or-later
import { createAppConfig } from '@nextcloud/vite-config'

export default createAppConfig({
	home: 'src/home.ts',
	prejoin: 'src/prejoin.ts',
	talk: 'src/talk.ts',
	admin: 'src/admin.ts',
})
