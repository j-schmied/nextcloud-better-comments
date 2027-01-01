/**
 * Turns comments into files for spreadsheets and for DaVinci Resolve.
 * Threads are comments without replyTo, each with its replies.
 */
(function() {
	'use strict'

	const APP = 'better_comments'
	const pad = (n) => String(n).padStart(2, '0')
	const timecode = (seconds) => [Math.floor(seconds / 3600), Math.floor(seconds / 60) % 60, seconds % 60].map(pad).join(':')
	const authorOf = ({ author, guest }) => author + (guest ? ' (' + t(APP, 'Guest') + ')' : '')

	function csv(threads, language) {
		// Excel expects semicolons where the comma is the decimal separator, and in Switzerland
		const separator = /-(CH|LI)$/.test(language) || (1.5).toLocaleString(language).includes(',') ? ';' : ','
		// Guests are strangers. The apostrophe keeps spreadsheets from running their text as a formula,
		// also inside a text, because a program that expects another separator starts new cells there
		const cell = (value) => '"' + ('\n' + value).replace(/[,;\t\r\n](?=[\s"]*[=+\-@])/g, "$&'").slice(1).replaceAll('"', '""') + '"'
		const rows = threads.flatMap(({ comment, replies }) => [comment, ...replies].map((entry) => [
			entry.id,
			entry.replyTo ?? '',
			// With hours, or spreadsheets would take minutes for hours
			entry.position === null ? '' : timecode(entry.position),
			authorOf(entry),
			entry.text,
			// Replies are done with their comment
			comment.done ? t(APP, 'Done') : t(APP, 'Open'),
			// Sweden writes dates the way every spreadsheet understands
			new Date(entry.createdAt).toLocaleString('sv'),
		]))
		const header = ['ID', t(APP, 'Reply to'), t(APP, 'Position'), t(APP, 'Author'), t(APP, 'Comment'), t(APP, 'Status'), t(APP, 'Date')]
		// Excel needs the byte order mark to read umlauts
		return '\uFEFF' + [header, ...rows].map((row) => row.map(cell).join(separator) + '\r\n').join('')
	}

	/**
	 * Empty without positions. Resolve reads the line below each event as "note |C:color |M:name |D:frames".
	 *
	 * shortcut: the frame rate is unknown, so every marker is on the first frame of its second.
	 * At 23.976, 29.97 and 59.94 fps timecode is slower than the clock, by 3.6 seconds per hour.
	 */
	function edl(threads, title) {
		// Timelines in Resolve start at one hour, and timecode ends after 24
		const start = 3600
		const end = 24 * 3600
		const line = (text) => text.replaceAll('|', '/').replace(/\s+/g, ' ').trim()
		// Resolve has room for one marker per frame
		const positions = new Set(threads.map(({ comment }) => comment.position).filter((position) => position !== null && start + position < end))
		const events = [...positions].map((position, index) => {
			const here = threads.filter(({ comment }) => comment.position === position)
			const time = timecode(start + position)
			const range = time + ':00 ' + time + ':01'
			const entries = here.flatMap(({ comment, replies }) => [comment, ...replies])
			// The name of the marker already says who wrote the first one
			const note = entries.map((entry, i) => (i ? authorOf(entry) + ': ' : '') + entry.text).join(' / ')
			const color = here.every(({ comment }) => comment.done) ? 'Green' : 'Blue'
			return String(index + 1).padStart(3, '0') + '  001      V     C        ' + range + ' ' + range + '  \n'
				+ ' ' + line(note) + ' |C:ResolveColor' + color + ' |M:' + line(authorOf(entries[0])) + ' |D:1\n'
		})
		return events.length === 0 ? '' : ['TITLE: ' + line(title) + '\nFCM: NON-DROP FRAME\n', ...events].join('\n')
	}

	window.OCA.BetterComments = { csv, edl }
})()
