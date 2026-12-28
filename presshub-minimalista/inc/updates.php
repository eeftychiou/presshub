<?php
/**
 * Theme updates from the GitHub repository's releases.
 *
 * Every release of eeftychiou/presshub carries presshub-minimalista.zip next to
 * the plugin zips (see .github/workflows/release.yml). The update checker is the
 * plugin-update-checker library bundled with the PressHub AI Editor plugin, and it
 * uses the same GitHub token (Settings → Connections). Without that plugin the
 * theme simply does not look for updates.
 *
 * The release tag is the suite's version (v2.x), not the theme's, so the version
 * offered is read from presshub-minimalista/style.css at that release. An update
 * shows only when that version is higher than the installed one.
 *
 * @package presshub-minimalista
 */

defined( 'ABSPATH' ) || exit;

add_action( 'after_setup_theme', 'presshub_minimalista_update_checker', 30 );

/**
 * Sets up the update checker for this theme.
 */
function presshub_minimalista_update_checker() {
	if ( defined( 'PRESSHUB_MINIMALISTA_SKIP_UPDATE_CHECKER' ) || ! apply_filters( 'presshub_minimalista_update_checks', true ) ) {
		return;
	}

	$library = WP_PLUGIN_DIR . '/presshub-ai-editor/includes/plugin-update-checker/plugin-update-checker.php';
	if ( ! class_exists( 'YahnisElsts\PluginUpdateChecker\v5\PucFactory' ) ) {
		if ( ! file_exists( $library ) ) {
			return;
		}
		require_once $library;
	}

	$slug    = 'presshub-minimalista';
	$checker = YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
		'https://github.com/eeftychiou/presshub/',
		dirname( __DIR__ ) . '/style.css',
		$slug
	);
	$checker->setBranch( 'main' );

	$api = $checker->getVcsApi();
	// Only this theme's own zip: never the plugin zips or the repository archive.
	$api->enableReleaseAssets( '/^presshub-minimalista.*\.zip$/i', 2 /* Vcs\Api::REQUIRE_RELEASE_ASSETS: skip releases without the theme zip. */ );

	$token = get_option( 'presshub_ai_github_token' );
	if ( ! empty( $token ) ) {
		$checker->setAuthentication( $token );
	}

	add_filter(
		$checker->getUniqueName( 'request_update_result' ),
		static function ( $update ) use ( $api ) {
			if ( ! $update ) {
				return $update;
			}
			$release = $api->getLatestRelease();
			if ( ! $release ) {
				return null;
			}
			$version = presshub_minimalista_header_version( (string) $api->getRemoteFile( 'presshub-minimalista/style.css', $release->name ) );
			if ( '' === $version ) {
				// The release has no theme in it: offer nothing rather than the suite's tag.
				return null;
			}
			$update->version = $version;
			return $update;
		}
	);
}

/**
 * The Version header of a style.css text, or '' when there is none.
 *
 * @param string $css Contents of style.css.
 * @return string
 */
function presshub_minimalista_header_version( $css ) {
	if ( preg_match( '/^[ \t\/*#@]*Version:(.*)$/mi', $css, $match ) ) {
		return trim( $match[1] );
	}
	return '';
}
