// SPDX-License-Identifier: AGPL-3.0-or-later
/**
 * Ready-to-send invitation: plain text (e-mail, calendar event description), QR code, and a
 * one-page PDF guide. Everything is built in the browser; jsPDF is only loaded for the PDF.
 */
import { getLanguage, t } from '@nextcloud/l10n'
import qrcode from 'qrcode-generator'
import { type Brand, rgb, textOn } from './brand.ts'

export interface Invitation {
	token: string
	title: string
	organizer: string
	start: number | null
	end: number | null
	url: string
	testUrl: string
	brand: Brand
}

const locale = getLanguage()
/** Narrow and plain no-break spaces: the PDF's standard font has no glyph for U+202F */
const plain = (text: string) => text.replace(/[  ]/g, ' ')

export function when(inv: Pick<Invitation, 'start' | 'end'>): string {
	if (!inv.start) {
		return ''
	}
	const start = new Date(inv.start * 1000)
	const day = start.toLocaleDateString(locale, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })
	const time = (d: Date) => d.toLocaleTimeString(locale, { hour: '2-digit', minute: '2-digit' })
	const text = inv.end
		? t('talk_assistant', '{day}, from {start} to {end}', { day, start: time(start), end: time(new Date(inv.end * 1000)) })
		: t('talk_assistant', '{day} at {start}', { day, start: time(start) })
	return plain(text.charAt(0).toUpperCase() + text.slice(1))
}

const tr = (text: string, vars: Record<string, string> = {}) => t('talk_assistant', text, vars, undefined, { escape: false })

/** Plain text, ready to paste into an e-mail or the description of a calendar event. */
export function invitationText(inv: Invitation): string {
	const date = when(inv)
	return [
		tr('Hello,'),
		'',
		date
			? tr('You are invited to the online meeting "{title}": {date}.', { title: inv.title, date })
			: tr('You are invited to the online meeting "{title}".', { title: inv.title }),
		'',
		tr('To join, just click this link. A page will guide you step by step:'),
		inv.url,
		'',
		tr('No account or software to install. You need a computer, tablet or phone with a microphone, and a camera if possible.'),
		'',
		tr('You can test your microphone and camera the day before with this link:'),
		inv.testUrl,
		'',
		tr('See you soon,'),
		inv.organizer,
		...(inv.brand.custom ? [inv.brand.name] : []),
	].join('\n')
}

function qr(url: string) {
	const code = qrcode(0, 'M')
	code.addData(url)
	code.make()
	return code
}

/** QR code as an SVG string (4-module quiet zone, black on white). */
export function qrSvg(url: string): string {
	const code = qr(url)
	const n = code.getModuleCount()
	const size = n + 8
	let path = ''
	for (let r = 0; r < n; r++) {
		for (let c = 0; c < n; c++) {
			if (code.isDark(r, c)) {
				path += `M${c + 4} ${r + 4}h1v1h-1z`
			}
		}
	}
	return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${size} ${size}" shape-rendering="crispEdges"><rect width="${size}" height="${size}" fill="#fff"/><path d="${path}" fill="#000"/></svg>`
}

/** QR code as a PNG file, for e-mails and documents. */
export async function qrPng(url: string, pixels = 600): Promise<Blob> {
	const code = qr(url)
	const n = code.getModuleCount()
	const scale = Math.max(1, Math.floor(pixels / (n + 8)))
	const canvas = document.createElement('canvas')
	canvas.width = canvas.height = (n + 8) * scale
	const ctx = canvas.getContext('2d')!
	ctx.fillStyle = '#fff'
	ctx.fillRect(0, 0, canvas.width, canvas.height)
	ctx.fillStyle = '#000'
	for (let r = 0; r < n; r++) {
		for (let c = 0; c < n; c++) {
			if (code.isDark(r, c)) {
				ctx.fillRect((c + 4) * scale, (r + 4) * scale, scale, scale)
			}
		}
	}
	return new Promise((resolve, reject) => canvas.toBlob((blob) => (blob ? resolve(blob) : reject(new Error('png'))), 'image/png'))
}

