<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Service;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Pure grading & deadline logic for HÜ rounds, matching Notenmanager's `services/hue-grading.ts`.
 */
class HueGradingService {
	public const MAX_POINTS = 2;
	public const LATE_GRACE_MS = 24 * 60 * 60 * 1000;
	public const COMMENT_MAX_LENGTH = 1000;

	public function getGradingPolicy(float $maxPoints = self::MAX_POINTS): array {
		return [
			'maxPoints' => $maxPoints,
			'completenessOnly' => true,
			'lateGraceHours' => 24,
			'latePenaltyPoints' => 1,
		];
	}

	/**
	 * Deadline as epoch milliseconds from YYYY-MM-DD + optional HH:MM (default 23:59 Europe/Vienna).
	 */
	public function deadlineMs(string $dueDate, ?string $dueTime = null): int {
		$time = ($dueTime !== null && preg_match('/^\d{2}:\d{2}$/', $dueTime)) ? $dueTime : '23:59';
		$tz = new DateTimeZone('Europe/Vienna');
		$dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dueDate . ' ' . $time . ':00', $tz);
		if ($dt === false) {
			return 0;
		}
		return $dt->getTimestamp() * 1000;
	}

	/**
	 * Late = submitted strictly more than 24h after deadline (exact 24h is NOT late).
	 */
	public function isLate(?int $uploadedAtMs, string $dueDate, ?string $dueTime = null): bool {
		if ($uploadedAtMs === null) {
			return false;
		}
		return $uploadedAtMs > ($this->deadlineMs($dueDate, $dueTime) + self::LATE_GRACE_MS);
	}

	public function clampGrade(float $grade): float {
		return min((float)self::MAX_POINTS, max(0.0, $grade));
	}
}
