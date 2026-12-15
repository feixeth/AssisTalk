// SPDX-License-Identifier: AGPL-3.0-or-later
/** The organisation shown to guests (see lib/Service/Branding.php). */
export interface Brand {
	name: string
	color: string
	logoUrl: string | null
	/** the admin set the organisation's own name */
	custom: boolean
}

export function rgb(hex: string): [number, number, number] {
	const m = /^#?([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i.exec(hex)
	return m ? [parseInt(m[1], 16), parseInt(m[2], 16), parseInt(m[3], 16)] : [14, 110, 107]
}

/** White or near-black text, whichever reads better on this colour (WCAG relative luminance). */
export function textOn(hex: string): string {
	const lin = (c: number) => {
		const v = c / 255
		return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4
	}
	const [r, g, b] = rgb(hex)
	const l = 0.2126 * lin(r) + 0.7152 * lin(g) + 0.0722 * lin(b)
	return (1.05 / (l + 0.05)) >= ((l + 0.05) / 0.05) ? '#ffffff' : '#14252a'
}