export function fileName(inv: Invitation, extension: string): string {
	const base = (tr('Invitation') + ' - ' + inv.title).replace(/[\\/:*?"<>|\n\r]+/g, ' ').trim().slice(0, 80)
	return base + '.' + extension
}

export function download(blob: Blob, name: string) {
	const link = document.createElement('a')
	link.href = URL.createObjectURL(blob)
	link.download = name
	document.body.append(link)
	link.click()
	link.remove()
	window.setTimeout(() => URL.revokeObjectURL(link.href), 10_000)
}

function readableOnWhite(color: [number, number, number]): [number, number, number] {
	let c = color
	for (let i = 0; i < 12 && textOn('#' + c.map((v) => v.toString(16).padStart(2, '0')).join('')) !== '#ffffff'; i++) {
		c = c.map((v) => Math.round(v * 0.85)) as [number, number, number]
	}
	return c
}

/** The organisation's logo as a data URL for jsPDF, with its aspect ratio. */
async function loadLogo(url: string): Promise<{ data: string, format: 'PNG' | 'JPEG', ratio: number }> {
	const blob = await (await fetch(url, { credentials: 'same-origin' })).blob()
	const format = blob.type === 'image/jpeg' ? 'JPEG' : 'PNG'
	const data = await new Promise<string>((resolve, reject) => {
		const reader = new FileReader()
		reader.onload = () => resolve(reader.result as string)
		reader.onerror = reject
		reader.readAsDataURL(blob)
	})
	const img = new Image()
	img.src = data
	await img.decode()
	return { data, format, ratio: img.naturalWidth / img.naturalHeight }
}

/** One A4 page: what, when, the link and QR code, how to join, the test link, the 3 buttons. */
export async function invitationPdf(inv: Invitation): Promise<Blob> {
	const { jsPDF } = await import('jspdf')
	const doc = new jsPDF({ unit: 'mm', format: 'a4' })
	const W = 210
	const M = 18
	const brandColor = rgb(inv.brand.color)
	// accents on white (links, step numbers) need contrast: the organisation's colour, darkened if too light
	const teal = readableOnWhite(brandColor)
	const tint = brandColor.map((c) => Math.round(255 - (255 - c) * 0.1)) as [number, number, number]
	const ink: [number, number, number] = [20, 37, 42]
	const muted: [number, number, number] = [68, 87, 92]
	const text = (value: string, x: number, y: number, size: number, opts: { bold?: boolean, color?: [number, number, number], width?: number, align?: 'left' | 'center' | 'right' } = {}) => {
		doc.setFont('helvetica', opts.bold ? 'bold' : 'normal')
		doc.setFontSize(size)
		doc.setTextColor(...(opts.color ?? ink))
		const lines: string[] = opts.width ? doc.splitTextToSize(plain(value), opts.width) : [plain(value)]
		doc.text(lines, x, y, { align: opts.align ?? 'left', baseline: 'top' })
		return y + lines.length * size * 0.42
	}

	// Header band in the organisation's colour, its logo on a white tile, its name
	const onBand = rgb(textOn(inv.brand.color))
	doc.setFillColor(...brandColor)
	doc.rect(0, 0, W, 30, 'F')
	text(tr('Your online meeting'), M, 9, 22, { bold: true, color: onBand })
	let nameRight = W - M
	const logo = inv.brand.logoUrl ? await loadLogo(inv.brand.logoUrl).catch(() => null) : null
	if (logo) {
		const h = 18
		const w = Math.min(50, h * logo.ratio)
		const imgH = w / logo.ratio
		doc.setFillColor(255, 255, 255)
		doc.roundedRect(W - M - w - 4, 6 - 2 + (h - imgH) / 2, w + 4, imgH + 4, 2, 2, 'F')
		doc.addImage(logo.data, logo.format, W - M - w - 2, 6 + (h - imgH) / 2, w, imgH)
		nameRight = W - M - w - 8
	}
	// a logo usually carries the name already: then the name moves to the footer
	const nameLines: string[] = doc.setFont('helvetica', 'normal').setFontSize(11).splitTextToSize(plain(inv.brand.name), Math.max(30, nameRight - 110))
	doc.setTextColor(...onBand)
	doc.text(logo ? [] : nameLines.slice(0, 2), nameRight, 15 - (Math.min(nameLines.length, 2) - 1) * 2.3, { align: 'right', baseline: 'middle' })

	// What and when
	let y = 40
	y = text(inv.title, M, y, 18, { bold: true, width: W - 2 * M }) + 3
	const date = when(inv)
	if (date) {
		y = text(date, M, y, 13, { width: W - 2 * M }) + 1
	}
	if (inv.organizer) {
		y = text(tr('Organised by {name}', { name: inv.organizer }), M, y, 12, { color: muted, width: W - 2 * M }) + 1
	}

	// QR code + link
	y += 6
	const code = qr(inv.url)
	const n = code.getModuleCount()
	const qrSize = 58
	const cell = qrSize / n
	doc.setDrawColor(201, 212, 213)
	doc.setLineWidth(0.4)
	doc.roundedRect(M - 2, y - 2, qrSize + 4, qrSize + 4, 3, 3, 'S')
	doc.setFillColor(0, 0, 0)
	for (let r = 0; r < n; r++) {
		for (let c = 0; c < n; c++) {
			if (code.isDark(r, c)) {
				doc.rect(M + c * cell, y + r * cell, cell + 0.02, cell + 0.02, 'F')
			}
		}
	}
	const right = M + qrSize + 12
	const rightWidth = W - M - right
	let ry = y + 2
	ry = text(tr('On a phone or tablet'), right, ry, 13, { bold: true, width: rightWidth }) + 1
	ry = text(tr('Open the camera and point it at the square: tap the link that appears.'), right, ry, 11.5, { width: rightWidth }) + 6
	ry = text(tr('On a computer'), right, ry, 13, { bold: true, width: rightWidth }) + 1
	ry = text(tr('Type this address in your browser, or click it in the e-mail you received:'), right, ry, 11.5, { width: rightWidth }) + 1.5
	text(inv.url, right, ry, 10.5, { color: teal, width: rightWidth })
	doc.link(right, ry - 1, rightWidth, 10, { url: inv.url })
	y += qrSize + 12

	// How to join
	y = text(tr('How to join'), M, y, 15, { bold: true }) + 3
	const steps = [
		tr('Open the link, or scan the square above.'),
		tr('Type your name.'),
		tr('When your browser asks, click "Allow" for the microphone and the camera. The page explains everything, and helps you if something is blocked.'),
		tr('Click "Enter the meeting".'),
	]
	steps.forEach((step, i) => {
		doc.setFillColor(...teal)
		doc.circle(M + 4, y + 3.2, 4, 'F')
		text(String(i + 1), M + 4, y + 0.9, 11, { bold: true, color: [255, 255, 255], align: 'center' })
		y = Math.max(text(step, M + 12, y, 12, { width: W - 2 * M - 12 }), y + 8) + 3
	})

	// Test the day before
	y += 3
	doc.setFillColor(...tint)
	const boxTop = y
	const testLines = doc.splitTextToSize(plain(inv.testUrl), W - 2 * M - 10).length
	doc.roundedRect(M, boxTop, W - 2 * M, 20 + testLines * 4.5, 3, 3, 'F')
	y = text(tr('The day before: test your microphone and camera'), M + 5, boxTop + 4, 12.5, { bold: true }) + 1
	y = text(inv.testUrl, M + 5, y, 10.5, { color: teal, width: W - 2 * M - 10 })
	doc.link(M + 5, y - 5, W - 2 * M - 10, 6, { url: inv.testUrl })
	y = boxTop + 20 + testLines * 4.5 + 8

	// The 3 buttons
	y = text(tr('In the meeting, remember these 3 buttons:'), M, y, 13, { bold: true }) + 4
	const buttons: [string, [number, number, number]][] = [
		[tr('Turn your microphone off or on'), [80, 95, 100]],
		[tr('Turn your camera on or off'), [80, 95, 100]],
		[tr('Leave the meeting'), [198, 40, 40]],
	]
	const colW = (W - 2 * M) / 3
	buttons.forEach(([label, color], i) => {
		const cx = M + colW * i + colW / 2
		doc.setFillColor(...color)
		doc.circle(cx, y + 6, 6, 'F')
		doc.setDrawColor(255, 255, 255)
		doc.setLineWidth(0.9)
		if (i === 0) { // microphone
			doc.roundedRect(cx - 1.4, y + 2.4, 2.8, 4.6, 1.4, 1.4, 'S')
			doc.line(cx, y + 8.2, cx, y + 9.6)
		} else if (i === 1) { // camera
			doc.rect(cx - 3.2, y + 4.2, 4.4, 3.6, 'S')
			doc.triangle(cx + 1.4, y + 6, cx + 3.4, y + 4.4, cx + 3.4, y + 7.6, 'S')
		} else { // hang up
			doc.line(cx - 3, y + 6.8, cx + 3, y + 6.8)
		}
		text(label, cx, y + 14, 10.5, { align: 'center', width: colW - 6 })
	})

	// Footer
	if (inv.brand.custom || logo) {
		text(inv.brand.name, W / 2, 278, 10.5, { bold: true, color: muted, align: 'center', width: W - 2 * M })
	}
	text(tr('No account or software to install. Nothing is recorded during the checks.'), W / 2, 284, 9.5, { color: muted, align: 'center', width: W - 2 * M })
	return doc.output('blob')
}
