<?php
/**
 * Every standalone test the plugin has. Run it with:
 *
 *     php tests/standalone/run.php
 *
 * No database, no WordPress, no WooCommerce — see bootstrap.php for why that
 * is possible and where the line is.
 *
 * @package okoskabet_woocommerce_plugin
 */

// phpcs:disable

require_once __DIR__ . '/bootstrap.php';

require_once __DIR__ . '/test-delivery-exception-flip.php';
require_once __DIR__ . '/test-only-on-dates.php';
require_once __DIR__ . '/test-split-checkout.php';
require_once __DIR__ . '/test-why-no-dates.php';
require_once __DIR__ . '/test-guide-covers-every-setting.php';
require_once __DIR__ . '/test-subscription-renewal-date.php';
require_once __DIR__ . '/test-client-headers.php';

exit( oko_test_summary() );
