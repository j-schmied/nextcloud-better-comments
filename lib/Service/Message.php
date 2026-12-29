<?php

declare(strict_types=1);

namespace OCA\BetterComments\Service;

/**
 * Text form of a review comment, as the native comments sidebar shows it:
 * "[01:23] Jane (guest): The logo is cut off"
 */
final class Message {
	public static function timecode(int $seconds): string {
		$hours = intdiv($seconds, 3600);
		$rest = sprintf('%02d:%02d', intdiv($seconds % 3600, 60), $seconds % 60);
		return $hours > 0 ? $hours . ':' . $rest : $rest;
	}

	public static function build(string $text, ?int $position, ?string $guest): string {
		return ($position !== null ? '[' . self::timecode($position) . '] ' : '')
			. ($guest !== null ? $guest . ' (guest): ' : '')
			. $text;
	}

	/**
	 * @return array{text: string, position: ?int}
	 */
	public static function parse(string $message, ?string $guest, bool $timed): array {
		$position = null;
		if ($timed && preg_match('/^\[(?:(\d{1,3}):)?(\d{1,2}):(\d{2})\]\s*/', $message, $match) === 1) {
			$position = (int)$match[1] * 3600 + (int)$match[2] * 60 + (int)$match[3];
			$message = substr($message, strlen($match[0]));
		}
		$prefix = $guest . ' (guest): ';
		if ($guest !== null && str_starts_with($message, $prefix)) {
			$message = substr($message, strlen($prefix));
		}
		return ['text' => $message, 'position' => $position];
	}
}
