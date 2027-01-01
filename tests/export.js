// node tests/export.js
const assert = require('node:assert')

process.env.TZ = 'Europe/Berlin'
globalThis.window = { OCA: {} }
globalThis.t = (app, text) => text
require('../js/export.js')
const { csv, edl } = window.OCA.BetterComments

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
	' Logo / cut;off / Jan: -1 / Bob: Same place |C:ResolveColorBlue |M:=Jane (Guest) |D:1',
	'',
	event('002', '02:01:01:00', '02:01:01:01'),
	' @SUM(1) |C:ResolveColorGreen |M:Bob |D:1',
	'',
])

const at = (position) => ({ comment: comment('6', position, 'Bob', 'Late'), replies: [] })
assert.ok(edl([at(82799)], '').includes('23:59:59:00'))
assert.strictEqual(edl([at(82800), at(null)], ''), '')

console.log('export ok')
