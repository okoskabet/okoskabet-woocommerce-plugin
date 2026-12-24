<?php
/**
 * SbomTest: docs/sbom.cdx.json says what the plugin is built from today.
 * See sbom-generator.php.
 *
 * @package okoskabet_woocommerce_plugin
 */

// phpcs:disable

require_once __DIR__ . '/sbom-generator.php';

describe( 'the list of what the plugin is built from (SBOM)' );

it( 'docs/sbom.cdx.json is up to date', function () {
	$root = dirname( __DIR__, 2 );
	assert_true(
		file_get_contents( $root . '/' . OKO_SBOM_FILE ) === oko_sbom( $root ),
		'run `php tests/standalone/sbom-generator.php` and commit ' . OKO_SBOM_FILE
	);
} );

it( 'an import by name is a package; our own files and types are not', function () {
	$source = "import { onMount } from 'svelte';\n"
		. "\timport x from \"@scope/pkg/deep\";\n"
		. "import {\n\ta,\n\tb,\n} from 'many-lines';\n"
		. "import 'only-effects/style.css';\n"
		. "import './styles/public.scss';\n"
		. "import App from './App.svelte';\n"
		. "import y from 'src/api';\n"
		. "import type { Map } from 'mapbox-gl';\n";

	assert_same( array( 'svelte', '@scope/pkg', 'many-lines', 'only-effects' ), oko_sbom_imports( $source ) );
} );
