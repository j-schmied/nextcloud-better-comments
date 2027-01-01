/**
 * Turns comments into files for spreadsheets, DaVinci Resolve and Final Cut Pro.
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

	/** Without line breaks and the characters that XML does not allow */
	const line = (text) => text.replace(/\s+/g, ' ').replace(/[\p{Cc}\p{Cs}\uFFFE\uFFFF]/gu, '').trim()

	/**
	 * One marker for all comments at the same position, because editors have room for one per frame.
	 * Timelines in Resolve start at one hour and timecode ends after 24, so 23 hours are left
	 */
	function markersOf(threads) {
		const positions = new Set(threads.map(({ comment }) => comment.position).filter((position) => position !== null && position < 23 * 3600))
		return [...positions].map((position) => {
			const here = threads.filter(({ comment }) => comment.position === position)
			return {
				position,
				entries: here.flatMap(({ comment, replies }) => [comment, ...replies]),
				done: here.every(({ comment }) => comment.done),
			}
		})
	}

	const withAuthor = (entry) => authorOf(entry) + ': ' + entry.text
	/** The dot only separates, or a guest could write a text that looks like comments of others */
	const join = (texts) => texts.map((text) => text.replace(/[•∙●⦁⸱‧・᛫]/g, '·')).join(' • ')

	/**
	 * Empty without positions. Resolve reads the line below each event as "note |C:color |M:name |D:frames".
	 *
	 * shortcut: the frame rate is unknown, so every marker is on the first frame of its second.
	 * At 23.976, 29.97 and 59.94 fps timecode is slower than the clock, by 3.6 seconds per hour.
	 */
	function edl(threads, title) {
		const plain = (text) => line(text.replaceAll('|', '/'))
		const events = markersOf(threads).map(({ position, entries: [first, ...others], done }, index) => {
			const time = timecode(3600 + position)
			const range = time + ':00 ' + time + ':01'
			return String(index + 1).padStart(3, '0') + '  001      V     C        ' + range + ' ' + range + '  \n'
				+ ' ' + plain(join([first.text, ...others.map(withAuthor)]))
				+ ' |C:ResolveColor' + (done ? 'Green' : 'Blue') + ' |M:' + plain(authorOf(first)) + ' |D:1\n'
		})
		return events.length === 0 ? '' : ['TITLE: ' + plain(title) + '\nFCM: NON-DROP FRAME\n', ...events].join('\n')
	}

	/**
	 * Empty without positions. Markers in Final Cut belong to a clip, so this is an empty,
	 * transparent one to put above the video. Its times are real seconds at any frame rate.
	 */
	function fcpxml(threads, title) {
		const markers = markersOf(threads)
		if (!markers.length) {
			return ''
		}
		const attribute = (text) => line(text).replace(/[&<>"]/g, (character) => '&#' + character.charCodeAt(0) + ';')
		const name = attribute(title)
		const duration = Math.max(...markers.map(({ position }) => position)) + 1 + 's'
		return `<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE fcpxml>
<fcpxml version="1.8">
	<resources>
		<format id="r1" name="FFVideoFormat1080p25" frameDuration="100/2500s" width="1920" height="1080"/>
		<media id="r2" name="${name}">
			<sequence format="r1" duration="${duration}" tcStart="0s" tcFormat="NDF">
				<spine>
					<gap name="Gap" offset="0s" start="0s" duration="${duration}"/>
				</spine>
			</sequence>
		</media>
	</resources>
	<event name="${name}">
		<ref-clip ref="r2" name="${name}" duration="${duration}">
${markers.map(({ position, entries, done }) => `			<marker start="${position}s" duration="100/2500s" value="${attribute(join(entries.map(withAuthor)))}" completed="${done ? 1 : 0}"/>`).join('\n')}
		</ref-clip>
	</event>
</fcpxml>
`
	}

	window.OCA.BetterComments = { csv, edl, fcpxml }
})()
