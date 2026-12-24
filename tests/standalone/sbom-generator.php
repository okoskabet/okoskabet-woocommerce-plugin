<?php
/**
 * Writes docs/sbom.cdx.json: the list of what the plugin is built from (an
 * SBOM, in CycloneDX's JSON format), which the EU's Cyber Resilience Act asks
 * the maker of installed software to have from 11 December 2027. Run it with:
 *
 *     php tests/standalone/sbom-generator.php
 *
 * It lists what reaches the shops, not the tools the plugin is built with:
 *
 *   - the PHP packages in the committed vendor/
 *   - the npm packages assets/src imports, which the build puts in the scripts
 *   - the scripts the checkout loads from somebody else's server (Mapbox)
 *
 * test-sbom.php fails when the file is behind. No date or random id in it: the
 * same packages give the same file. The list for a version that is out is the
 * file at its tag. It lives here and in docs/, which the release leaves out of
 * the zip, so nothing about what the shops install changes.
 *
 * @package okoskabet_woocommerce_plugin
 */

// phpcs:disable

const OKO_SBOM_FILE = 'docs/sbom.cdx.json';

function oko_sbom_component( string $name, string $version, string $purl ): array {
	return array(
		'type'    => 'library',
		'bom-ref' => $purl,
		'name'    => $name,
		'version' => $version,
		'purl'    => $purl,
	);
}

function oko_sbom_composer( string $root ): array {
	$installed = json_decode( file_get_contents( $root . '/vendor/composer/installed.json' ), true );

	return array_map(
		function ( $package ) {
			$version = ltrim( $package['version'], 'v' );
			return oko_sbom_component( $package['name'], $version, 'pkg:composer/' . $package['name'] . '@' . $version );
		},
		$installed['packages']
	);
}

// The packages a source file imports by name. "./…" is our own, and an
// `import type` is gone once built.
function oko_sbom_imports( string $source ): array {
	preg_match_all( '/^\s*import\s+(?!type\b)(?:[^\'";]*?\sfrom\s+)?[\'"]([^\'"]+)[\'"]/m', $source, $found );

	$names = array();
	foreach ( $found[1] as $path ) {
		if ( preg_match( '#^(@[^/]+/[^/]+|[^./@][^/]*)#', $path, $name ) && 'src' !== $name[1] ) {
			$names[] = $name[1];
		}
	}
	return $names;
}

function oko_sbom_npm( string $root ): array {
	$names = array();
	$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/assets/src', FilesystemIterator::SKIP_DOTS ) );
	foreach ( $files as $file ) {
		// types.d.ts is types alone; nothing of it is built.
		if ( preg_match( '/(?<!\.d)\.(svelte|ts|js)$/', $file->getFilename() ) ) {
			$names = array_merge( $names, oko_sbom_imports( file_get_contents( $file->getPathname() ) ) );
		}
	}

	$locked = json_decode( file_get_contents( $root . '/package-lock.json' ), true )['packages'];
	return array_map(
		function ( $name ) use ( $locked ) {
			if ( ! isset( $locked[ 'node_modules/' . $name ]['version'] ) ) {
				throw new RuntimeException( "assets/src imports $name, which package-lock.json does not have." );
			}
			$version = $locked[ 'node_modules/' . $name ]['version'];
			return oko_sbom_component( $name, $version, 'pkg:npm/' . str_replace( '@', '%40', $name ) . '@' . $version );
		},
		array_values( array_unique( $names ) )
	);
}

function oko_sbom_mapbox( string $root ): array {
	$source = file_get_contents( $root . '/functions/functions.php' );
	if ( ! preg_match( '#https://api\.mapbox\.com/mapbox-gl-js/v([\d.]+)/mapbox-gl\.js#', $source, $found ) ) {
		throw new RuntimeException( 'functions.php no longer loads Mapbox the way the SBOM reads it.' );
	}
	return array( oko_sbom_component( 'mapbox-gl', $found[1], 'pkg:npm/mapbox-gl@' . $found[1] ) );
}

function oko_sbom( string $root ): string {
	$components = array_merge( oko_sbom_composer( $root ), oko_sbom_npm( $root ), oko_sbom_mapbox( $root ) );
	usort(
		$components,
		function ( $a, $b ) {
			return strcmp( $a['purl'], $b['purl'] );
		}
	);

	$name = 'okoskabet-woocommerce-plugin';
	return json_encode(
		array(
			'bomFormat'   => 'CycloneDX',
			'specVersion' => '1.5',
			'version'     => 1,
			'metadata'    => array(
				'component' => array(
					'type'    => 'application',
					'bom-ref' => $name,
					'name'    => $name,
				),
			),
			'components'  => $components,
		),
		JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
	) . "\n";
}

if ( realpath( $_SERVER['SCRIPT_FILENAME'] ) === __FILE__ ) {
	$root = dirname( __DIR__, 2 );
	file_put_contents( $root . '/' . OKO_SBOM_FILE, oko_sbom( $root ) );
	echo OKO_SBOM_FILE . " written\n";
}
