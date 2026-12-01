<?php
/**
 * Boots the region map engine: the requirements check,
 * the autoloader and the services.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Core;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Plugin {

    /**
     * Engine version.
     *
     * @since 1.0.0
     * @var   string
     */
    const VERSION = '1.0.0';

    /**
     * The oldest WP Store Locator version the engine runs on.
     *
     * @since 1.0.0
     * @var   string
     */
    const MIN_CORE = '3.1.0';

    /**
     * The bundled data folder, relative to the engine folder: data/<format>/<data version>/.
     *
     * @since 1.0.0
     * @var   string
     */
    const DATA_PATH = 'data/1/2026.1/';

    /**
     * The booted engine, or null before boot().
     *
     * @since 1.0.0
     * @var   Plugin|null
     */
    private static $instance = null;

    /**
     * The folder that holds includes/ and data/, with a trailing slash.
     *
     * @since 1.0.0
     * @var   string
     */
    private $dir;

    /**
     * The URL of that folder, with a trailing slash.
     *
     * @since 1.0.0
     * @var   string
     */
    private $url;

    /**
     * The bundled manifest.
     *
     * @since 1.0.0
     * @var   Manifest
     */
    private $manifest;

    /**
     * Loads pack files.
     *
     * @since 1.0.0
     * @var   Pack_Store
     */
    private $packs;

    /**
     * Turns coordinates into region IDs.
     *
     * @since 1.0.0
     * @var   Tagger
     */
    private $tagger;

    /**
     * Counts stores per region.
     *
     * @since 1.0.0
     * @var   Counts
     */
    private $counts;

    /**
     * Keeps the stores' tags up to date.
     *
     * @since 1.0.0
     * @var   Tag_Queue
     */
    private $queue;

    /**
     * The region map settings.
     *
     * @since 1.0.0
     * @var   Settings
     */
    private $settings;

    /**
     * Builds the map HTML.
     *
     * @since 1.0.0
     * @var   \WPSL\Region_Maps\Frontend\Renderer
     */
    private $renderer;

    /**
     * The map's script and stylesheet.
     *
     * @since 1.0.0
     * @var   \WPSL\Region_Maps\Frontend\Assets
     */
    private $assets;

    /**
     * The [wpsl_region_map] shortcode.
     *
     * @since 1.0.0
     * @var   \WPSL\Region_Maps\Frontend\Shortcode
     */
    private $shortcode;

    /**
     * The region pages' clean URLs.
     *
     * @since 1.0.0
     * @var   \WPSL\Region_Maps\Frontend\Region_Urls
     */
    private $region_urls;

    /**
     * Boot the engine from $dir, once.
     *
     * Call on plugins_loaded priority 10 or later: WP Store Locator defines
     * WPSL_VERSION_NUM at priority 5.
     *
     * @since  1.0.0
     * @param  string $dir The engine folder, with a trailing slash.
     * @param  string $url The URL of that folder, with a trailing slash.
     * @return bool   True when this call booted the engine.
     */
    public static function boot( $dir, $url ) {
        if ( defined( 'WPSL_REGION_MAPS_VERSION' ) ) {
            return false;
        }

        if ( ! self::requirements_met() ) {
            add_action( 'admin_notices', [ __CLASS__, 'requirements_notice' ] );
            add_action( 'network_admin_notices', [ __CLASS__, 'requirements_notice' ] );
            return false;
        }

        define( 'WPSL_REGION_MAPS_VERSION', self::VERSION );

        spl_autoload_register( function ( $class ) use ( $dir ) {
            $file = self::class_file( $dir, $class );

            if ( $file && file_exists( $file ) ) {
                require $file;
            }
        } );

        self::$instance = new self( $dir, $url );
        self::$instance->init();

        return true;
    }

    /**
     * The booted engine.
     *
     * @since  1.0.0
     * @return Plugin|null
     */
    public static function instance() {
        return self::$instance;
    }

    /**
     * The file of an engine class, following WP Store Locator's rule:
     * WPSL\Region_Maps\Core\Tag_Queue is includes/core/class-tag-queue.php.
     *
     * @since  1.0.0
     * @param  string $dir   The engine folder, with a trailing slash.
     * @param  string $class Fully qualified class name.
     * @return string|null   Null for classes outside WPSL\Region_Maps.
     */
    public static function class_file( $dir, $class ) {
        $prefix = 'WPSL\\Region_Maps\\';

        if ( 0 !== strncmp( $prefix, $class, strlen( $prefix ) ) ) {
            return null;
        }

        $relative = substr( $class, strlen( $prefix ) );

        if ( ! preg_match( '/^[A-Za-z0-9_\\\\]+$/', $relative ) ) {
            return null;
        }

        $parts = explode( '\\', $relative );
        $name  = array_pop( $parts );
        $path  = $parts ? strtolower( str_replace( '_', '-', implode( '/', $parts ) ) ) . '/' : '';

        return $dir . 'includes/' . $path . 'class-' . strtolower( str_replace( '_', '-', $name ) ) . '.php';
    }

    /**
     * The installed WP Store Locator version.
     *
     * @since  1.0.0
     * @return string WPSL_VERSION_NUM, or '' when WP Store Locator isn't loaded.
     */
    public static function core_version() {
        $version = defined( 'WPSL_VERSION_NUM' ) ? (string) WPSL_VERSION_NUM : '';

        /**
         * Filters the WP Store Locator version the engine checks against MIN_CORE.
         *
         * Meant for tests: the check runs on plugins_loaded.
         *
         * @since 1.0.0
         * @param string $version WPSL_VERSION_NUM, or ''.
         */
        return (string) apply_filters( 'wpsl_region_maps_core_version', $version );
    }

    /**
     * Whether WP Store Locator is loaded and at least MIN_CORE.
     *
     * @since  1.0.0
     * @return bool
     */
    public static function requirements_met() {
        $version = self::core_version();

        return '' !== $version && version_compare( $version, self::MIN_CORE, '>=' );
    }

    /**
     * The admin notice shown instead of booting.
     *
     * @since  1.0.0
     * @return void
     */
    public static function requirements_notice() {
        if ( ! current_user_can( 'activate_plugins' ) ) {
            return;
        }

        $installed = self::core_version();

        if ( '' === $installed ) {
            /* translators: %s: the minimum WP Store Locator version, e.g. 3.1.0 */
            $message = sprintf( __( 'EasyRegions requires WP Store Locator %s or later. Install and activate WP Store Locator to use it.', 'easyregions-store-locator-maps' ), self::MIN_CORE );
        } else {
            /* translators: 1: the minimum WP Store Locator version, 2: the installed version */
            $message = sprintf( __( 'EasyRegions requires WP Store Locator %1$s or later, this site runs %2$s. Update WP Store Locator to use it.', 'easyregions-store-locator-maps' ), self::MIN_CORE, $installed );
        }

        echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>';
    }

    /**
     * Class constructor.
     *
     * @since 1.0.0
     * @param string $dir The engine folder, with a trailing slash.
     * @param string $url The URL of that folder, with a trailing slash.
     */
    private function __construct( $dir, $url ) {
        $this->dir = $dir;
        $this->url = $url;
    }

    /**
     * Create the services and register their hooks.
     *
     * @since  1.0.0
     * @return void
     */
    private function init() {
        $this->manifest  = new Manifest( $this->dir . self::DATA_PATH . 'manifest.json' );
        $this->packs     = new Pack_Store( $this->dir . self::DATA_PATH, $this->manifest );
        $this->tagger    = new Tagger( $this->packs );
        $this->counts    = new Counts();
        $this->queue     = new Tag_Queue( $this->tagger, $this->manifest, $this->counts );
        $this->settings  = new Settings();
        $this->renderer  = new \WPSL\Region_Maps\Frontend\Renderer( $this, new \WPSL\Region_Maps\Frontend\Store_List() );
        $this->assets    = new \WPSL\Region_Maps\Frontend\Assets( $this );
        $this->shortcode = new \WPSL\Region_Maps\Frontend\Shortcode( $this );

        $this->region_urls = new \WPSL\Region_Maps\Frontend\Region_Urls( $this );

        $this->counts->register();
        $this->queue->register();
        $this->assets->register();
        $this->shortcode->register();
        $this->region_urls->register();
        ( new \WPSL\Region_Maps\Frontend\Rest_Controller( $this ) )->register();
        ( new \WPSL\Region_Maps\Admin\Block( $this ) )->register();

        $sample = new \WPSL\Region_Maps\Admin\Sample_Data( $this );
        $sample->register_edits();

        if ( is_admin() ) {
            ( new \WPSL\Region_Maps\Admin\Page( $this ) )->register();
            $sample->register();
        }
    }

    /**
     * The map levels this site has: 'country' and 'admin1', and 'admin2'
     * when WP Store Locator Pro adds counties.
     *
     * @since  1.0.0
     * @return string[]
     */
    public static function levels() {
        /**
         * Filters the map levels. WP Store Locator Pro adds 'admin2'.
         *
         * Changing the levels makes every store be tagged again.
         *
         * @since 1.0.0
         * @param string[] $levels [ 'country', 'admin1' ]
         */
        return array_values( (array) apply_filters( 'wpsl_region_maps_levels', [ 'country', 'admin1' ] ) );
    }

    /**
     * The engine folder, with a trailing slash.
     *
     * @since  1.0.0
     * @return string
     */
    public function dir() {
        return $this->dir;
    }

    /**
     * The URL of the engine folder, with a trailing slash.
     *
     * @since  1.0.0
     * @return string
     */
    public function url() {
        return $this->url;
    }

    /**
     * The bundled data folder, with a trailing slash.
     *
     * @since  1.0.0
     * @return string
     */
    public function data_dir() {
        return $this->dir . self::DATA_PATH;
    }

    /**
     * The bundled manifest.
     *
     * @since  1.0.0
     * @return Manifest
     */
    public function manifest() {
        return $this->manifest;
    }

    /**
     * Loads pack files.
     *
     * @since  1.0.0
     * @return Pack_Store
     */
    public function packs() {
        return $this->packs;
    }

    /**
     * Turns coordinates into region IDs.
     *
     * @since  1.0.0
     * @return Tagger
     */
    public function tagger() {
        return $this->tagger;
    }

    /**
     * Counts stores per region.
     *
     * @since  1.0.0
     * @return Counts
     */
    public function counts() {
        return $this->counts;
    }

    /**
     * Keeps the stores' tags up to date.
     *
     * @since  1.0.0
     * @return Tag_Queue
     */
    public function queue() {
        return $this->queue;
    }

    /**
     * The region map settings.
     *
     * @since  1.0.0
     * @return Settings
     */
    public function settings() {
        return $this->settings;
    }

    /**
     * Builds the map HTML.
     *
     * @since  1.0.0
     * @return \WPSL\Region_Maps\Frontend\Renderer
     */
    public function renderer() {
        return $this->renderer;
    }

    /**
     * The map's script and stylesheet.
     *
     * @since  1.0.0
     * @return \WPSL\Region_Maps\Frontend\Assets
     */
    public function assets() {
        return $this->assets;
    }

    /**
     * The [wpsl_region_map] shortcode.
     *
     * @since  1.0.0
     * @return \WPSL\Region_Maps\Frontend\Shortcode
     */
    public function shortcode() {
        return $this->shortcode;
    }

    /**
     * The region pages' clean URLs.
     *
     * @since  1.0.0
     * @return \WPSL\Region_Maps\Frontend\Region_Urls
     */
    public function region_urls() {
        return $this->region_urls;
    }
}
