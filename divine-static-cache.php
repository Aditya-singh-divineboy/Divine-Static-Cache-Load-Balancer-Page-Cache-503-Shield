<?php
/**
 * Plugin Name: Divine Static Cache - Server Load & 503 Shield
 * Plugin URI: https://diviniket.in
 * Description: Bypass PHP and MySQL with Apache static HTML page caching. Boost speed, Core Web Vitals, PageSpeed scores, and help prevent 503 traffic spikes.
 * Version: 1.0.0
 * Requires at least: 6.0
 * Requires PHP: 8.1
 * Author: Aditya Singh
 * Author URI: https://www.linkedin.com/in/diviniket
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: divine-static-cache-server-load-503-shield
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DIVISC_VERSION', '1.0.0' );
define( 'DIVISC_CACHE_DIR', WP_CONTENT_DIR . '/cache/divine-html' );
define( 'DIVISC_MARKER', 'Divine Static Cache' );
define( 'DIVISC_PLUGIN_FILE', __FILE__ );

final class Divine_Static_Cache {

	private static bool $buffering = false;
	private static array $purged_urls = array();
	private static bool $purged_all = false;
	private static array $pending_delete_urls = array();

	public static function init(): void {
		register_activation_hook( __FILE__, array( self::class, 'activate' ) );
		register_deactivation_hook( __FILE__, array( self::class, 'deactivate' ) );

		add_action( 'template_redirect', array( self::class, 'maybe_start_buffer' ), 999 );
		add_filter( 'template_include', array( self::class, 'capture_template' ), PHP_INT_MAX );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue_nonce_hydrator' ), 99 );
		add_action( 'rest_api_init', array( self::class, 'register_rest_routes' ) );

		add_action( 'transition_post_status', array( self::class, 'on_transition_post_status' ), 10, 3 );
		add_action( 'before_delete_post', array( self::class, 'on_before_delete_post' ), 10, 1 );
		add_action( 'deleted_post', array( self::class, 'on_deleted_post' ), 10, 1 );
		add_action( 'set_object_terms', array( self::class, 'on_set_object_terms' ), 10, 6 );
		add_action( 'edited_term', array( self::class, 'on_term_change' ), 10, 3 );
		add_action( 'delete_term', array( self::class, 'on_term_change' ), 10, 3 );
		add_action( 'switch_theme', array( self::class, 'purge_all' ) );
		add_action( 'wp_update_nav_menu', array( self::class, 'purge_all' ) );
		add_action( 'customize_save_after', array( self::class, 'purge_all' ) );

		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( self::class, 'add_plugin_action_links' ) );
		add_action( 'admin_bar_menu', array( self::class, 'add_admin_bar_items' ), 90 );
		add_action( 'admin_menu', array( self::class, 'add_admin_page' ) );
		add_action( 'admin_post_divisc_purge_all', array( self::class, 'handle_purge_all' ) );
		add_action( 'admin_post_divisc_purge_url', array( self::class, 'handle_purge_url' ) );
		add_action( 'admin_post_divisc_sync_htaccess', array( self::class, 'handle_sync_htaccess' ) );
		add_action( 'admin_notices', array( self::class, 'render_admin_notice' ) );
	}

	public static function activate(): void {
		self::ensure_cache_dir();
		self::sync_htaccess( true );
	}

	public static function deactivate(): void {
		self::sync_htaccess( false );
		self::purge_all();
	}

	public static function add_plugin_action_links( array $links ): array {
		$url = admin_url( 'options-general.php?page=divine-static-cache' );
		$settings_link = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'divine-static-cache-server-load-503-shield' ) . '</a>';
		array_unshift( $links, $settings_link );
		return $links;
	}

	private static function fs(): WP_Filesystem_Base {
		global $wp_filesystem;
		if ( ! ( $wp_filesystem instanceof WP_Filesystem_Base ) ) {
			if ( ! function_exists( 'WP_Filesystem' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			if ( ! WP_Filesystem() || ! ( $wp_filesystem instanceof WP_Filesystem_Base ) ) {
				require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
				require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
				$wp_filesystem = new WP_Filesystem_Direct( null );
			}
		}
		return $wp_filesystem;
	}

	private static function htaccess_path(): string {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		return trailingslashit( get_home_path() ) . '.htaccess';
	}

	private static function canonical_host(): string {
		$host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		return is_string( $host ) ? strtolower( $host ) : '';
	}

	private static function uses_trailing_slash(): bool {
		$structure = (string) get_option( 'permalink_structure', '/%postname%/' );
		return $structure === '' || str_ends_with( $structure, '/' );
	}

	private static function cache_rel_url_path(): string {
		$content_path = (string) wp_parse_url( content_url(), PHP_URL_PATH );
		return untrailingslashit( $content_path ) . '/cache/divine-html';
	}

	private static function ensure_cache_dir(): bool {
		$fs = self::fs();
		if ( ! $fs->is_dir( DIVISC_CACHE_DIR ) && ! wp_mkdir_p( DIVISC_CACHE_DIR ) ) {
			return false;
		}
		$index_file = DIVISC_CACHE_DIR . '/index.php';
		if ( ! $fs->exists( $index_file ) ) {
			$fs->put_contents( $index_file, "<?php\n", FS_CHMOD_FILE );
		}
		$htaccess_file = DIVISC_CACHE_DIR . '/.htaccess';
		$rules = array(
			'Options -Indexes',
			'<IfModule mod_authz_core.c>',
			"\t<FilesMatch \"\\.(?i:php|phtml|phar|cgi|pl|py|sh|asp|aspx|jsp|htaccess)$\">",
			"\t\tRequire all denied",
			"\t</FilesMatch>",
			'</IfModule>',
			'<IfModule !mod_authz_core.c>',
			"\t<FilesMatch \"\\.(?i:php|phtml|phar|cgi|pl|py|sh|asp|aspx|jsp|htaccess)$\">",
			"\t\tOrder allow,deny",
			"\t\tDeny from all",
			"\t</FilesMatch>",
			'</IfModule>',
			'<IfModule mod_headers.c>',
			"\t<FilesMatch \"\\.html$\">",
			"\t\tHeader set Cache-Control \"no-cache, must-revalidate, max-age=0\"",
			"\t\tHeader set X-Divine-Cache \"HIT\"",
			"\t</FilesMatch>",
			'</IfModule>',
		);
		$rules_text = implode( "\n", $rules ) . "\n";
		$current_ht = $fs->exists( $htaccess_file ) ? $fs->get_contents( $htaccess_file ) : '';
		if ( $current_ht !== $rules_text ) {
			$fs->put_contents( $htaccess_file, $rules_text, FS_CHMOD_FILE );
		}
		return $fs->is_dir( DIVISC_CACHE_DIR ) && $fs->is_writable( DIVISC_CACHE_DIR );
	}

	private static function build_htaccess_rules(): array {
		$host = self::canonical_host();
		if ( $host === '' ) {
			return array();
		}
		$host_regex = preg_quote( $host, '/' );
		$fs_dir = wp_normalize_path( untrailingslashit( DIVISC_CACHE_DIR ) ) . '/' . $host;
		$rel_dir = self::cache_rel_url_path() . '/' . $host;
		$base_path = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		$base_prefix = $base_path !== '' ? '/' . preg_quote( $base_path, '/' ) : '';
		$cookie_pattern = '(?:wordpress_logged_in_|wordpress_sec_|wp-postpass_|comment_author_|woocommerce_items_in_cart|woocommerce_cart_hash|divine_sc_nocache)';
		$exclude_paths = '(?:wp-admin|wp-content|wp-includes|wp-json|wp-login\\.php|wp-cron\\.php|xmlrpc\\.php)';
		$exclude_exts = '(?:php|html?|xml|txt|json|css|js|jpe?g|png|gif|webp|avif|svg|ico|woff2?|ttf|eot|pdf|zip|map)';
		$proto_cond = is_ssl() ? "\tRewriteCond %{HTTPS} =on" : "\tRewriteCond %{HTTPS} !=on";
		$sub_pattern = self::uses_trailing_slash() ? "^{$base_prefix}/(.+)/$" : "^{$base_prefix}/(.+?)/?$";

		return array(
			'<IfModule mod_rewrite.c>',
			"\tRewriteEngine On",
			"\tRewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$",
			"\tRewriteCond %{QUERY_STRING} ^$",
			$proto_cond,
			"\tRewriteCond %{HTTP_HOST} ^{$host_regex}$ [NC]",
			"\tRewriteCond %{ENV:REDIRECT_STATUS} ^$",
			"\tRewriteCond %{HTTP_COOKIE} !{$cookie_pattern} [NC]",
			"\tRewriteCond %{HTTP:X-Requested-With} !XMLHttpRequest [NC]",
			"\tRewriteCond %{REQUEST_URI} ^{$base_prefix}/$",
			"\tRewriteCond {$fs_dir}/index.html -f",
			"\tRewriteRule ^ {$rel_dir}/index.html [L]",
			'',
			"\tRewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$",
			"\tRewriteCond %{QUERY_STRING} ^$",
			$proto_cond,
			"\tRewriteCond %{HTTP_HOST} ^{$host_regex}$ [NC]",
			"\tRewriteCond %{ENV:REDIRECT_STATUS} ^$",
			"\tRewriteCond %{REQUEST_URI} !^{$base_prefix}/{$exclude_paths}(?:/|$) [NC]",
			"\tRewriteCond %{REQUEST_URI} !\\.\\.",
			"\tRewriteCond %{REQUEST_URI} !\\.{$exclude_exts}$ [NC]",
			"\tRewriteCond %{HTTP_COOKIE} !{$cookie_pattern} [NC]",
			"\tRewriteCond %{HTTP:X-Requested-With} !XMLHttpRequest [NC]",
			"\tRewriteCond %{REQUEST_FILENAME} !-f",
			"\tRewriteCond %{REQUEST_URI} {$sub_pattern}",
			"\tRewriteCond {$fs_dir}/%1/index.html -f",
			"\tRewriteRule ^ {$rel_dir}/%1/index.html [L]",
			'</IfModule>',
		);
	}

	public static function sync_htaccess( bool $enable ): bool {
		$fs = self::fs();
		$htaccess_path = self::htaccess_path();
		if ( ! $fs->exists( $htaccess_path ) || ! $fs->is_writable( $htaccess_path ) ) {
			return false;
		}
		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
		$content = $fs->get_contents( $htaccess_path );
		if ( ! is_string( $content ) ) {
			return false;
		}
		$backup_path = $htaccess_path . '.divine-cache-backup';
		if ( ! $fs->exists( $backup_path ) ) {
			$fs->copy( $htaccess_path, $backup_path, false, FS_CHMOD_FILE );
		}
		$begin = '# BEGIN ' . DIVISC_MARKER;
		$end = '# END ' . DIVISC_MARKER;
		if ( ! $enable ) {
			$cleaned = preg_replace( '/\R?' . preg_quote( $begin, '/' ) . '.*?' . preg_quote( $end, '/' ) . '\R?/s', "\n", $content );
			if ( is_string( $cleaned ) ) {
				$cleaned = ltrim( $cleaned, "\r\n" );
				return $fs->put_contents( $htaccess_path, $cleaned, FS_CHMOD_FILE );
			}
			return false;
		}
		$rules = self::build_htaccess_rules();
		if ( empty( $rules ) ) {
			return false;
		}
		if ( str_contains( $content, $begin ) && str_contains( $content, $end ) ) {
			return insert_with_markers( $htaccess_path, DIVISC_MARKER, $rules );
		}
		$block = $begin . "\n" . implode( "\n", $rules ) . "\n" . $end . "\n";
		$wp_marker = '# BEGIN WordPress';
		$pos = strpos( $content, $wp_marker );
		if ( false !== $pos ) {
			$updated = substr( $content, 0, $pos ) . $block . substr( $content, $pos );
		} else {
			$updated = $block . $content;
		}
		return $fs->put_contents( $htaccess_path, $updated, FS_CHMOD_FILE );
	}

	private static function has_bypass_cookie(): bool {
		if ( empty( $_COOKIE ) || ! is_array( $_COOKIE ) ) {
			return false;
		}
		$prefixes = array(
			'wordpress_logged_in_',
			'wordpress_sec_',
			'wp-postpass_',
			'comment_author_',
			'woocommerce_items_in_cart',
			'woocommerce_cart_hash',
			'divine_sc_nocache',
		);
		foreach ( array_keys( $_COOKIE ) as $name ) {
			$name_str = (string) $name;
			foreach ( $prefixes as $prefix ) {
				if ( str_starts_with( $name_str, $prefix ) ) {
					return true;
				}
			}
		}
		return false;
	}

	private static function server_var( string $key ): string {
		if ( ! isset( $_SERVER[ $key ] ) || ! is_string( $_SERVER[ $key ] ) ) {
			return '';
		}
		return sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
	}

	private static function current_request_path(): ?string {
		$raw_uri = ( isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		if ( $raw_uri === '' || str_contains( $raw_uri, "\0" ) || str_contains( $raw_uri, '..' ) || str_contains( $raw_uri, '\\' ) ) {
			return null;
		}
		$path = wp_parse_url( 'https://example.org' . $raw_uri, PHP_URL_PATH );
		if ( ! is_string( $path ) || $path === '' ) {
			return null;
		}
		if ( self::uses_trailing_slash() && $path !== '/' && ! str_ends_with( $path, '/' ) ) {
			return null;
		}
		if ( preg_match( '#^/(?:wp-admin|wp-content|wp-includes|wp-json|wp-login\.php|wp-cron\.php|xmlrpc\.php)(?:/|$)#i', $path ) ) {
			return null;
		}
		return $path;
	}

	private static function path_to_cache_file( string $url_path ): ?string {
		$host = self::canonical_host();
		if ( $host === '' ) {
			return null;
		}
		$base_path = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		$clean = $url_path;
		if ( $base_path !== '' ) {
			$prefix = '/' . $base_path;
			if ( ! str_starts_with( $clean, $prefix ) ) {
				return null;
			}
			$clean = substr( $clean, strlen( $prefix ) );
			if ( $clean === '' ) {
				$clean = '/';
			}
		}
		$trimmed = trim( $clean, '/' );
		$root = DIVISC_CACHE_DIR . '/' . $host;
		if ( $trimmed === '' ) {
			return $root . '/index.html';
		}
		$segments = explode( '/', $trimmed );
		foreach ( $segments as $seg ) {
			if ( $seg === '' || $seg === '.' || $seg === '..' || str_contains( $seg, '\\' ) || str_contains( $seg, "\0" ) ) {
				return null;
			}
		}
		$target = $root . '/' . implode( '/', $segments ) . '/index.html';
		$norm_root = wp_normalize_path( $root ) . '/';
		$norm_target = wp_normalize_path( $target );
		if ( ! str_starts_with( $norm_target, $norm_root ) ) {
			return null;
		}
		return $target;
	}

	private static function is_cacheable_request(): bool {
		$method = strtoupper( self::server_var( 'REQUEST_METHOD' ) );
		if ( $method !== 'GET' && $method !== 'HEAD' ) {
			return false;
		}
		$site_ssl = wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ) === 'https';
		if ( is_ssl() !== $site_ssl ) {
			return false;
		}
		$req_host = strtolower( self::server_var( 'HTTP_HOST' ) );
		if ( $req_host === '' || $req_host !== self::canonical_host() ) {
			return false;
		}
		$query_string = self::server_var( 'QUERY_STRING' );
		$raw_uri = self::server_var( 'REQUEST_URI' );
		if ( $query_string !== '' || str_contains( $raw_uri, '?' ) ) {
			return false;
		}
		$x_requested = self::server_var( 'HTTP_X_REQUESTED_WITH' );
		if ( $x_requested !== '' && strcasecmp( $x_requested, 'XMLHttpRequest' ) === 0 ) {
			return false;
		}
		if ( is_user_logged_in() || self::has_bypass_cookie() ) {
			return false;
		}
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || wp_is_json_request() ) {
			return false;
		}
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( function_exists( 'wp_is_rest_endpoint' ) && wp_is_rest_endpoint() ) ) {
			return false;
		}
		if ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) {
			return false;
		}
		if ( is_feed() || is_preview() || is_customize_preview() || is_search() || is_404() || is_trackback() || is_embed() || is_robots() || is_favicon() || post_password_required() ) {
			return false;
		}
		if ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() ) ) {
			return false;
		}
		return null !== self::current_request_path();
	}

	public static function maybe_start_buffer(): void {
		if ( ! self::is_cacheable_request() ) {
			if ( ! headers_sent() && ! is_admin() ) {
				header( 'X-Divine-Cache: BYPASS' );
			}
			return;
		}
		self::$buffering = true;
	}

	public static function capture_template( string $template ): string {
		if ( ! self::$buffering || $template === '' || ! is_file( $template ) ) {
			return $template;
		}
		$level = ob_get_level();
		ob_start( array( self::class, 'process_buffer' ) );
		try {
			load_template( $template, true );
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_flush();
			}
		}
		return '';
	}

	public static function process_buffer( string $html ): string {
		if ( ! self::$buffering ) {
			return $html;
		}
		$path = self::current_request_path();
		$target = null !== $path ? self::path_to_cache_file( $path ) : null;
		if ( null === $target || ! self::is_cacheable_response( $html ) ) {
			if ( ! headers_sent() ) {
				header( 'X-Divine-Cache: BYPASS' );
			}
			return $html;
		}
		$static_html = self::prepare_static_html( $html );
		if ( self::write_cache_file( $target, $static_html ) && ! headers_sent() ) {
			header( 'X-Divine-Cache: MISS' );
		}
		return $html;
	}

	private static function is_cacheable_response( string $html ): bool {
		if ( http_response_code() !== 200 ) {
			return false;
		}
		if ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) {
			return false;
		}
		$is_html = false;
		foreach ( headers_list() as $hdr ) {
			if ( stripos( $hdr, 'Set-Cookie:' ) === 0 ) {
				return false;
			}
			if ( stripos( $hdr, 'Content-Type:' ) === 0 ) {
				if ( stripos( $hdr, 'text/html' ) === false ) {
					return false;
				}
				$is_html = true;
			}
		}
		if ( ! $is_html && stripos( $html, '<html' ) === false ) {
			return false;
		}
		if ( strlen( $html ) < 512 || stripos( $html, '<html' ) === false || stripos( $html, '</html>' ) === false ) {
			return false;
		}
		if ( preg_match( '/<form[^>]*class=["\'][^"\']*wpforms-form/i', $html ) ) {
			return false;
		}
		if ( preg_match( '/<input[^>]*name=["\'][^"\']*(?:_wpnonce|nonce|captcha)[^"\']*["\']/i', $html ) ) {
			return false;
		}
		if ( preg_match( '/class=["\'][^"\']*(?:g-recaptcha|cf-turnstile|h-captcha|divine-captcha|math-captcha)[^"\']*["\']/i', $html ) ) {
			return false;
		}
		if ( preg_match( '/"captcha_type"\s*:\s*"[^"]+"/i', $html ) ) {
			return false;
		}
		return true;
	}

	private static function localized_nonce_vars(): array {
		$vars = array();
		$scripts = wp_scripts();
		if ( ! ( $scripts instanceof WP_Scripts ) ) {
			return $vars;
		}
		foreach ( $scripts->registered as $dep ) {
			if ( empty( $dep->extra['data'] ) || ! is_string( $dep->extra['data'] ) ) {
				continue;
			}
			if ( preg_match_all( '/var\s+([A-Za-z0-9_]+)\s*=\s*(\{[^\r\n]*\});/', $dep->extra['data'], $matches, PREG_SET_ORDER ) ) {
				foreach ( $matches as $match ) {
					$decoded = json_decode( $match[2], true );
					if ( ! is_array( $decoded ) ) {
						continue;
					}
					$found = array();
					foreach ( $decoded as $key => $val ) {
						if ( is_string( $key ) && is_string( $val ) && $val !== '' && preg_match( '/(?:^|_)nonce$/i', $key ) ) {
							$found[ $key ] = $val;
						}
					}
					if ( ! empty( $found ) ) {
						$vars[ $match[1] ] = $found;
					}
				}
			}
		}
		return $vars;
	}

	private static function prepare_static_html( string $html ): string {
		$vars = self::localized_nonce_vars();
		if ( ! empty( $vars ) ) {
			$names = array_map(
				static fn( string $n ): string => preg_quote( $n, '/' ),
				array_keys( $vars )
			);
			$pattern = '/(var\s+(?:' . implode( '|', $names ) . ')\s*=\s*\{[^;]*?)(?:"([A-Za-z0-9_]*nonce)"\s*:\s*"[a-f0-9]+")/i';
			$html = (string) preg_replace_callback(
				'/<script\b[^>]*>.*?<\/script>/is',
				static function ( array $m ) use ( $pattern ): string {
					$block = $m[0];
					$prev = null;
					while ( $block !== $prev ) {
						$prev = $block;
						$block = (string) preg_replace( $pattern, '$1"$2":""', $block );
					}
					return $block;
				},
				$html
			);
		}
		return str_replace( 'window.__divineCacheHit=0;', 'window.__divineCacheHit=1;', $html );
	}

	private static function write_cache_file( string $target, string $html ): bool {
		$fs = self::fs();
		if ( $fs->exists( $target ) ) {
			return true;
		}
		if ( ! self::ensure_cache_dir() ) {
			return false;
		}
		$dir = dirname( $target );
		if ( ! $fs->is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		$tmp = $dir . '/.tmp-' . bin2hex( random_bytes( 6 ) ) . '.html';
		if ( ! $fs->put_contents( $tmp, $html, FS_CHMOD_FILE ) ) {
			wp_delete_file( $tmp );
			return false;
		}
		if ( ! $fs->move( $tmp, $target, true ) ) {
			wp_delete_file( $tmp );
			return false;
		}
		return true;
	}

	public static function enqueue_nonce_hydrator(): void {
		if ( ! self::$buffering ) {
			return;
		}
		$rest_url = esc_url_raw( rest_url( 'divine-static-cache/v1/nonces' ) );
		$inline_js = 'window.__divineCacheHit=0;(function(){if(!window.__divineCacheHit)return;var u=' . wp_json_encode( $rest_url ) . ';var p=fetch(u,{credentials:"same-origin",cache:"no-store"}).then(function(r){return r.ok?r.json():null;}).then(function(d){if(!d)return;for(var k in d){if(Object.prototype.hasOwnProperty.call(d,k)&&window[k]&&typeof window[k]==="object"){for(var m in d[k]){if(Object.prototype.hasOwnProperty.call(d[k],m)){window[k][m]=d[k][m];}}}}}).catch(function(){});document.addEventListener("submit",function(e){var f=e.target;if(!f||!f.classList||!f.classList.contains("divine-form"))return;if(window.divismfoForm&&window.divismfoForm.nonce===""&&!f.dataset.diviscHydrated){e.preventDefault();e.stopImmediatePropagation();p.then(function(){f.dataset.diviscHydrated="1";if(window.jQuery){window.jQuery(f).trigger("submit");}else{f.dispatchEvent(new Event("submit",{bubbles:true,cancelable:true}));}});}},true);})();';
		wp_register_script( 'divisc-nonce-hydrator', false, array(), DIVISC_VERSION, true );
		wp_enqueue_script( 'divisc-nonce-hydrator' );
		wp_add_inline_script( 'divisc-nonce-hydrator', $inline_js );
	}

	public static function register_rest_routes(): void {
		register_rest_route(
			'divine-static-cache/v1',
			'/nonces',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'rest_nonces' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public static function rest_nonces(): WP_REST_Response {
		if ( ! did_action( 'wp_enqueue_scripts' ) ) {
			ob_start();
			try {
				wp_enqueue_scripts();
			} finally {
				ob_end_clean();
			}
		}
		$nonces = self::localized_nonce_vars();
		return new WP_REST_Response(
			$nonces,
			200,
			array(
				'Cache-Control'  => 'no-store, no-cache, must-revalidate, max-age=0',
				'X-Divine-Cache' => 'BYPASS',
			)
		);
	}

	public static function purge_url( string $url, bool $with_pagination = false ): void {
		if ( self::$purged_all ) {
			return;
		}
		$parsed = wp_parse_url( $url );
		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) ) {
			return;
		}
		if ( strtolower( $parsed['host'] ) !== self::canonical_host() ) {
			return;
		}
		$path = $parsed['path'] ?? '/';
		if ( $path === '' ) {
			$path = '/';
		}
		if ( self::uses_trailing_slash() && $path !== '/' && ! str_ends_with( $path, '/' ) ) {
			$path .= '/';
		}
		$key = $path . ( $with_pagination ? '|p' : '' );
		if ( isset( self::$purged_urls[ $key ] ) ) {
			return;
		}
		self::$purged_urls[ $key ] = true;
		$file = self::path_to_cache_file( $path );
		if ( null !== $file ) {
			$fs = self::fs();
			if ( $fs->exists( $file ) ) {
				wp_delete_file( $file );
			}
			if ( $with_pagination ) {
				$page_dir = dirname( $file ) . '/page';
				if ( $fs->is_dir( $page_dir ) ) {
					$fs->delete( $page_dir, true );
				}
			}
		}
	}

	public static function purge_all(): void {
		if ( self::$purged_all ) {
			return;
		}
		self::$purged_all = true;
		$host = self::canonical_host();
		if ( $host !== '' ) {
			$fs = self::fs();
			$host_dir = DIVISC_CACHE_DIR . '/' . $host;
			if ( $fs->is_dir( $host_dir ) ) {
				$fs->delete( $host_dir, true );
			}
		}
	}

	private static function purge_post_dependents( int $post_id, ?WP_Post $post = null ): void {
		if ( self::$purged_all ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$post = $post ?: get_post( $post_id );
		if ( ! ( $post instanceof WP_Post ) || ! is_post_type_viewable( $post->post_type ) ) {
			return;
		}
		$permalink = get_permalink( $post );
		if ( is_string( $permalink ) ) {
			self::purge_url( $permalink );
		}
		self::purge_url( home_url( '/' ), true );
		$archive = get_post_type_archive_link( $post->post_type );
		if ( is_string( $archive ) ) {
			self::purge_url( $archive, true );
		}
		if ( $post->post_type === 'post' ) {
			$posts_page_id = (int) get_option( 'page_for_posts' );
			if ( $posts_page_id > 0 ) {
				$posts_page_url = get_permalink( $posts_page_id );
				if ( is_string( $posts_page_url ) ) {
					self::purge_url( $posts_page_url, true );
				}
			}
		}
		$taxonomies = get_object_taxonomies( $post->post_type, 'objects' );
		$term_ids_by_tax = array();
		foreach ( $taxonomies as $tax_name => $tax_obj ) {
			if ( ! is_taxonomy_viewable( $tax_name ) ) {
				continue;
			}
			$terms = wp_get_post_terms( $post->ID, $tax_name );
			if ( is_wp_error( $terms ) || empty( $terms ) ) {
				continue;
			}
			foreach ( $terms as $term ) {
				$term_ids_by_tax[ $tax_name ][] = (int) $term->term_id;
				self::purge_term_with_parents( $term );
			}
		}
		if ( $post->post_type !== 'page' && ! empty( $term_ids_by_tax ) ) {
			$related_ids = array();
			foreach ( $term_ids_by_tax as $tax_name => $ids ) {
				$objs = get_objects_in_term( $ids, $tax_name );
				if ( is_array( $objs ) ) {
					foreach ( $objs as $oid ) {
						$related_ids[ (int) $oid ] = true;
						if ( count( $related_ids ) >= 100 ) {
							break 2;
						}
					}
				}
			}
			foreach ( array_keys( $related_ids ) as $rid ) {
				if ( get_post_type( $rid ) === $post->post_type && get_post_status( $rid ) === 'publish' ) {
					$rlink = get_permalink( $rid );
					if ( is_string( $rlink ) ) {
						self::purge_url( $rlink );
					}
				}
			}
		}
	}

	private static function purge_term_with_parents( WP_Term $term ): void {
		$link = get_term_link( $term );
		if ( is_string( $link ) ) {
			self::purge_url( $link, true );
		}
		if ( $term->parent > 0 ) {
			$ancestors = get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' );
			foreach ( $ancestors as $ancestor_id ) {
				$parent_link = get_term_link( (int) $ancestor_id, $term->taxonomy );
				if ( is_string( $parent_link ) ) {
					self::purge_url( $parent_link, true );
				}
			}
		}
	}

	public static function on_transition_post_status( string $new_status, string $old_status, WP_Post $post ): void {
		if ( $new_status !== 'publish' && $old_status !== 'publish' ) {
			return;
		}
		self::purge_post_dependents( $post->ID, $post );
	}

	public static function on_before_delete_post( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! ( $post instanceof WP_Post ) || $post->post_status !== 'publish' || ! is_post_type_viewable( $post->post_type ) ) {
			return;
		}
		$link = get_permalink( $post );
		if ( is_string( $link ) ) {
			self::$pending_delete_urls[ $post_id ][] = $link;
		}
		self::purge_post_dependents( $post_id, $post );
	}

	public static function on_deleted_post( int $post_id ): void {
		if ( ! empty( self::$pending_delete_urls[ $post_id ] ) ) {
			foreach ( self::$pending_delete_urls[ $post_id ] as $url ) {
				self::purge_url( $url );
			}
			unset( self::$pending_delete_urls[ $post_id ] );
		}
	}

	public static function on_set_object_terms( int $object_id, array $terms, array $tt_ids, string $taxonomy, bool $append, array $old_tt_ids ): void {
		if ( ! is_taxonomy_viewable( $taxonomy ) ) {
			return;
		}
		$post = get_post( $object_id );
		if ( ! ( $post instanceof WP_Post ) || $post->post_status !== 'publish' || ! is_post_type_viewable( $post->post_type ) ) {
			return;
		}
		$all_tt = array_unique( array_merge( array_map( 'intval', $tt_ids ), array_map( 'intval', $old_tt_ids ) ) );
		foreach ( $all_tt as $tt_id ) {
			$term = get_term_by( 'term_taxonomy_id', $tt_id, $taxonomy );
			if ( $term instanceof WP_Term ) {
				self::purge_term_with_parents( $term );
			}
		}
		self::purge_post_dependents( $object_id, $post );
	}

	public static function on_term_change( int $term_id, int $tt_id, string $taxonomy ): void {
		if ( ! is_taxonomy_viewable( $taxonomy ) ) {
			return;
		}
		$term = get_term( $term_id, $taxonomy );
		if ( $term instanceof WP_Term ) {
			self::purge_term_with_parents( $term );
		}
		self::purge_url( home_url( '/' ), true );
	}

	public static function add_admin_bar_items( WP_Admin_Bar $bar ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'divine-static-cache',
				'title' => esc_html__( 'Divine Cache', 'divine-static-cache-server-load-503-shield' ),
				'href'  => admin_url( 'options-general.php?page=divine-static-cache' ),
			)
		);
		$bar->add_node(
			array(
				'id'     => 'divine-static-cache-purge-all',
				'parent' => 'divine-static-cache',
				'title'  => esc_html__( 'Purge All Cache', 'divine-static-cache-server-load-503-shield' ),
				'href'   => wp_nonce_url( admin_url( 'admin-post.php?action=divisc_purge_all' ), 'divisc_purge_all' ),
			)
		);
		if ( ! is_admin() ) {
			$path = self::current_request_path();
			if ( null !== $path ) {
				$current_url = home_url( $path );
				$bar->add_node(
					array(
						'id'     => 'divine-static-cache-purge-url',
						'parent' => 'divine-static-cache',
						'title'  => esc_html__( 'Purge This Page', 'divine-static-cache-server-load-503-shield' ),
						'href'   => wp_nonce_url( admin_url( 'admin-post.php?action=divisc_purge_url&target=' . rawurlencode( $current_url ) ), 'divisc_purge_url' ),
					)
				);
			}
		}
	}

	public static function add_admin_page(): void {
		add_options_page(
			__( 'Divine Static Cache', 'divine-static-cache-server-load-503-shield' ),
			__( 'Divine Static Cache', 'divine-static-cache-server-load-503-shield' ),
			'manage_options',
			'divine-static-cache',
			array( self::class, 'render_admin_page' )
		);
	}

	private static function cache_stats(): array {
		$fs = self::fs();
		$count = 0;
		$bytes = 0;
		$host = self::canonical_host();
		$dir = $host !== '' ? DIVISC_CACHE_DIR . '/' . $host : '';
		if ( $dir !== '' && $fs->is_dir( $dir ) ) {
			$it = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS )
			);
			foreach ( $it as $file ) {
				if ( $file->isFile() && $file->getExtension() === 'html' ) {
					++$count;
					$bytes += $file->getSize();
				}
			}
		}
		$htaccess_path = self::htaccess_path();
		$htaccess = $fs->exists( $htaccess_path ) ? $fs->get_contents( $htaccess_path ) : '';
		$active = is_string( $htaccess ) && str_contains( $htaccess, '# BEGIN ' . DIVISC_MARKER );
		return array(
			'count'    => $count,
			'bytes'    => $bytes,
			'htaccess' => $active,
			'writable' => $fs->is_dir( DIVISC_CACHE_DIR ) && $fs->is_writable( DIVISC_CACHE_DIR ),
		);
	}

	private static function sister_plugin_info(): ?object {
		$cached = get_transient( 'divisc_promo_dsf' );
		if ( is_object( $cached ) ) {
			return $cached;
		}
		if ( ! function_exists( 'plugins_api' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		}
		$info = plugins_api(
			'plugin_information',
			array(
				'slug'   => 'divine-smart-forms',
				'fields' => array(
					'icons'             => true,
					'short_description' => true,
					'active_installs'   => true,
					'rating'            => true,
					'num_ratings'       => true,
				),
			)
		);
		if ( ! is_wp_error( $info ) && is_object( $info ) ) {
			set_transient( 'divisc_promo_dsf', $info, 12 * HOUR_IN_SECONDS );
			return $info;
		}
		return null;
	}

	public static function render_admin_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'divine-static-cache-server-load-503-shield' ) );
		}
		if ( ! function_exists( 'install_plugin_install_status' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		}
		$stats = self::cache_stats();
		$sister = self::sister_plugin_info();
		$dsf_name = $sister && ! empty( $sister->name ) ? wp_strip_all_tags( $sister->name ) : 'Diviniket Forms - Drag & Drop Contact Form Builder';
		$dsf_desc = $sister && ! empty( $sister->short_description ) ? wp_strip_all_tags( $sister->short_description ) : 'Create responsive contact & lead forms using a fast drag & drop builder with Google Sheets sync and anti-spam protection.';
		$dsf_icon = '';
		if ( $sister && ! empty( $sister->icons ) && is_array( $sister->icons ) ) {
			$dsf_icon = (string) ( $sister->icons['2x'] ?? $sister->icons['1x'] ?? $sister->icons['svg'] ?? $sister->icons['default'] ?? '' );
		}
		$dsf_action_url = 'https://wordpress.org/plugins/divine-smart-forms/';
		$dsf_action_label = __( 'View on WordPress.org', 'divine-static-cache-server-load-503-shield' );
		$dsf_target_blank = true;
		if ( $sister ) {
			$install_status = install_plugin_install_status( $sister );
			if ( $install_status['status'] === 'install' && current_user_can( 'install_plugins' ) && ! empty( $install_status['url'] ) ) {
				$dsf_action_url = $install_status['url'];
				$dsf_action_label = __( 'Install Free Plugin', 'divine-static-cache-server-load-503-shield' );
				$dsf_target_blank = false;
			} elseif ( in_array( $install_status['status'], array( 'latest_installed', 'newer_installed', 'update_available' ), true ) && ! empty( $install_status['file'] ) ) {
				if ( is_plugin_active( $install_status['file'] ) ) {
					$dsf_action_url = 'https://wordpress.org/plugins/divine-smart-forms/';
					$dsf_action_label = __( 'Installed & Active', 'divine-static-cache-server-load-503-shield' );
				} elseif ( current_user_can( 'activate_plugins' ) ) {
					$dsf_action_url = wp_nonce_url( admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $install_status['file'] ) ), 'activate-plugin_' . $install_status['file'] );
					$dsf_action_label = __( 'Activate Plugin', 'divine-static-cache-server-load-503-shield' );
					$dsf_target_blank = false;
				}
			}
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Divine Static Cache', 'divine-static-cache-server-load-503-shield' ); ?></h1>
			<p><?php echo esc_html__( 'Apache static HTML full-page cache and traffic spike shield. Serves eligible public pages without running PHP or database queries.', 'divine-static-cache-server-load-503-shield' ); ?></p>

			<div style="display:flex;flex-wrap:wrap;gap:24px;align-items:flex-start;margin-top:18px;">
				<div style="flex:1 1 520px;background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:20px;">
					<h2 style="margin-top:0;"><?php echo esc_html__( 'Cache Status & Controls', 'divine-static-cache-server-load-503-shield' ); ?></h2>
					<table class="widefat striped" style="margin:14px 0;">
						<tbody>
							<tr><th><?php echo esc_html__( 'Cached HTML Pages', 'divine-static-cache-server-load-503-shield' ); ?></th><td><?php echo esc_html( (string) $stats['count'] ); ?></td></tr>
							<tr><th><?php echo esc_html__( 'Cache Size', 'divine-static-cache-server-load-503-shield' ); ?></th><td><?php echo esc_html( size_format( $stats['bytes'] ) ); ?></td></tr>
							<tr><th><?php echo esc_html__( '.htaccess Rewrite Rules', 'divine-static-cache-server-load-503-shield' ); ?></th><td><?php echo $stats['htaccess'] ? esc_html__( 'Active', 'divine-static-cache-server-load-503-shield' ) : esc_html__( 'Missing', 'divine-static-cache-server-load-503-shield' ); ?></td></tr>
							<tr><th><?php echo esc_html__( 'Cache Directory', 'divine-static-cache-server-load-503-shield' ); ?></th><td><?php echo $stats['writable'] ? esc_html__( 'Writable', 'divine-static-cache-server-load-503-shield' ) : esc_html__( 'Not Writable', 'divine-static-cache-server-load-503-shield' ); ?></td></tr>
						</tbody>
					</table>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:10px;">
						<input type="hidden" name="action" value="divisc_purge_all">
						<?php wp_nonce_field( 'divisc_purge_all' ); ?>
						<?php submit_button( __( 'Purge All Cache', 'divine-static-cache-server-load-503-shield' ), 'primary', 'submit', false ); ?>
					</form>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;">
						<input type="hidden" name="action" value="divisc_sync_htaccess">
						<?php wp_nonce_field( 'divisc_sync_htaccess' ); ?>
						<?php submit_button( __( 'Sync .htaccess Rules', 'divine-static-cache-server-load-503-shield' ), 'secondary', 'submit', false ); ?>
					</form>

					<hr style="margin:22px 0;">
					<h3><?php echo esc_html__( 'Purge Specific URL', 'divine-static-cache-server-load-503-shield' ); ?></h3>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="divisc_purge_url">
						<?php wp_nonce_field( 'divisc_purge_url' ); ?>
						<input type="url" name="target" class="regular-text" placeholder="<?php echo esc_attr( home_url( '/' ) ); ?>" required>
						<?php submit_button( __( 'Purge URL', 'divine-static-cache-server-load-503-shield' ), 'secondary', 'submit', false ); ?>
					</form>
				</div>

				<div style="flex:0 1 360px;display:flex;flex-direction:column;gap:16px;">
					<div style="background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:18px;">
						<h3 style="margin-top:0;"><?php echo esc_html__( 'More Free Plugins by Aditya Singh', 'divine-static-cache-server-load-503-shield' ); ?></h3>
						<div style="display:flex;gap:12px;align-items:flex-start;">
							<?php if ( $dsf_icon !== '' ) : ?>
								<span role="img" aria-label="<?php echo esc_attr( $dsf_name ); ?>" style="width:56px;height:56px;border-radius:6px;flex-shrink:0;display:inline-block;background-size:cover;background-position:center;background-image:url('<?php echo esc_url( $dsf_icon ); ?>');"></span>
							<?php else : ?>
								<span class="dashicons dashicons-feedback" style="font-size:36px;width:56px;height:56px;display:flex;align-items:center;justify-content:center;background:#f0f6fc;color:#2271b1;border-radius:6px;flex-shrink:0;"></span>
							<?php endif; ?>
							<div>
								<strong style="display:block;font-size:14px;margin-bottom:4px;"><?php echo esc_html( $dsf_name ); ?></strong>
								<p style="margin:0 0 10px;color:#50575e;font-size:13px;"><?php echo esc_html( $dsf_desc ); ?></p>
								<a href="<?php echo esc_url( $dsf_action_url ); ?>" class="button button-primary"<?php echo $dsf_target_blank ? ' target="_blank" rel="noopener noreferrer"' : ''; ?>><?php echo esc_html( $dsf_action_label ); ?></a>
								<a href="https://wordpress.org/plugins/divine-smart-forms/" class="button button-link" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Details', 'divine-static-cache-server-load-503-shield' ); ?></a>
							</div>
						</div>
					</div>

					<div style="background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:18px;">
						<h3 style="margin-top:0;"><?php echo esc_html__( 'About the Developer', 'divine-static-cache-server-load-503-shield' ); ?></h3>
						<p style="margin:0 0 10px;color:#50575e;font-size:13px;">
							<?php echo esc_html__( 'Built by Aditya Singh (Diviniket.in) — 100% free and open source for the WordPress community.', 'divine-static-cache-server-load-503-shield' ); ?>
						</p>
						<p style="margin:0;display:flex;flex-wrap:wrap;gap:8px;">
							<a href="https://diviniket.in" class="button button-secondary" target="_blank" rel="noopener noreferrer">Diviniket.in</a>
							<a href="https://www.linkedin.com/in/devadityadivine" class="button button-secondary" target="_blank" rel="noopener noreferrer">LinkedIn</a>
							<a href="https://www.youtube.com/channel/UCzNLPUtOtWqrg0RpDq9JCMQ" class="button button-secondary" target="_blank" rel="noopener noreferrer">YouTube</a>
							<a href="https://profiles.wordpress.org/divineboyaditya/" class="button button-secondary" target="_blank" rel="noopener noreferrer">WordPress.org</a>
						</p>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	public static function handle_purge_all(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'divine-static-cache-server-load-503-shield' ) );
		}
		check_admin_referer( 'divisc_purge_all' );
		self::purge_all();
		self::redirect_with_notice( 'purged_all' );
	}

	public static function handle_purge_url(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'divine-static-cache-server-load-503-shield' ) );
		}
		check_admin_referer( 'divisc_purge_url' );
		$target = ( isset( $_REQUEST['target'] ) && is_string( $_REQUEST['target'] ) ) ? esc_url_raw( wp_unslash( $_REQUEST['target'] ) ) : '';
		if ( $target !== '' ) {
			self::purge_url( $target, true );
		}
		self::redirect_with_notice( 'purged_url' );
	}

	public static function handle_sync_htaccess(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'divine-static-cache-server-load-503-shield' ) );
		}
		check_admin_referer( 'divisc_sync_htaccess' );
		self::ensure_cache_dir();
		$ok = self::sync_htaccess( true );
		self::redirect_with_notice( $ok ? 'synced' : 'sync_failed' );
	}

	private static function redirect_with_notice( string $code ): void {
		set_transient( 'divisc_notice_' . get_current_user_id(), $code, 30 );
		$ref = wp_get_referer();
		$dest = $ref ? $ref : admin_url( 'options-general.php?page=divine-static-cache' );
		wp_safe_redirect( $dest );
		exit;
	}

	public static function render_admin_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$key = 'divisc_notice_' . get_current_user_id();
		$code = get_transient( $key );
		if ( ! is_string( $code ) || $code === '' ) {
			return;
		}
		delete_transient( $key );
		$messages = array(
			'purged_all'  => array( 'success', __( 'Divine Static Cache purged.', 'divine-static-cache-server-load-503-shield' ) ),
			'purged_url'  => array( 'success', __( 'Target URL cache purged.', 'divine-static-cache-server-load-503-shield' ) ),
			'synced'      => array( 'success', __( 'Apache .htaccess cache rules synced.', 'divine-static-cache-server-load-503-shield' ) ),
			'sync_failed' => array( 'error', __( 'Unable to update .htaccess. Check file permissions.', 'divine-static-cache-server-load-503-shield' ) ),
		);
		if ( isset( $messages[ $code ] ) ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $messages[ $code ][0] ), esc_html( $messages[ $code ][1] ) );
		}
	}
}

Divine_Static_Cache::init();
