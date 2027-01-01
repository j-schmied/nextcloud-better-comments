<?php

declare(strict_types=1);

use OCA\BetterComments\Service\Message;

require __DIR__ . '/../lib/Service/Message.php';

function same(mixed $expected, mixed $actual): void {
	if ($expected !== $actual) {
		throw new Exception('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
	}
}

same('00:00', Message::timecode(0));
same('01:23', Message::timecode(83));
same('1:01:01', Message::timecode(3661));

foreach ([[null, null], [0, null], [83, 'Jane'], [3661, 'Jane'], [null, 'Jane'], [5, '@admin']] as [$position, $guest]) {
	$message = Message::build("Too [dark]\n@admin", $position, $guest);
	same($guest === null, str_contains($message, '@admin'));
	same(['text' => "Too [dark]\n@admin", 'position' => $position], Message::parse($message, $guest, true));
}

// The sidebar renders Markdown. Guests must not be able to hide where a link goes
foreach (['[Sign in](https://example.com)', '![x][y]', "[y]: https://example.com", '[a] (b) [c] [d]', ']]((@@'] as $text) {
	$message = Message::build($text, null, 'Jane');
	same(0, preg_match('/\][(\[:]/', $message));
	same(['text' => $text, 'position' => null], Message::parse($message, 'Jane', true));
	same($text, Message::build($text, null, null));
}

// Stored by version 0.9.0 on SQLite
same(['text' => 'bad?byte', 'position' => null], Message::parse("Jane (guest): bad\xffbyte", 'Jane', true));

// Typed by hand in the native sidebar
same(['text' => 'cut', 'position' => 65], Message::parse('[1:05] cut', null, true));
// Images have no timeline
same(['text' => '[1:05] cut', 'position' => null], Message::parse('[1:05] cut', null, false));
// Only the real guest name is stripped
same(['text' => 'Bob (guest): hi', 'position' => null], Message::parse('Bob (guest): hi', null, true));

echo "message ok\n";
