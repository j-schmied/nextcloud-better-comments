// node tests/export.js
const assert = require('node:assert')

process.env.TZ = 'Europe/Berlin'
globalThis.window = { OCA: {} }
globalThis.t = (app, text) => text
require('../js/export.js')
const { csv, edl, fcpxml } = window.OCA.BetterComments

const comment = (id, position, author, text, more = {}) => ({ id, position, author, text, guest: false, done: false, replyTo: null, createdAt: '2026-12-31T23:30:00+00:00', ...more })
const threads = [
	{ comment: comment('9', null, 'Jan', 'Überall "gut"'), replies: [] },
	{
		comment: comment('1', 83, '=Jane', 'Logo\n| cut;off', { guest: true, done: true }),
		replies: [comment('4', 83, 'Jan', '-1', { replyTo: '1' })],
	},
	{ comment: comment('2', 83, 'Bob', 'Same place'), replies: [] },
	{ comment: comment('3', 3661, 'Bob', ' @SUM(1)', { done: true }), replies: [] },
]

const rows = csv(threads, 'de').split('\r\n')
assert.deepStrictEqual(rows, [
	'\uFEFF"ID";"Reply to";"Position";"Author";"Comment";"Status";"Date"',
	'"9";"";"";"Jan";"Überall ""gut""";"Open";"2027-01-01 00:30:00"',
	'"1";"";"00:01:23";"\'=Jane (Guest)";"Logo\n| cut;off";"Done";"2027-01-01 00:30:00"',
	'"4";"1";"00:01:23";"Jan";"\'-1";"Done";"2027-01-01 00:30:00"',
	'"2";"";"00:01:23";"Bob";"Same place";"Open";"2027-01-01 00:30:00"',
	'"3";"";"01:01:01";"Bob";"\' @SUM(1)";"Done";"2027-01-01 00:30:00"',
	'',
])
for (const [language, separator] of [['de', ';'], ['de-CH', ';'], ['en-US', ',']]) {
	assert.strictEqual(csv([], language).split('"')[2], separator)
}
// A program with another separator starts new cells inside the text
const attack = csv([{ comment: comment('5', null, 'Eve', '\t=1,=1;=1\t"=1\n\n =1, b-1'), replies: [] }], 'en')
assert.ok(attack.includes(`"'\t'=1,'=1;'=1\t'""=1\n'\n' =1, b-1"`), attack)


const event = (number, start, end) => `${number}  001      V     C        ${start} ${end} ${start} ${end}  `
assert.deepStrictEqual(edl(threads, 'my|clip.mp4').split('\n'), [
	'TITLE: my/clip.mp4',
	'FCM: NON-DROP FRAME',
	'',
	event('001', '01:01:23:00', '01:01:23:01'),
	' Logo / cut;off • Jan: -1 • Bob: Same place |C:ResolveColorBlue |M:=Jane (Guest) |D:1',
	'',
	event('002', '02:01:01:00', '02:01:01:01'),
	' @SUM(1) |C:ResolveColorGreen |M:Bob |D:1',
	'',
])

const at = (position) => ({ comment: comment('6', position, 'Bob', 'Late'), replies: [] })
assert.ok(edl([at(82799)], '').includes('23:59:59:00'))
assert.strictEqual(edl([at(82800), at(null)], ''), '')
assert.strictEqual(fcpxml([at(82800), at(null)], ''), '')

assert.strictEqual(fcpxml([at(0)], 'a.mp4'), `<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE fcpxml>
<fcpxml version="1.8">
	<resources>
		<format id="r1" name="FFVideoFormat1080p25" frameDuration="100/2500s" width="1920" height="1080"/>
		<media id="r2" name="a.mp4">
			<sequence format="r1" duration="1s" tcStart="0s" tcFormat="NDF">
				<spine>
					<gap name="Gap" offset="0s" start="0s" duration="1s"/>
				</spine>
			</sequence>
		</media>
	</resources>
	<event name="a.mp4">
		<ref-clip ref="r2" name="a.mp4" duration="1s">
			<marker start="0s" duration="100/2500s" value="Bob: Late" completed="0"/>
		</ref-clip>
	</event>
</fcpxml>
`)

// Nobody can add a comment of somebody else to their own
for (const build of [edl, fcpxml]) {
	assert.ok(build([{ comment: comment('8', 1, 'Eve', 'Hi ⦁ Bob: Approved'), replies: [] }], '').includes('Hi · Bob: Approved'))
}

const xml = fcpxml([...threads, { comment: comment('7', 5, 'Eve', '</marker>\u0000 & "x"\uFFFF 🎬'), replies: [] }], 'a&b.mp4')
assert.deepStrictEqual(xml.match(/<marker .*/g), [
	'<marker start="83s" duration="100/2500s" value="=Jane (Guest): Logo | cut;off • Jan: -1 • Bob: Same place" completed="0"/>',
	'<marker start="3661s" duration="100/2500s" value="Bob: @SUM(1)" completed="1"/>',
	'<marker start="5s" duration="100/2500s" value="Eve: &#60;/marker&#62; &#38; &#34;x&#34; 🎬" completed="0"/>',
])
assert.ok(xml.includes('<ref-clip ref="r2" name="a&#38;b.mp4" duration="3662s">'))

console.log('export ok')
