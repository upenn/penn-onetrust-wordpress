<?php

declare(strict_types=1);

namespace PennOnetrust\Tests;

use PHPUnit\Framework\TestCase;

use function PennOnetrust\default_options;
use function PennOnetrust\network_managed_option_keys;

final class SiteInjectionSettingsTest extends TestCase {
	public function test_site_injection_toggles_default_to_disabled_and_are_not_network_managed(): void {
		$defaults = default_options();
		$networkManagedKeys = network_managed_option_keys();

		self::assertFalse($defaults['banner_injection_enabled']);
		self::assertFalse($defaults['footer_menu_injection_enabled']);
		self::assertNotContains('banner_injection_enabled', $networkManagedKeys);
		self::assertNotContains('footer_menu_injection_enabled', $networkManagedKeys);
	}
}