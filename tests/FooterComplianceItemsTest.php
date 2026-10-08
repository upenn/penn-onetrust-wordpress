<?php

declare(strict_types=1);

namespace PennOnetrust\Tests;

use PHPUnit\Framework\TestCase;

use function PennOnetrust\{default_network_footer_compliance_items, sanitize_network_footer_compliance_items};

final class FooterComplianceItemsTest extends TestCase {
	public function test_default_manage_cookies_link_has_onetrust_trigger_class(): void {
		$items = default_network_footer_compliance_items();
		$cookies = array_values(array_filter($items, static fn(array $item): bool => $item['id'] === 'cookies'))[0];

		self::assertTrue($cookies['trigger_onetrust']);
		self::assertSame('ot-sdk-show-settings', $cookies['classes']);
	}

	public function test_onetrust_trigger_preserves_a_custom_url(): void {
		$items = sanitize_network_footer_compliance_items([[
			'id' => 'privacy',
			'title' => 'Privacy policy',
			'url' => 'https://example.test/privacy?source=footer#details',
			'trigger_onetrust' => '1',
			'classes' => 'footer-link',
		]]);

		self::assertSame('https://example.test/privacy?source=footer#details', $items[0]['url']);
		self::assertTrue($items[0]['trigger_onetrust']);
		self::assertSame('footer-link ot-sdk-show-settings', $items[0]['classes']);
	}

	public function test_legacy_css_trigger_is_preserved_when_normalizing_classes(): void {
		$items = sanitize_network_footer_compliance_items([[
			'id' => 'privacy',
			'title' => 'Privacy policy',
			'url' => '/privacy',
			'classes' => 'footer-link ot-sdk-show-settings external-link',
		]]);

		self::assertSame('footer-link ot-sdk-show-settings external-link', $items[0]['classes']);
		self::assertFalse($items[0]['trigger_onetrust']);
	}

	public function test_hash_url_is_not_rewritten_or_locked(): void {
		$items = sanitize_network_footer_compliance_items([[
			'id' => 'cookies',
			'title' => 'Cookie preferences',
			'url' => '#',
			'trigger_onetrust' => true,
		]]);

		self::assertSame('#', $items[0]['url']);
		self::assertTrue($items[0]['trigger_onetrust']);
		self::assertSame('ot-sdk-show-settings', $items[0]['classes']);
	}

	public function test_legacy_cookie_type_migrates_to_trigger_without_url_rewrite(): void {
		$items = sanitize_network_footer_compliance_items([[
			'id' => 'legacy-cookie-link',
			'title' => 'Cookie preferences',
			'type' => 'cookies',
			'url' => '/privacy-settings',
		]]);

		self::assertSame('/privacy-settings', $items[0]['url']);
		self::assertTrue($items[0]['trigger_onetrust']);
		self::assertArrayNotHasKey('type', $items[0]);
	}
}