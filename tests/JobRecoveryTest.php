<?php

declare(strict_types=1);

namespace PennOnetrust\Tests;

use PHPUnit\Framework\TestCase;

use function PennOnetrust\Admin\process_job_with_retries;

final class JobRecoveryTest extends TestCase {
	protected function setUp(): void {
		$GLOBALS['penn_test_options'] = [];
		$GLOBALS['penn_test_scheduled_events'] = [];
		$GLOBALS['wpdb']->inserts = [];
	}

	public function test_failed_worker_is_retained_and_scheduled_for_retry(): void {
		$GLOBALS['penn_test_options']['penn_onetrust_scan_job'] = [
			'ids' => [42],
			'offset' => 0,
			'retries' => 0,
		];

		process_job_with_retries(
			'penn_onetrust_scan_job',
			'penn_onetrust_process_scan',
			static function (): void {
				throw new \RuntimeException('The worker failed.');
			}
		);

		$job = $GLOBALS['penn_test_options']['penn_onetrust_scan_job'];
		self::assertSame('retrying', $job['status']);
		self::assertSame(1, $job['retries']);
		self::assertSame('The worker failed.', $job['last_error']['message']);
		self::assertArrayHasKey('penn_onetrust_process_scan', $GLOBALS['penn_test_scheduled_events']);
	}
}