<?php
/**
 * Plugin Name: RightBlogger
 * Plugin URI: https://rightblogger.com/wordpress
 * Description: Connect your WordPress site to RightBlogger to publish AI-generated content directly.
 * Version: 1.6.6
 * Author: RightBlogger
 * Author URI: https://rightblogger.com
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: rightblogger
 * Requires at least: 5.8
 * Requires PHP: 7.4
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Plugin constants
define('RIGHTBLOGGER_VERSION', '1.6.6');
define('RIGHTBLOGGER_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('RIGHTBLOGGER_PLUGIN_URL', plugin_dir_url(__FILE__));

// Allow overriding API URL via wp-config.php for development
// Add this to wp-config.php: define('RIGHTBLOGGER_API_URL', 'http://localhost:3000');
if (!defined('RIGHTBLOGGER_API_URL')) {
    define('RIGHTBLOGGER_API_URL', 'https://rightblogger.com');
}

/**
 * Main RightBlogger Connect Class
 */
class RightBlogger_Connect {
    
    /**
     * Option name for storing the connection key
     */
    const OPTION_CONNECTION_KEY = 'rightblogger_connection_key';
    const OPTION_PROJECT_ID = 'rightblogger_project_id';
    const OPTION_PROJECT_NAME = 'rightblogger_project_name';
    const OPTION_CONNECTED_AT = 'rightblogger_connected_at';
    const OPTION_INDEXNOW_KEY = 'rightblogger_indexnow_key';
    // Last-known white-label branding for this connection. Persistent (an
    // option, not a transient) with an embedded _checked_at for hourly
    // stale-while-revalidate refresh, so the sidebar label / page title never
    // flicker back to "RightBlogger" when a cache expires.
    const OPTION_BRANDING = 'rightblogger_branding';

    // Short-lived cache of the account's embeddable Tool Studio tools,
    // used to populate the Gutenberg block's dropdown and decide block
    // availability without hitting RightBlogger on every editor load. Cleared on
    // disconnect.
    const TRANSIENT_STUDIO_TOOLS = 'rightblogger_studio_tools';

    // Short-lived cache of the live connection check ('valid'|'invalid') used by
    // the settings page. A project deleted in RightBlogger leaves this plugin's
    // local options intact, so without re-checking the page keeps showing a
    // stale "Connected". Only definitive results are cached; network blips aren't.
    const TRANSIENT_CONN_STATUS = 'rightblogger_conn_status';

    // Admin toggle: whether the "RightBlogger Tool" editor block is available.
    // Defaults ON; an admin (e.g. an agency) can turn it off to hide the block
    // from a client. Front-end rendering of already-embedded tools is
    // unaffected so disabling never breaks live pages.
    const OPTION_BLOCK_ENABLED = 'rightblogger_studio_block_enabled';

    // Admin toggle: the Site Agent box on the wp-admin Dashboard. Defaults OFF;
    // an admin opts in from the settings page. Its data is cached briefly in
    // TRANSIENT_AGENT_WIDGET so the Dashboard never waits on RightBlogger twice.
    const OPTION_DASHBOARD_WIDGET = 'rightblogger_dashboard_widget_enabled';
    const TRANSIENT_AGENT_WIDGET = 'rightblogger_agent_widget';

    // Per-user (per-site on multisite) token that rides on the connect
    // return_url beside the nonce. See handle_callback() for why.
    const USER_OPTION_CONNECT_STATE = 'rightblogger_connect_state';

    /**
     * Instance
     */
    private static $instance = null;

    /**
     * Get instance
     */
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    /**
     * Constructor
     */
    private function __construct() {
        // Initialize hooks
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'handle_callback'));
        add_action('admin_init', array($this, 'handle_disconnect'));
        add_action('admin_init', array($this, 'handle_dismiss_notice'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_scripts'));
        add_action('rest_api_init', array($this, 'register_rest_routes'));
        // Last, so it runs after a "REST API for logged-in users only" filter.
        add_filter('rest_authentication_errors', array($this, 'allow_keyed_rest_requests'), PHP_INT_MAX);

        // Gutenberg "RightBlogger Tool" block (Tool Studio embed picker)
        add_action('init', array($this, 'register_blocks'));
        add_action('admin_init', array($this, 'register_settings'));
        // Editor script is enqueued separately (not via the block's editor_script
        // arg) so we can gate it on availability — see enqueue_block_editor_assets_maybe().
        add_action('enqueue_block_editor_assets', array($this, 'enqueue_block_editor_assets_maybe'));

        // Opt-in Site Agent box on the wp-admin Dashboard
        add_action('wp_dashboard_setup', array($this, 'register_dashboard_widget'));
        add_action('wp_ajax_rightblogger_agent_widget', array($this, 'ajax_agent_widget'));
        
        // Show admin notice if not connected
        add_action('admin_notices', array($this, 'show_connection_notice'));

        // Add settings link on plugins page
        add_filter('plugin_action_links_' . plugin_basename(__FILE__), array($this, 'add_settings_link'));

        // White-label this plugin's own row on the Plugins screen (runtime).
        add_filter('all_plugins', array($this, 'filter_plugins_list'));

        // Post status tracking — fire webhook when a RightBlogger-managed post changes status
        add_action('transition_post_status', array($this, 'handle_post_status_change'), 10, 3);
        add_action('rightblogger_retry_webhook', array($this, 'retry_status_webhook'));

        // IndexNow — serve the key verification file and ensure key exists for upgrades
        add_action('template_redirect', array($this, 'serve_indexnow_key_file'));
        add_action('admin_init', array($this, 'maybe_generate_indexnow_key'));
    }
    
    /**
     * Add admin menu
     */
    public function add_admin_menu() {
        // Label the Settings submenu (and page title / browser tab) with the
        // agency brand for white-label sites; falls back to "RightBlogger".
        // The menu SLUG stays 'rightblogger' so the update checker, CSS enqueue
        // hook, screen id, and callback handlers are all unaffected.
        $label = $this->get_menu_label();
        add_options_page(
            $label,
            $label,
            'manage_options',
            'rightblogger',
            array($this, 'render_settings_page')
        );
    }

    /**
     * Label for the Settings submenu and page title. Uses the cached
     * white-label org name when present so the client sees the agency brand
     * instead of "RightBlogger". Reads the cache only (never makes a network
     * call) since this runs on every admin page load — the cache is warmed by
     * the settings page and on connect. The label is only ever the agency's
     * real org name or "RightBlogger" — there is no generic in-between, so a
     * white-label account that hasn't named itself yet just shows RightBlogger.
     */
    private function get_menu_label() {
        $stored = get_option(self::OPTION_BRANDING);
        // Resolve once if connected but never fetched yet, so even the first
        // admin page after connecting/upgrading is labeled correctly. The
        // option persists thereafter, so this doesn't refetch on every load.
        if (!is_array($stored) && $this->is_connected()) {
            $this->get_branding();
            $stored = get_option(self::OPTION_BRANDING);
        }
        if (is_array($stored) && !empty($stored['white_label']) && !empty($stored['org_name'])) {
            return $stored['org_name'];
        }
        return __('RightBlogger', 'rightblogger');
    }
    
    /**
     * Add settings link on plugins page
     */
    public function add_settings_link($links) {
        $settings_link = '<a href="' . admin_url('options-general.php?page=rightblogger') . '">' . __('Settings', 'rightblogger') . '</a>';
        array_unshift($links, $settings_link);
        return $links;
    }

    /**
     * White-label this plugin's row on the Plugins screen (Name / Author /
     * Description / links). WordPress reads the static header from disk, so a
     * runtime filter is the only way to rebrand the row without shipping a
     * separate build. Reads the cached branding option ONLY (never a network
     * call — all_plugins also runs during update checks). Non-white-label
     * sites are returned untouched.
     *
     * Note: the plugin FOLDER on disk stays 'rightblogger' (visible only via
     * FTP / a file manager, never in wp-admin). Renaming the folder would need
     * a separate neutral build.
     */
    public function filter_plugins_list($plugins) {
        $stored = get_option(self::OPTION_BRANDING);
        // Only rebrand the row when there's an actual agency name to show.
        // Without one, leave the row untouched so it stays the stock
        // "RightBlogger" header — never a generic placeholder.
        if (!is_array($stored) || empty($stored['white_label']) || empty($stored['org_name'])) {
            return $plugins;
        }

        $self = plugin_basename(__FILE__);
        if (!isset($plugins[$self])) {
            return $plugins;
        }

        $name = $stored['org_name'];
        $uri  = !empty($stored['support_url']) ? $stored['support_url'] : '';

        $plugins[$self]['Name']        = $name;
        $plugins[$self]['Title']       = $name;
        $plugins[$self]['Author']      = $name;
        $plugins[$self]['AuthorName']  = $name;
        $plugins[$self]['Description'] = __('Publish content directly to your WordPress site.', 'rightblogger');
        $plugins[$self]['PluginURI']   = $uri;
        $plugins[$self]['AuthorURI']   = $uri;

        return $plugins;
    }
    
    /**
     * Show admin notice if plugin is not connected
     */
    public function show_connection_notice() {
        // Don't show if already connected
        if ($this->is_connected()) {
            return;
        }
        
        // Don't show if user can't manage options
        if (!current_user_can('manage_options')) {
            return;
        }
        
        // Don't show if we're already on the RightBlogger settings page
        $screen = get_current_screen();
        if ($screen && $screen->id === 'settings_page_rightblogger') {
            return;
        }
        
        // Don't show if the notice has been dismissed
        if (get_option('rightblogger_notice_dismissed')) {
            return;
        }
        
        $settings_url = admin_url('options-general.php?page=rightblogger');
        $dismiss_url = wp_nonce_url(
            add_query_arg('rightblogger_dismiss_notice', '1'),
            'rightblogger_dismiss_notice'
        );
        
        ?>
        <div class="notice notice-warning is-dismissible rightblogger-setup-notice">
            <p>
                <strong><?php esc_html_e('RightBlogger is almost ready!', 'rightblogger'); ?></strong>
                <?php esc_html_e('Connect your site to RightBlogger to start publishing AI-generated content directly to WordPress.', 'rightblogger'); ?>
            </p>
            <p>
                <a href="<?php echo esc_url($settings_url); ?>" class="button button-primary">
                    <?php esc_html_e('Connect to RightBlogger', 'rightblogger'); ?>
                </a>
                <a href="<?php echo esc_url($dismiss_url); ?>" class="button button-secondary" style="margin-left: 10px;">
                    <?php esc_html_e('Dismiss', 'rightblogger'); ?>
                </a>
            </p>
        </div>
        <?php
    }
    
    /**
     * Handle dismiss notice action
     */
    public function handle_dismiss_notice() {
        if (!isset($_GET['rightblogger_dismiss_notice'])) {
            return;
        }
        
        // Verify nonce
        if (!isset($_GET['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'rightblogger_dismiss_notice')) {
            return;
        }
        
        // Verify user can manage options
        if (!current_user_can('manage_options')) {
            return;
        }
        
        // Set the dismissed flag
        update_option('rightblogger_notice_dismissed', true);
        
        // Redirect to remove query args
        wp_safe_redirect(remove_query_arg(array('rightblogger_dismiss_notice', '_wpnonce')));
        exit;
    }
    
    /**
     * Enqueue admin scripts and styles
     */
    public function enqueue_admin_scripts($hook) {
        if ('settings_page_rightblogger' !== $hook) {
            return;
        }
        
        wp_enqueue_style(
            'rightblogger-admin',
            RIGHTBLOGGER_PLUGIN_URL . 'assets/css/admin.css',
            array(),
            RIGHTBLOGGER_VERSION
        );
    }
    
    /**
     * Handle OAuth callback from RightBlogger
     */
    public function handle_callback() {
        if (!isset($_GET['page']) || $_GET['page'] !== 'rightblogger') {
            return;
        }
        
        if (!isset($_GET['connection_key']) || !isset($_GET['status'])) {
            return;
        }
        
        // Verify user can manage options
        if (!current_user_can('manage_options')) {
            return;
        }
        
        // The nonce rides out on the return_url built in render_settings_page()
        // and comes back on the redirect. It is mandatory: without it, any link
        // an admin clicks could store a connection key the sender chose, and
        // that key unlocks the publish endpoints, which save unfiltered HTML.
        $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
        $state = isset($_GET['rb_state']) ? sanitize_text_field(wp_unslash($_GET['rb_state'])) : '';
        // The nonce is bound to the login session that clicked Connect, so a
        // site that makes the admin log in again on the way back (cookie
        // hardening, an expired session) fails it on a genuine connection and
        // RightBlogger is left holding a key the site never saved. The state
        // token is bound to the user instead and survives a re-login. Either
        // proves this admin started the flow; a forged link carries neither.
        if (!wp_verify_nonce($nonce, 'rightblogger_callback') && !$this->connect_state_matches($state)) {
            add_settings_error(
                'rightblogger_messages',
                'rightblogger_error',
                __('Security check failed. Please try again.', 'rightblogger'),
                'error'
            );
            return;
        }
        // One use: a return_url left in history can't connect the site later.
        delete_user_option(get_current_user_id(), self::USER_OPTION_CONNECT_STATE);

        $status = sanitize_text_field(wp_unslash($_GET['status']));
        
        if ($status === 'connected') {
            $connection_key = sanitize_text_field(wp_unslash($_GET['connection_key']));
            $project_id = isset($_GET['project_id']) ? absint($_GET['project_id']) : 0;
            $project_name = isset($_GET['project_name']) ? sanitize_text_field(wp_unslash($_GET['project_name'])) : '';
            
            // Validate connection key format
            if (!$this->is_valid_connection_key($connection_key)) {
                add_settings_error(
                    'rightblogger_messages',
                    'rightblogger_error',
                    __('Invalid connection key received.', 'rightblogger'),
                    'error'
                );
                return;
            }
            
            // Store the connection (key format is valid)
            update_option(self::OPTION_CONNECTION_KEY, $connection_key);
            update_option(self::OPTION_PROJECT_ID, $project_id);
            update_option(self::OPTION_PROJECT_NAME, $project_name);
            update_option(self::OPTION_CONNECTED_AT, current_time('mysql'));

            // Warm white-label branding now so the sidebar label, page title,
            // and settings page reflect the agency brand immediately on the
            // post-connect redirect (rather than one page-load later).
            delete_option(self::OPTION_BRANDING);
            $this->get_branding();

            // Dismiss the setup notice since we're now connected
            update_option('rightblogger_notice_dismissed', true);

            // Generate IndexNow key for search engine notifications
            $this->get_indexnow_key();
            
            // Try to verify the connection with RightBlogger (optional, for extra security)
            $verified = $this->verify_connection($connection_key);
            
            if ($verified) {
                // Seed the settings-page connection cache so it shows connected
                // immediately and clears any stale 'invalid' from a prior link.
                set_transient(self::TRANSIENT_CONN_STATUS, 'valid', 15 * MINUTE_IN_SECONDS);
                add_settings_error(
                    'rightblogger_messages',
                    'rightblogger_success',
                    sprintf(
                        /* translators: %s: RightBlogger project name. */
                        __('Successfully connected to RightBlogger project: %s', 'rightblogger'),
                        esc_html($project_name)
                    ),
                    'success'
                );
            } else {
                // Verification didn't confirm (often a dev/network blip). Don't
                // cache a disconnect — let the settings page re-check.
                delete_transient(self::TRANSIENT_CONN_STATUS);
                // Connection stored but verification failed (might be network/dev environment issue)
                add_settings_error(
                    'rightblogger_messages',
                    'rightblogger_warning',
                    sprintf(
                        /* translators: %s: RightBlogger project name. */
                        __('Connected to RightBlogger project: %s (verification pending)', 'rightblogger'),
                        esc_html($project_name)
                    ),
                    'warning'
                );
            }
        } elseif ($status === 'cancelled') {
            add_settings_error(
                'rightblogger_messages',
                'rightblogger_info',
                __('Connection was cancelled.', 'rightblogger'),
                'info'
            );
        }
        
        // Clean up URL
        wp_safe_redirect(admin_url('options-general.php?page=rightblogger'));
        exit;
    }
    
    /**
     * Handle disconnect
     */
    public function handle_disconnect() {
        if (!isset($_GET['page']) || $_GET['page'] !== 'rightblogger') {
            return;
        }
        
        if (!isset($_GET['action']) || $_GET['action'] !== 'disconnect') {
            return;
        }
        
        // Verify nonce
        if (!isset($_GET['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'rightblogger_disconnect')) {
            add_settings_error(
                'rightblogger_messages',
                'rightblogger_error',
                __('Security check failed.', 'rightblogger'),
                'error'
            );
            return;
        }
        
        // Verify user can manage options
        if (!current_user_can('manage_options')) {
            return;
        }
        
        // Delete connection data
        delete_option(self::OPTION_CONNECTION_KEY);
        delete_option(self::OPTION_PROJECT_ID);
        delete_option(self::OPTION_PROJECT_NAME);
        delete_option(self::OPTION_CONNECTED_AT);
        delete_option(self::OPTION_BRANDING);

        // Drop the cached Tool Studio list so a reconnect to a different
        // account never shows the previous account's tools in the block.
        delete_transient(self::TRANSIENT_STUDIO_TOOLS);
        delete_transient(self::TRANSIENT_CONN_STATUS);
        delete_transient(self::TRANSIENT_AGENT_WIDGET);
        
        // Reset the notice dismissed flag so it shows again
        delete_option('rightblogger_notice_dismissed');
        
        add_settings_error(
            'rightblogger_messages',
            'rightblogger_success',
            __('Successfully disconnected from RightBlogger.', 'rightblogger'),
            'success'
        );
        
        // Clean up URL
        wp_safe_redirect(admin_url('options-general.php?page=rightblogger'));
        exit;
    }
    
    /**
     * Verify connection with RightBlogger
     */
    private function verify_connection($connection_key) {
        $response = wp_remote_post(
            RIGHTBLOGGER_API_URL . '/api/wordpress-plugin/verify',
            array(
                'timeout' => 15,
                'headers' => array(
                    'Content-Type' => 'application/json',
                    'X-Connection-Key' => $connection_key,
                ),
                'body' => wp_json_encode(array(
                    'site_url' => home_url(),
                )),
            )
        );
        
        if (is_wp_error($response)) {
            return false;
        }
        
        $body = json_decode(wp_remote_retrieve_body($response), true);
        
        return isset($body['valid']) && $body['valid'] === true;
    }

    /**
     * Live connection status against RightBlogger, cached in a transient so the
     * settings page doesn't hit the API on every load.
     *
     * Distinguishes a definitive 'invalid' (project deleted or connection
     * revoked → the /verify endpoint answers with valid:false, e.g. 401/403/404)
     * from an 'unknown' (network error / timeout / 5xx). We only downgrade the UI
     * on a definitive invalid; a transient failure keeps showing "connected" so a
     * blip doesn't cry wolf.
     *
     * @return string 'valid' | 'invalid' | 'unknown'
     */
    private function connection_status() {
        $key = get_option(self::OPTION_CONNECTION_KEY);
        if (empty($key)) {
            return 'invalid';
        }

        $cached = get_transient(self::TRANSIENT_CONN_STATUS);
        if ($cached === 'valid' || $cached === 'invalid') {
            return $cached;
        }

        $response = wp_remote_post(
            RIGHTBLOGGER_API_URL . '/api/wordpress-plugin/verify',
            array(
                'timeout' => 15,
                'headers' => array(
                    'Content-Type'     => 'application/json',
                    'X-Connection-Key' => $key,
                ),
                'body' => wp_json_encode(array('site_url' => home_url())),
            )
        );

        if (is_wp_error($response)) {
            return 'unknown';
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        // No real HTTP answer, or a server-side error — don't trust as a disconnect.
        if ($code < 200 || $code >= 500) {
            return 'unknown';
        }

        $body  = json_decode(wp_remote_retrieve_body($response), true);
        $valid = isset($body['valid']) && $body['valid'] === true;
        $status = $valid ? 'valid' : 'invalid';
        // Re-confirm 'valid' every 15 min; re-check a disconnect a little sooner
        // in case the user reconnects.
        set_transient(
            self::TRANSIENT_CONN_STATUS,
            $status,
            ($valid ? 15 : 5) * MINUTE_IN_SECONDS
        );
        return $status;
    }

    /**
     * Validate connection key format
     */
    private function is_valid_connection_key($key) {
        if (empty($key) || !is_string($key)) {
            return false;
        }
        // Format: rbwp_64hexchars
        return (bool) preg_match('/^rbwp_[a-f0-9]{64}$/', $key);
    }

    /**
     * The current user's connect state token, minted on demand. Reused while it
     * has an hour left, so two open settings tabs agree and a click is never
     * minutes from expiry, then rotated. handle_callback() deletes it on use.
     */
    private function connect_state_token() {
        $user_id = get_current_user_id();
        $state = get_user_option(self::USER_OPTION_CONNECT_STATE, $user_id);
        if (!is_array($state) || empty($state['token']) || empty($state['expires'])
            || (int) $state['expires'] - time() < HOUR_IN_SECONDS) {
            $state = array(
                'token'   => wp_generate_password(32, false),
                'expires' => time() + DAY_IN_SECONDS,
            );
            update_user_option($user_id, self::USER_OPTION_CONNECT_STATE, $state);
        }
        return $state['token'];
    }

    /**
     * Whether $token is the current user's unexpired connect state token.
     */
    private function connect_state_matches($token) {
        if (!is_string($token) || $token === '') {
            return false;
        }
        $state = get_user_option(self::USER_OPTION_CONNECT_STATE, get_current_user_id());
        return is_array($state) && !empty($state['token']) && !empty($state['expires'])
            && (int) $state['expires'] > time()
            && hash_equals((string) $state['token'], $token);
    }
    
    /**
     * Check if connected
     */
    public function is_connected() {
        $key = get_option(self::OPTION_CONNECTION_KEY);
        return !empty($key) && $this->is_valid_connection_key($key);
    }
    
    /**
     * Get connection key
     */
    public function get_connection_key() {
        return get_option(self::OPTION_CONNECTION_KEY);
    }
    
    /**
     * Detect active SEO plugin
     * @return array|null Array with 'name' and 'slug' keys, or null if none detected
     */
    public function detect_seo_plugin() {
        // Check for Yoast SEO
        if (defined('WPSEO_VERSION') || class_exists('WPSEO_Frontend')) {
            return array(
                'name' => 'Yoast SEO',
                'slug' => 'yoast',
                'version' => defined('WPSEO_VERSION') ? WPSEO_VERSION : 'unknown',
            );
        }
        
        // Check for Rank Math
        if (defined('RANK_MATH_VERSION') || class_exists('RankMath')) {
            return array(
                'name' => 'Rank Math',
                'slug' => 'rank_math',
                'version' => defined('RANK_MATH_VERSION') ? RANK_MATH_VERSION : 'unknown',
            );
        }
        
        // Check for All in One SEO
        if (defined('AIOSEO_VERSION') || class_exists('AIOSEO\Plugin\AIOSEO')) {
            return array(
                'name' => 'All in One SEO',
                'slug' => 'aioseo',
                'version' => defined('AIOSEO_VERSION') ? AIOSEO_VERSION : 'unknown',
            );
        }
        
        // Check for SEOPress
        if (defined('SEOPRESS_VERSION') || function_exists('seopress_init')) {
            return array(
                'name' => 'SEOPress',
                'slug' => 'seopress',
                'version' => defined('SEOPRESS_VERSION') ? SEOPRESS_VERSION : 'unknown',
            );
        }

        // Check for The SEO Framework
        if (defined('THE_SEO_FRAMEWORK_PRESENT') || defined('THE_SEO_FRAMEWORK_VERSION')) {
            return array(
                'name' => 'The SEO Framework',
                'slug' => 'tsf',
                'version' => defined('THE_SEO_FRAMEWORK_VERSION') ? THE_SEO_FRAMEWORK_VERSION : 'unknown',
            );
        }

        // Check for Squirrly SEO — unlike the plugins above, Squirrly stores its
        // per-post SEO as a serialized blob in its own {prefix}qss table rather
        // than in post meta, so save/get below handle it through Squirrly's models.
        if (defined('SQ_VERSION') || class_exists('SQ_Classes_ObjController')) {
            return array(
                'name' => 'Squirrly SEO',
                'slug' => 'squirrly',
                'version' => defined('SQ_VERSION') ? SQ_VERSION : 'unknown',
            );
        }

        return null;
    }
    
    /**
     * Save SEO meta for a post (core SEO title, description, focus keyphrase only).
     * Does not write Open Graph / Twitter-specific post meta: each plugin uses its own
     * fallbacks from the SEO fields when social titles/descriptions are left unset.
     *
     * @param int $post_id The post ID
     * @param string $meta_title The SEO title
     * @param string $meta_description The SEO description
     * @param string $focus_keyword Focus keyphrase / primary keyword
     * @return array Result with plugins that were updated
     */
    public function save_seo_meta($post_id, $meta_title = '', $meta_description = '', $focus_keyword = '') {
        $saved_for = array();
        
        // Sanitize inputs
        $meta_title = sanitize_text_field($meta_title);
        $meta_description = sanitize_textarea_field($meta_description);
        $focus_keyword = sanitize_text_field($focus_keyword);
        
        if (empty($meta_title) && empty($meta_description) && empty($focus_keyword)) {
            return $saved_for;
        }
        
        // Yoast SEO — _yoast_wpseo_title / _yoast_wpseo_metadesc only; OG/Twitter output follows Yoast defaults
        if (defined('WPSEO_VERSION') || class_exists('WPSEO_Frontend')) {
            if (!empty($meta_title)) {
                update_post_meta($post_id, '_yoast_wpseo_title', $meta_title);
            }
            if (!empty($meta_description)) {
                update_post_meta($post_id, '_yoast_wpseo_metadesc', $meta_description);
            }
            if (!empty($focus_keyword)) {
                update_post_meta($post_id, '_yoast_wpseo_focuskw', $focus_keyword);
            }
            $saved_for[] = 'yoast';
        }
        
        // Rank Math
        if (defined('RANK_MATH_VERSION') || class_exists('RankMath')) {
            if (!empty($meta_title)) {
                update_post_meta($post_id, 'rank_math_title', $meta_title);
                update_post_meta($post_id, '_rank_math_title', $meta_title);
            }
            if (!empty($meta_description)) {
                update_post_meta($post_id, 'rank_math_description', $meta_description);
                update_post_meta($post_id, '_rank_math_description', $meta_description);
            }
            if (!empty($focus_keyword)) {
                update_post_meta($post_id, 'rank_math_focus_keyword', $focus_keyword);
                update_post_meta($post_id, '_rank_math_focus_keyword', $focus_keyword); // Alternative key used in migrations
            }
            $saved_for[] = 'rank_math';
        }
        
        // All in One SEO — writes via AIOSEO's Post model so values land in wp_aioseo_posts,
        // which is the table AIOSEO actually reads. Writing _aioseo_* post meta alone is a no-op
        // in AIOSEO 4.x (AIOSEO only copies meta out for multilingual plugins, never reads it in).
        //
        // We use the load → mutate → save pattern (rather than Post::savePost($id, $data)) because
        // savePost() resets every field not present in $data — that would wipe existing values on a
        // partial update (e.g. updating only the title on a post that already has a description).
        // After saving we manually fire aioseo_insert_post (for caches/sitemaps) and update the
        // _aioseo_title / _aioseo_description post meta keys (for WPML/Polylang compatibility), which
        // are the side effects savePost() normally handles.
        if ((defined('AIOSEO_VERSION') || class_exists('AIOSEO\\Plugin\\AIOSEO'))
            && class_exists('\\AIOSEO\\Plugin\\Common\\Models\\Post')) {
            try {
                $aioseo_post = \AIOSEO\Plugin\Common\Models\Post::getPost($post_id);
                if ($aioseo_post) {
                    $changed = false;
                    if (!empty($meta_title)) {
                        $aioseo_post->title = $meta_title;
                        update_post_meta($post_id, '_aioseo_title', $meta_title);
                        $changed = true;
                    }
                    if (!empty($meta_description)) {
                        $aioseo_post->description = $meta_description;
                        update_post_meta($post_id, '_aioseo_description', $meta_description);
                        $changed = true;
                    }
                    if (!empty($focus_keyword)) {
                        $keyphrases = $aioseo_post->keyphrases ?? null;
                        if (is_string($keyphrases) && $keyphrases !== '') {
                            $keyphrases = json_decode($keyphrases);
                        }
                        if (!is_object($keyphrases)) {
                            $keyphrases = new \stdClass();
                        }
                        if (!isset($keyphrases->focus) || !is_object($keyphrases->focus)) {
                            $keyphrases->focus = new \stdClass();
                        }
                        $keyphrases->focus->keyphrase = $focus_keyword;
                        if (!isset($keyphrases->focus->score)) {
                            $keyphrases->focus->score = 0;
                        }
                        if (!isset($keyphrases->focus->analysis) || !is_object($keyphrases->focus->analysis)) {
                            $keyphrases->focus->analysis = new \stdClass();
                        }
                        if (!isset($keyphrases->additional) || !is_array($keyphrases->additional)) {
                            $keyphrases->additional = array();
                        }
                        $aioseo_post->keyphrases = $keyphrases;
                        $changed = true;
                    }
                    if ($changed) {
                        $aioseo_post->save();
                        // Notify cache invalidators, sitemap regenerators, etc. — same hook
                        // AIOSEO's own savePost() fires at the end of a save.
                        do_action('aioseo_insert_post', $post_id);
                        $saved_for[] = 'aioseo';
                    }
                }
            } catch (\Throwable $e) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    error_log('RightBlogger: AIOSEO save failed for post ' . $post_id . ': ' . $e->getMessage());
                }
            }
        }
        
        // SEOPress
        if (defined('SEOPRESS_VERSION') || function_exists('seopress_init')) {
            if (!empty($meta_title)) {
                update_post_meta($post_id, '_seopress_titles_title', $meta_title);
            }
            if (!empty($meta_description)) {
                update_post_meta($post_id, '_seopress_titles_desc', $meta_description);
            }
            if (!empty($focus_keyword)) {
                update_post_meta($post_id, '_seopress_analysis_target_kw', $focus_keyword);
            }
            $saved_for[] = 'seopress';
        }

        // The SEO Framework — _genesis_* keys are a legacy holdover from when TSF forked
        // from Genesis SEO; they remain the canonical storage in current TSF versions.
        // TSF intentionally has no focus-keyword field, so we skip it.
        if (defined('THE_SEO_FRAMEWORK_PRESENT') || defined('THE_SEO_FRAMEWORK_VERSION')) {
            if (!empty($meta_title)) {
                update_post_meta($post_id, '_genesis_title', $meta_title);
            }
            if (!empty($meta_description)) {
                update_post_meta($post_id, '_genesis_description', $meta_description);
            }
            $saved_for[] = 'tsf';
        }

        // Squirrly SEO — stores every SEO field as one serialized blob in its own
        // {prefix}qss table (keyed by url_hash = md5(post_type . ID)), never in post
        // meta, so update_post_meta() is a no-op here. We mirror Squirrly's own
        // saveSEO() flow: load the existing snippet via getSqSeo() (load → mutate →
        // save, like AIOSEO above) so we don't clobber any Open Graph / Twitter /
        // canonical data already on the snippet, set only the core fields, then
        // persist through saveSqSEO(). Squirrly has no separate focus-keyword field —
        // it maps the focus keyphrase onto its single "keywords" field.
        if (class_exists('SQ_Classes_ObjController')) {
            try {
                $sq_hash = md5(get_post_type($post_id) . $post_id);
                $qss = \SQ_Classes_ObjController::getClass('SQ_Models_Qss');
                $sq = $qss->getSqSeo($sq_hash);
                if (is_object($sq)) {
                    $changed = false;
                    if (!empty($meta_title)) {
                        $sq->title = $meta_title;
                        $changed = true;
                    }
                    if (!empty($meta_description)) {
                        $sq->description = $meta_description;
                        $changed = true;
                    }
                    if (!empty($focus_keyword)) {
                        $sq->keywords = $focus_keyword;
                        $changed = true;
                    }
                    if ($changed) {
                        $qss->saveSqSEO(
                            (string) get_permalink($post_id),
                            $sq_hash,
                            maybe_serialize(array(
                                'ID'        => (int) $post_id,
                                'post_type' => get_post_type($post_id),
                                'term_id'   => 0,
                                'taxonomy'  => '',
                            )),
                            maybe_serialize($sq->toArray()),
                            gmdate('Y-m-d H:i:s')
                        );
                        // Same hook Squirrly fires after its own snippet save, so
                        // Squirrly (and any add-ons) can clear caches / refresh output.
                        do_action('sq_save_seo_after');
                        $saved_for[] = 'squirrly';
                    }
                }
            } catch (\Throwable $e) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    error_log('RightBlogger: Squirrly SEO save failed for post ' . $post_id . ': ' . $e->getMessage());
                }
            }
        }

        return $saved_for;
    }

    /**
     * Read SEO meta for a post from whichever SEO plugin is active.
     * Mirrors save_seo_meta() so the Site Agent can round-trip the values
     * without caring which plugin is installed.
     *
     * @param int $post_id The post ID
     * @return array { plugin, title, description, focus_keyword } — fields omitted when empty
     */
    public function get_seo_meta($post_id) {
        $plugin = $this->detect_seo_plugin();
        if ($plugin === null) {
            return array();
        }

        $result = array(
            'plugin' => $plugin['slug'],
            'title' => '',
            'description' => '',
            'focus_keyword' => '',
        );

        switch ($plugin['slug']) {
            case 'yoast':
                $result['title']         = (string) get_post_meta($post_id, '_yoast_wpseo_title', true);
                $result['description']   = (string) get_post_meta($post_id, '_yoast_wpseo_metadesc', true);
                $result['focus_keyword'] = (string) get_post_meta($post_id, '_yoast_wpseo_focuskw', true);
                break;

            case 'rank_math':
                $result['title']         = (string) (get_post_meta($post_id, 'rank_math_title', true)
                    ?: get_post_meta($post_id, '_rank_math_title', true));
                $result['description']   = (string) (get_post_meta($post_id, 'rank_math_description', true)
                    ?: get_post_meta($post_id, '_rank_math_description', true));
                $result['focus_keyword'] = (string) (get_post_meta($post_id, 'rank_math_focus_keyword', true)
                    ?: get_post_meta($post_id, '_rank_math_focus_keyword', true));
                break;

            case 'aioseo':
                // Read from AIOSEO's Post model (wp_aioseo_posts) — post meta is not the source of truth.
                if (class_exists('\\AIOSEO\\Plugin\\Common\\Models\\Post')) {
                    try {
                        $aioseo_post = \AIOSEO\Plugin\Common\Models\Post::getPost($post_id);
                        if ($aioseo_post) {
                            $result['title']       = (string) ($aioseo_post->title ?? '');
                            $result['description'] = (string) ($aioseo_post->description ?? '');
                            $keyphrases = $aioseo_post->keyphrases ?? null;
                            if (is_string($keyphrases) && $keyphrases !== '') {
                                $keyphrases = json_decode($keyphrases);
                            }
                            if (is_object($keyphrases) && isset($keyphrases->focus) && is_object($keyphrases->focus) && isset($keyphrases->focus->keyphrase)) {
                                $result['focus_keyword'] = (string) $keyphrases->focus->keyphrase;
                            }
                        }
                    } catch (\Throwable $e) {
                        // Leave fields empty on error
                    }
                }
                break;

            case 'seopress':
                $result['title']         = (string) get_post_meta($post_id, '_seopress_titles_title', true);
                $result['description']   = (string) get_post_meta($post_id, '_seopress_titles_desc', true);
                $result['focus_keyword'] = (string) get_post_meta($post_id, '_seopress_analysis_target_kw', true);
                break;

            case 'tsf':
                $result['title']         = (string) get_post_meta($post_id, '_genesis_title', true);
                $result['description']   = (string) get_post_meta($post_id, '_genesis_description', true);
                // TSF does not store a focus keyword.
                break;

            case 'squirrly':
                // Squirrly keeps SEO in its {prefix}qss table, not post meta — read
                // the snippet back through its own model. Direct property access
                // (not ?? '') goes through Squirrly's magic getter; cast handles nulls.
                if (class_exists('SQ_Classes_ObjController')) {
                    try {
                        $sq_hash = md5(get_post_type($post_id) . $post_id);
                        $sq = \SQ_Classes_ObjController::getClass('SQ_Models_Qss')->getSqSeo($sq_hash);
                        if (is_object($sq)) {
                            $result['title']         = (string) $sq->title;
                            $result['description']   = (string) $sq->description;
                            $result['focus_keyword'] = (string) $sq->keywords;
                        }
                    } catch (\Throwable $e) {
                        // Leave fields empty on error
                    }
                }
                break;
        }

        return $result;
    }

    /**
     * Detect whether a page builder owns this post's front-end render.
     *
     * Builders like Beaver Builder store the real layout in post meta and only
     * keep a synced text copy in post_content — so a post_content update
     * "succeeds" but never appears on the live page (and the builder's next
     * save wipes it). The Site Agent uses this flag to refuse body edits on
     * such posts instead of reporting a false success.
     *
     * Both conditions must hold: the builder's plugin/theme is active AND its
     * per-post meta says the builder is enabled for THIS post. Sites that
     * migrated away from a builder (meta left behind, plugin deactivated)
     * render post_content normally and correctly return null here.
     *
     * @param int $post_id The post ID
     * @return string|null Builder slug ('beaver-builder' | 'elementor' |
     *                     'divi' | 'bricks' | 'oxygen' | 'thrive') or null
     *                     when the standard editor renders post_content.
     */
    public function detect_page_builder($post_id) {
        // Beaver Builder — layout lives in _fl_builder_data; post_content is a dump.
        if ((defined('FL_BUILDER_VERSION') || class_exists('FLBuilderModel'))
            && get_post_meta($post_id, '_fl_builder_enabled', true)) {
            return 'beaver-builder';
        }

        // Elementor — layout lives in _elementor_data JSON.
        if (defined('ELEMENTOR_VERSION')
            && get_post_meta($post_id, '_elementor_edit_mode', true) === 'builder') {
            $data = get_post_meta($post_id, '_elementor_data', true);
            if (!empty($data) && $data !== '[]') {
                return 'elementor';
            }
        }

        // Divi (theme or Divi Builder plugin) — post_content holds et_pb
        // shortcodes; naive text splices risk corrupting the layout.
        if ((defined('ET_BUILDER_VERSION') || function_exists('et_pb_is_pagebuilder_used'))
            && get_post_meta($post_id, '_et_pb_use_builder', true) === 'on') {
            return 'divi';
        }

        // Bricks (theme) — layout lives in _bricks_page_content_2.
        if (defined('BRICKS_VERSION')) {
            $bricks = get_post_meta($post_id, '_bricks_page_content_2', true);
            if (!empty($bricks)) {
                return 'bricks';
            }
        }

        // Oxygen — layout lives in ct_builder_shortcodes.
        if (defined('CT_VERSION')
            && get_post_meta($post_id, 'ct_builder_shortcodes', true)) {
            return 'oxygen';
        }

        // Thrive Architect — layout lives in tve_updated_post; post_content is
        // ignored once tcb2_ready is set. Writes there only land via
        // POST /wp-json/tcb/v1/posts/{id}/content, never via wp/v2 meta.
        // ponytail: Thrive's version constant isn't publicly documented, so we
        // OR three activation signals rather than bet on one name — a wrong
        // guess here would be a false negative, i.e. a silent no-op edit.
        if ((defined('TVE_VERSION') || function_exists('tve_get_post_meta') || class_exists('TCB_Post'))
            && get_post_meta($post_id, 'tcb2_ready', true)
            && get_post_meta($post_id, 'tve_updated_post', true)) {
            return 'thrive';
        }

        return null;
    }

    /**
     * Resolve white-label branding for this connection, with stale-while-
     * revalidate semantics backed by a persistent option (not a transient).
     *
     * Why an option: the sidebar label and page title are set on the very early
     * admin_menu hook and must be available on every admin page without a
     * network call. A transient that expires would make those surfaces flicker
     * back to "RightBlogger" between refreshes (the bug this replaces). The
     * option holds the last-known branding indefinitely; an embedded
     * _checked_at drives an hourly refresh.
     *
     * Resilience / backwards-compat: a failed refresh keeps the last-known
     * value (so branding never flickers to RightBlogger on a blip) and
     * throttles the retry to a few minutes. A connection that has never
     * successfully fetched falls back to stock defaults (white_label = false),
     * so non-white-label sites are unaffected and nothing breaks if the API is
     * unreachable.
     *
     * @return array{white_label:bool,org_name:string,logo_url:string,support_email:string,support_url:string,hide_dashboard_links:bool,hide_disconnect:bool}
     */
    private function get_branding() {
        $defaults = array(
            'white_label'          => false,
            'org_name'             => '',
            'logo_url'             => '',
            'support_email'        => '',
            'support_url'          => '',
            'hide_dashboard_links' => false,
            'hide_disconnect'      => false,
        );

        if (!$this->is_connected()) {
            return $defaults;
        }

        $stored     = get_option(self::OPTION_BRANDING);
        $has_stored = is_array($stored) && array_key_exists('white_label', $stored);
        $checked_at = ($has_stored && isset($stored['_checked_at'])) ? (int) $stored['_checked_at'] : 0;

        // Serve the stored branding while it's still fresh.
        if ($has_stored && (time() - $checked_at) < HOUR_IN_SECONDS) {
            return array_merge($defaults, $stored);
        }

        $response = wp_remote_get(
            RIGHTBLOGGER_API_URL . '/api/wordpress-plugin/branding',
            array(
                'timeout' => 10,
                'headers' => array(
                    'X-Connection-Key' => $this->get_connection_key(),
                    'Accept'           => 'application/json',
                ),
            )
        );

        $body = (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200)
            ? json_decode(wp_remote_retrieve_body($response), true)
            : null;

        if (is_array($body)) {
            $b = (isset($body['branding']) && is_array($body['branding'])) ? $body['branding'] : array();
            $result = array(
                'white_label'          => !empty($body['white_label']),
                'org_name'             => isset($b['org_name']) ? sanitize_text_field((string) $b['org_name']) : '',
                'logo_url'             => isset($b['logo_url']) ? esc_url_raw((string) $b['logo_url']) : '',
                'support_email'        => isset($b['support_email']) ? sanitize_email((string) $b['support_email']) : '',
                'support_url'          => isset($b['support_url']) ? esc_url_raw((string) $b['support_url']) : '',
                'hide_dashboard_links' => !empty($b['hide_dashboard_links']),
                'hide_disconnect'      => !empty($b['hide_disconnect']),
                '_checked_at'          => time(),
            );
            update_option(self::OPTION_BRANDING, $result, false);
            return array_merge($defaults, $result);
        }

        // Refresh failed. Keep the last-known branding so it never flickers back
        // to RightBlogger, but bump the check time so we retry in ~5 minutes
        // rather than on every page load.
        if ($has_stored) {
            $stored['_checked_at'] = time() - (HOUR_IN_SECONDS - (5 * MINUTE_IN_SECONDS));
            update_option(self::OPTION_BRANDING, $stored, false);
            return array_merge($defaults, $stored);
        }

        return $defaults;
    }

    /**
     * Render settings page
     */
    public function render_settings_page() {
        // Check permissions
        if (!current_user_can('manage_options')) {
            return;
        }
        
        $is_connected = $this->is_connected();
        $project_id = get_option(self::OPTION_PROJECT_ID);
        $project_name = get_option(self::OPTION_PROJECT_NAME);
        $connected_at = get_option(self::OPTION_CONNECTED_AT);

        // A locally-stored key can still be dead server-side (e.g. the project
        // was deleted in RightBlogger). Confirm before showing the green box so
        // we don't claim "Connected" for a project that no longer exists.
        $is_stale = $is_connected && $this->connection_status() === 'invalid';

        // White-label branding. All values fall back to the stock RightBlogger
        // experience when the account isn't white-label (or the API is down),
        // so non-white-label sites render exactly as before.
        $brand                = $this->get_branding();
        // White-label only kicks in with a real org name; otherwise the page is
        // stock RightBlogger. Keeps the brand binary — the agency's name or
        // RightBlogger, never a generic placeholder.
        $is_white_label       = !empty($brand['white_label']) && trim((string) $brand['org_name']) !== '';
        $brand_name           = $is_white_label ? trim((string) $brand['org_name']) : 'RightBlogger';
        $brand_logo           = $is_white_label
            ? trim((string) $brand['logo_url'])
            : RIGHTBLOGGER_PLUGIN_URL . 'assets/images/rightblogger-logo.svg';
        // Hides only ever take effect for a white-label account.
        $hide_dashboard_links = $is_white_label && !empty($brand['hide_dashboard_links']);
        $hide_disconnect      = $is_white_label && !empty($brand['hide_disconnect']);
        $connected_heading    = $brand_name !== ''
            /* translators: %s: Brand name, RightBlogger or the connected agency's name. */
            ? sprintf(__('Connected to %s', 'rightblogger'), $brand_name)
            : __('Connected', 'rightblogger');

        // Build connect URL. RightBlogger appends the connection params to
        // return_url and keeps its existing query, so the nonce and state token
        // come back with them and handle_callback() can tell this admin started
        // the flow.
        $return_url = add_query_arg(
            array(
                '_wpnonce' => wp_create_nonce('rightblogger_callback'),
                'rb_state' => $this->connect_state_token(),
            ),
            admin_url('options-general.php?page=rightblogger')
        );
        $connect_url = add_query_arg(
            array(
                'site_url' => urlencode(home_url()),
                'return_url' => urlencode($return_url),
                'site_name' => urlencode(get_bloginfo('name')),
            ),
            RIGHTBLOGGER_API_URL . '/api/wordpress-plugin/auth-url'
        );
        
        // Disconnect URL
        $disconnect_url = wp_nonce_url(
            add_query_arg(
                array(
                    'page' => 'rightblogger',
                    'action' => 'disconnect',
                ),
                admin_url('options-general.php')
            ),
            'rightblogger_disconnect'
        );
        
        ?>
        <div class="wrap rightblogger-settings">
            <h1><?php echo esc_html(get_admin_page_title()); ?></h1>
            
            <?php // WordPress prints its own "Settings saved." on Settings pages; a second one here showed it twice. ?>
            <?php settings_errors('rightblogger_messages'); ?>

            <div class="rightblogger-card">
                <div class="rightblogger-header">
                    <?php if ($brand_logo) : ?>
                        <img src="<?php echo esc_url($brand_logo); ?>" alt="<?php echo esc_attr($brand_name !== '' ? $brand_name : __('Logo', 'rightblogger')); ?>" class="rightblogger-logo">
                    <?php endif; ?>
                    <h2><?php echo $is_stale
                        ? esc_html__('Connection inactive', 'rightblogger')
                        : ($is_connected
                            ? esc_html($connected_heading)
                            : esc_html__('Connect to RightBlogger', 'rightblogger')); ?></h2>
                </div>
                
                <div class="rightblogger-content">
                    <?php if ($is_connected && !$is_stale) : ?>
                        <div class="rightblogger-status rightblogger-status-connected">
                            <span class="dashicons dashicons-yes-alt"></span>
                            <div class="rightblogger-status-info">
                                <strong><?php esc_html_e('Connected', 'rightblogger'); ?></strong>
                                <?php if ($project_name) : ?>
                                    <span class="rightblogger-project-name">
                                        <?php
                                        /* translators: %s: RightBlogger project name. */
                                        printf(esc_html__('Project: %s', 'rightblogger'), esc_html($project_name));
                                        ?>
                                    </span>
                                <?php endif; ?>
                                <?php if ($connected_at) : ?>
                                    <span class="rightbloggered-at">
                                        <?php
                                        /* translators: %s: Date the site was connected. */
                                        printf(esc_html__('Connected: %s', 'rightblogger'), esc_html(date_i18n(get_option('date_format'), strtotime($connected_at))));
                                        ?>
                                    </span>
                                <?php endif; ?>
                                <span class="rightblogger-plugin-version">
                                    <?php
                                    /* translators: %s: Plugin version number. */
                                    printf(esc_html__('Plugin v%s', 'rightblogger'), esc_html(RIGHTBLOGGER_VERSION));
                                    ?>
                                </span>
                            </div>
                        </div>
                        
                        <p class="description">
                            <?php
                            if ($brand_name !== '') {
                                printf(
                                    /* translators: %s: Brand name, RightBlogger or the connected agency's name. */
                                    esc_html__('Your WordPress site is connected to %1$s. You can now publish content directly from the %1$s dashboard.', 'rightblogger'),
                                    esc_html($brand_name)
                                );
                            } else {
                                esc_html_e('Your WordPress site is connected. You can now publish content directly from your dashboard.', 'rightblogger');
                            }
                            ?>
                        </p>
                        
                        <?php 
                        // Show detected SEO plugin
                        $seo_plugin = $this->detect_seo_plugin();
                        ?>
                        <div class="rightblogger-seo-status">
                            <h4><?php esc_html_e('SEO Plugin Detection', 'rightblogger'); ?></h4>
                            <?php if ($seo_plugin) : ?>
                                <div class="rightblogger-seo-detected">
                                    <span class="dashicons dashicons-yes-alt" style="color: #00a32a;"></span>
                                    <span>
                                        <?php printf(
                                            /* translators: 1: SEO plugin name, 2: its version */
                                            esc_html__('%1$s detected (v%2$s)', 'rightblogger'),
                                            esc_html($seo_plugin['name']),
                                            esc_html($seo_plugin['version'])
                                        ); ?>
                                    </span>
                                </div>
                                <p class="description" style="margin-top: 8px;">
                                    <?php
                                    $seo_tool = $brand_name !== '' ? $brand_name : __('This plugin', 'rightblogger');
                                    printf(
                                        /* translators: %s: Brand name, or "This plugin". */
                                        esc_html__('%s can automatically set SEO titles and meta descriptions when publishing posts.', 'rightblogger'),
                                        esc_html($seo_tool)
                                    );
                                    ?>
                                </p>
                            <?php else : ?>
                                <div class="rightblogger-seo-not-detected">
                                    <span class="dashicons dashicons-info" style="color: #72777c;"></span>
                                    <span><?php esc_html_e('No SEO plugin detected', 'rightblogger'); ?></span>
                                </div>
                                <p class="description" style="margin-top: 8px;">
                                    <?php
                                    $seo_tool = $brand_name !== '' ? $brand_name : __('this plugin', 'rightblogger');
                                    printf(
                                        /* translators: %s: Brand name, or "this plugin". */
                                        esc_html__('Install Yoast SEO, Rank Math, All in One SEO, SEOPress, The SEO Framework, or Squirrly SEO to enable automatic SEO meta when publishing from %s.', 'rightblogger'),
                                        esc_html($seo_tool)
                                    );
                                    ?>
                                </p>
                            <?php endif; ?>
                        </div>
                        
                        <?php if (!$hide_dashboard_links) : ?>
                        <div class="rightblogger-actions">
                            <a href="<?php echo esc_url(RIGHTBLOGGER_API_URL . '/tool/planner?projectId=' . intval($project_id)); ?>" class="button button-primary" target="_blank">
                                <?php esc_html_e('Content Planner', 'rightblogger'); ?>
                                <span class="dashicons dashicons-calendar-alt"></span>
                            </a>
                            <a href="<?php echo esc_url(RIGHTBLOGGER_API_URL . '/tool/content?projectId=' . intval($project_id)); ?>" class="button button-secondary" target="_blank">
                                <?php esc_html_e('Dashboard', 'rightblogger'); ?>
                                <span class="dashicons dashicons-external"></span>
                            </a>
                        </div>
                        <?php endif; ?>

                        <?php if (!$hide_disconnect) : ?>
                        <?php
                        $disconnect_confirm = $brand_name !== ''
                            /* translators: %s: Brand name, RightBlogger or the connected agency's name. */
                            ? sprintf(__('Are you sure you want to disconnect from %s?', 'rightblogger'), $brand_name)
                            : __('Are you sure you want to disconnect?', 'rightblogger');
                        $disconnect_label = $brand_name !== ''
                            /* translators: %s: Brand name, RightBlogger or the connected agency's name. */
                            ? sprintf(__('Disconnect from %s', 'rightblogger'), $brand_name)
                            : __('Disconnect', 'rightblogger');
                        ?>
                        <p class="rightblogger-disconnect-row">
                            <a href="<?php echo esc_url($disconnect_url); ?>" class="rightblogger-disconnect-link" onclick="return confirm('<?php echo esc_js($disconnect_confirm); ?>');">
                                <?php echo esc_html($disconnect_label); ?>
                            </a>
                        </p>
                        <?php endif; ?>

                    <?php elseif ($is_stale) : ?>
                        <div class="notice notice-warning inline" style="margin: 0 0 16px;">
                            <p>
                                <strong><?php esc_html_e('This connection is no longer active.', 'rightblogger'); ?></strong>
                                <?php
                                echo ' ' . ($project_name
                                    ? esc_html(sprintf(
                                        /* translators: 1: RightBlogger project name, 2: brand name, RightBlogger or the connected agency's name. */
                                        __('The project "%1$s" is no longer available in %2$s. It may have been deleted.', 'rightblogger'),
                                        $project_name,
                                        $brand_name
                                    ))
                                    : esc_html(sprintf(
                                        /* translators: %s: Brand name, RightBlogger or the connected agency's name. */
                                        __('This site is no longer linked to a %s project. It may have been deleted.', 'rightblogger'),
                                        $brand_name
                                    )));
                                ?>
                            </p>
                        </div>
                        <p class="rightblogger-description">
                            <?php esc_html_e('Reconnect to a project to keep publishing, or disconnect to remove this connection.', 'rightblogger'); ?>
                        </p>
                        <div class="rightblogger-actions">
                            <a href="<?php echo esc_url($connect_url); ?>" class="button button-primary">
                                <?php esc_html_e('Reconnect', 'rightblogger'); ?>
                                <span class="dashicons dashicons-update"></span>
                            </a>
                            <?php if (!$hide_disconnect) : ?>
                            <a href="<?php echo esc_url($disconnect_url); ?>" class="button button-secondary" onclick="return confirm('<?php echo esc_js(__('Are you sure you want to disconnect?', 'rightblogger')); ?>');">
                                <?php esc_html_e('Disconnect', 'rightblogger'); ?>
                            </a>
                            <?php endif; ?>
                        </div>

                    <?php else : ?>
                        <p class="rightblogger-description">
                            <?php esc_html_e('Connect your WordPress site to RightBlogger to publish AI-generated blog posts directly to your site.', 'rightblogger'); ?>
                        </p>
                        
                        <?php $seo_plugin = $this->detect_seo_plugin(); ?>
                        <div class="rightblogger-features">
                            <div class="rightblogger-feature">
                                <span class="dashicons dashicons-edit"></span>
                                <span><?php esc_html_e('Publish AI content directly', 'rightblogger'); ?></span>
                            </div>
                            <div class="rightblogger-feature">
                                <span class="dashicons dashicons-clock"></span>
                                <span><?php esc_html_e('Schedule posts', 'rightblogger'); ?></span>
                            </div>
                            <div class="rightblogger-feature">
                                <span class="dashicons dashicons-shield-alt"></span>
                                <span><?php esc_html_e('Secure connection', 'rightblogger'); ?></span>
                            </div>
                            <div class="rightblogger-feature rightblogger-feature-seo">
                                <span class="dashicons dashicons-search"></span>
                                <div class="rightblogger-feature-content">
                                    <span><?php esc_html_e('Generate meta title and description', 'rightblogger'); ?></span>
                                    <?php if ($seo_plugin) : ?>
                                        <span class="rightblogger-feature-subtitle">
                                            <span class="dashicons dashicons-yes-alt"></span>
                                            <?php echo esc_html($seo_plugin['name']); ?>
                                        </span>
                                    <?php else : ?>
                                        <span class="rightblogger-feature-subtitle rightblogger-feature-subtitle-inactive">
                                            <?php esc_html_e('No SEO plugin detected', 'rightblogger'); ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        
                        <div class="rightblogger-actions">
                            <a href="<?php echo esc_url($connect_url); ?>" class="button button-primary">
                                <?php esc_html_e('Connect to RightBlogger', 'rightblogger'); ?>
                                <span class="dashicons dashicons-arrow-right-alt"></span>
                            </a>
                        </div>
                        
                        <p class="rightblogger-note">
                            <?php esc_html_e("Don't have an account?", 'rightblogger'); ?>
                            <a href="<?php echo esc_url(RIGHTBLOGGER_API_URL . '/signup'); ?>" target="_blank">
                                <?php esc_html_e('Sign up for RightBlogger', 'rightblogger'); ?>
                            </a>
                        </p>
                    <?php endif; ?>
                </div>
            </div>
            
            <?php if ($is_connected && !$is_stale) : ?>
            <div class="rightblogger-card rightblogger-block-card">
                <div class="rightblogger-content">
                    <h3><?php esc_html_e('Features', 'rightblogger'); ?></h3>
                    <?php // One form for every option in the group: options.php resets any registered option a form leaves out. ?>
                    <form method="post" action="options.php" class="rightblogger-block-settings">
                        <?php settings_fields('rightblogger_settings'); ?>
                        <p class="description">
                            <?php esc_html_e('Controls whether the editor block for embedding interactive tools is available when editing posts and pages. Turning it off hides the block from the inserter. Tools already embedded in existing content keep working.', 'rightblogger'); ?>
                        </p>
                        <label class="rightblogger-toggle-row">
                            <input type="checkbox" name="<?php echo esc_attr(self::OPTION_BLOCK_ENABLED); ?>" value="1" <?php checked($this->is_studio_block_enabled()); ?> />
                            <?php esc_html_e('Enable the tool embed block in the editor', 'rightblogger'); ?>
                        </label>
                        <p class="description">
                            <?php esc_html_e('Shows Site Agent on your WordPress Dashboard: edits waiting for your review, with Approve and Dismiss, plus the changes it made this week. Only administrators see it.', 'rightblogger'); ?>
                        </p>
                        <label class="rightblogger-toggle-row">
                            <input type="checkbox" name="<?php echo esc_attr(self::OPTION_DASHBOARD_WIDGET); ?>" value="1" <?php checked($this->is_dashboard_widget_enabled()); ?> />
                            <?php esc_html_e('Show Site Agent on the Dashboard', 'rightblogger'); ?>
                        </label>
                        <?php submit_button(__('Save Settings', 'rightblogger'), 'secondary', 'submit', false); ?>
                    </form>
                </div>
            </div>
            <?php endif; ?>

            <?php if (!$is_white_label) : ?>
            <div class="rightblogger-card rightblogger-help">
                <h3><?php esc_html_e('Need Help?', 'rightblogger'); ?></h3>
                <ul>
                    <li>
                        <a href="<?php echo esc_url(RIGHTBLOGGER_API_URL . '/help/wordpress-integration'); ?>" target="_blank">
                            <span class="dashicons dashicons-book"></span>
                            <?php esc_html_e('Setup Guide', 'rightblogger'); ?>
                        </a>
                    </li>
                    <li>
                        <a href="<?php echo esc_url(RIGHTBLOGGER_API_URL . '/help'); ?>" target="_blank">
                            <span class="dashicons dashicons-sos"></span>
                            <?php esc_html_e('Help Center', 'rightblogger'); ?>
                        </a>
                    </li>
                    <li>
                        <a href="mailto:contact@rightblogger.com">
                            <span class="dashicons dashicons-email"></span>
                            <?php esc_html_e('Contact Support', 'rightblogger'); ?>
                        </a>
                    </li>
                </ul>
            </div>
            <?php elseif (!empty($brand['support_url']) || !empty($brand['support_email'])) : ?>
            <div class="rightblogger-card rightblogger-help">
                <h3><?php esc_html_e('Need Help?', 'rightblogger'); ?></h3>
                <ul>
                    <?php if (!empty($brand['support_url'])) : ?>
                    <li>
                        <a href="<?php echo esc_url($brand['support_url']); ?>" target="_blank" rel="noopener noreferrer">
                            <span class="dashicons dashicons-sos"></span>
                            <?php esc_html_e('Help &amp; Support', 'rightblogger'); ?>
                        </a>
                    </li>
                    <?php endif; ?>
                    <?php if (!empty($brand['support_email'])) : ?>
                    <li>
                        <a href="mailto:<?php echo esc_attr($brand['support_email']); ?>">
                            <span class="dashicons dashicons-email"></span>
                            <?php esc_html_e('Contact Support', 'rightblogger'); ?>
                        </a>
                    </li>
                    <?php endif; ?>
                </ul>
            </div>
            <?php endif; ?>
        </div>
        <?php
    }
    
    /**
     * Stop image-CDN plugins from rewriting our REST responses.
     *
     * Optimole (and CDNs built the same way) call ob_start() on rest_api_init
     * and run every REST response through their HTML replacer, turning each
     * <img> into its lazy-load form — placeholder src, real URL moved to
     * data-opt-src, plus a <noscript> copy. Their replacer explicitly handles
     * JSON-escaped content, so a REST body is not safe from it.
     *
     * Optimole already suppresses this for REST requests, but only when
     * is_user_logged_in() — that carve-out exists so the block editor receives
     * raw post_content. We authenticate with a connection key and no WP user,
     * so we fall outside it.
     *
     * The damage is not cosmetic. post-lookup hands the Site Agent the
     * rewritten markup instead of raw post_content; the agent edits that and
     * saves it back; and every content edit bakes one more lazy-load layer into
     * the post — one extra <img> per image, per edit — until core/image reports
     * "Block contains unexpected or invalid content".
     *
     * Note the inverted name: optml_should_replace_page returning true means
     * "do NOT replace" (see Optml_Manager::should_replace()).
     */
    private function prevent_rest_response_rewriting() {
        // Not sanitize_text_field(): it deletes percent-encoded octets, so an
        // encoded ?rest_route=%2Frightblogger%2Fv1 would stop matching.
        $uri = isset($_SERVER['REQUEST_URI'])
            ? (string) wp_unslash($_SERVER['REQUEST_URI']) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only searched with strpos(), never stored or output
            : '';

        // Matches both /wp-json/rightblogger/v1/... and ?rest_route=/rightblogger/v1/...
        if (strpos($uri, 'rightblogger/v1') === false) {
            return;
        }

        add_filter('optml_should_replace_page', '__return_true');
        add_filter('optml_should_ignore_image_tags', '__return_true');
    }

    /**
     * Register REST API routes
     */
    public function register_rest_routes() {
        $this->prevent_rest_response_rewriting();

        register_rest_route('rightblogger/v1', '/publish', array(
            'methods' => 'POST',
            'callback' => array($this, 'handle_publish'),
            'permission_callback' => array($this, 'verify_api_request'),
        ));

        register_rest_route('rightblogger/v1', '/status', array(
            'methods' => 'GET',
            'callback' => array($this, 'handle_status'),
            'permission_callback' => array($this, 'verify_api_request'),
        ));

        register_rest_route('rightblogger/v1', '/taxonomy', array(
            'methods' => 'GET',
            'callback' => array($this, 'handle_taxonomy'),
            'permission_callback' => array($this, 'verify_api_request'),
        ));

        // List users eligible to author posts. Used by the RightBlogger settings UI
        // so users can pick which WP user gets attributed as the post author.
        register_rest_route('rightblogger/v1', '/authors', array(
            'methods' => 'GET',
            'callback' => array($this, 'handle_authors'),
            'permission_callback' => array($this, 'verify_api_request'),
        ));

        register_rest_route('rightblogger/v1', '/post-types', array(
            'methods' => 'GET',
            'callback' => array($this, 'handle_post_types'),
            'permission_callback' => array($this, 'verify_api_request'),
        ));

        // Look up a post by URL, slug, or ID and return its full raw content plus SEO meta.
        // Used by the RightBlogger Site Agent to fetch the current state of a post
        // immediately before proposing or applying an edit.
        register_rest_route('rightblogger/v1', '/post-lookup', array(
            'methods' => 'GET',
            'callback' => array($this, 'handle_post_lookup'),
            'permission_callback' => array($this, 'verify_api_request'),
        ));

        // Surgically update an existing post. Accepts partial updates
        // (content / title / excerpt / SEO fields). Used by the Site Agent
        // to apply approved edits.
        register_rest_route('rightblogger/v1', '/posts/(?P<id>\d+)', array(
            'methods' => 'PUT',
            'callback' => array($this, 'handle_post_update'),
            'permission_callback' => array($this, 'verify_api_request'),
            'args' => array(
                'id' => array(
                    'validate_callback' => function ($param) {
                        return is_numeric($param) && (int) $param > 0;
                    },
                ),
            ),
        ));

        // Search posts by keyword + filters. Used by the Site Agent when it
        // needs live WordPress data (e.g. "recent posts in the SEO category")
        // that the scan snapshot can't answer, or when vector search isn't
        // the right tool for a query.
        register_rest_route('rightblogger/v1', '/search', array(
            'methods' => 'GET',
            'callback' => array($this, 'handle_search'),
            'permission_callback' => array($this, 'verify_api_request'),
        ));

        // List the connected account's Tool Studio tools for the block editor's
        // dropdown. Unlike the routes above (which RightBlogger calls INTO
        // WordPress with the connection key), this one is called BY the block
        // editor in wp-admin, so it's gated on the logged-in editor's
        // capability + REST nonce. The connection key never leaves the server:
        // the callback proxies to RightBlogger with it server-side.
        register_rest_route('rightblogger/v1', '/studio-tools', array(
            'methods' => 'GET',
            'callback' => array($this, 'handle_studio_tools_list'),
            'permission_callback' => function () {
                return current_user_can('edit_posts');
            },
        ));
    }
    
    /**
     * Handle taxonomy request - returns categories and tags
     */
    public function handle_taxonomy($request) {
        // Get all categories
        $categories = get_categories(array(
            'hide_empty' => false,
            'orderby' => 'name',
            'order' => 'ASC',
        ));
        
        $category_list = array();
        foreach ($categories as $category) {
            $category_list[] = array(
                'id' => $category->term_id,
                'name' => $category->name,
                'slug' => $category->slug,
                'count' => $category->count,
            );
        }
        
        // Get all tags
        $tags = get_tags(array(
            'hide_empty' => false,
            'orderby' => 'name',
            'order' => 'ASC',
        ));
        
        $tag_list = array();
        foreach ($tags as $tag) {
            $tag_list[] = array(
                'id' => $tag->term_id,
                'name' => $tag->name,
                'slug' => $tag->slug,
                'count' => $tag->count,
            );
        }
        
        return rest_ensure_response(array(
            'categories' => $category_list,
            'tags' => $tag_list,
        ));
    }

    /**
     * Return WP users eligible to author posts (anyone with edit_posts).
     */
    public function handle_authors($request) {
        $users = get_users(array(
            'capability' => 'edit_posts',
            'orderby'    => 'display_name',
            'order'      => 'ASC',
            'number'     => 200,
        ));

        $author_list = array();
        foreach ($users as $user) {
            $author_list[] = array(
                'id'           => (int) $user->ID,
                'display_name' => $user->display_name,
                'user_login'   => $user->user_login,
            );
        }

        return rest_ensure_response(array(
            'authors' => $author_list,
        ));
    }

    /**
     * Return the post types RightBlogger can publish into: public, user-facing
     * types (Posts, Pages, and public custom post types), minus WordPress's
     * reserved types. Populates the post type picker in the integration settings.
     */
    public function handle_post_types($request) {
        $reserved = $this->reserved_post_types();
        $types = get_post_types(array('public' => true), 'objects');

        $list = array();
        foreach ($types as $type) {
            if (in_array($type->name, $reserved, true)) {
                continue;
            }
            $label = (isset($type->labels->singular_name) && $type->labels->singular_name !== '')
                ? $type->labels->singular_name
                : $type->label;
            $list[] = array(
                'name'  => $type->name,
                'label' => $label,
            );
        }

        return rest_ensure_response(array(
            'post_types' => $list,
        ));
    }

    /**
     * Look up a post by URL, slug, or ID and return its current raw content.
     *
     * Used by the RightBlogger Site Agent to fetch the authoritative post
     * state right before proposing or applying an edit. Returns `content.raw`
     * (not rendered) so surgical search/replace edits match what's in the DB.
     *
     * Query params (one required): url | slug | id
     * Optional: post_type (default: 'post' — pass 'page' or a custom type if needed)
     */
    public function handle_post_lookup($request) {
        $url       = trim((string) $request->get_param('url'));
        $slug      = trim((string) $request->get_param('slug'));
        $id        = (int) $request->get_param('id');
        $post_type = sanitize_key($request->get_param('post_type') ?: 'post');

        $post_id = 0;

        if ($id > 0) {
            $post_id = $id;
        } elseif ($url !== '') {
            // WordPress provides url_to_postid() which handles both posts and pages.
            // It returns 0 if the URL doesn't resolve locally.
            $post_id = url_to_postid($url);

            // Fallback: try by path when url_to_postid can't match (CDN hosts,
            // domain-mapped multisites, etc.). Parse the path and look up by slug.
            if ($post_id === 0) {
                $parsed = wp_parse_url($url);
                if (!empty($parsed['path'])) {
                    $segments = array_values(array_filter(explode('/', trim($parsed['path'], '/'))));
                    $candidate_slug = !empty($segments) ? end($segments) : '';
                    if ($candidate_slug !== '') {
                        $found = get_page_by_path($candidate_slug, OBJECT, array($post_type, 'post', 'page'));
                        if ($found) {
                            $post_id = (int) $found->ID;
                        }
                    }
                }
            }
        } elseif ($slug !== '') {
            $found = get_page_by_path($slug, OBJECT, array($post_type, 'post', 'page'));
            if ($found) {
                $post_id = (int) $found->ID;
            }
        } else {
            return new WP_Error(
                'missing_lookup_key',
                __('Provide one of: url, slug, id', 'rightblogger'),
                array('status' => 400)
            );
        }

        if ($post_id === 0) {
            return new WP_Error(
                'post_not_found',
                __('No post found for the provided lookup', 'rightblogger'),
                array('status' => 404)
            );
        }

        $post = get_post($post_id);
        if (!$post) {
            return new WP_Error(
                'post_not_found',
                __('Post not found', 'rightblogger'),
                array('status' => 404)
            );
        }

        // Only expose posts the Site Agent is allowed to edit. Private / trashed
        // posts are not returned — the agent should never suggest edits on them.
        if (in_array($post->post_status, array('trash', 'auto-draft', 'inherit'), true)) {
            return new WP_Error(
                'post_not_accessible',
                __('Post is not in a state the agent can read', 'rightblogger'),
                array('status' => 404)
            );
        }

        // Gather taxonomy terms (IDs + names for convenience)
        $categories = array();
        foreach (wp_get_post_categories($post->ID, array('fields' => 'all')) as $cat) {
            $categories[] = array(
                'id'   => (int) $cat->term_id,
                'name' => $cat->name,
                'slug' => $cat->slug,
            );
        }

        $tags = array();
        foreach (wp_get_post_tags($post->ID) as $tag) {
            $tags[] = array(
                'id'   => (int) $tag->term_id,
                'name' => $tag->name,
                'slug' => $tag->slug,
            );
        }

        return rest_ensure_response(array(
            'id'            => (int) $post->ID,
            'post_type'     => $post->post_type,
            'status'        => $post->post_status,
            'title'         => $post->post_title,
            'slug'          => $post->post_name,
            'link'          => get_permalink($post->ID),
            // Raw content as stored in the DB. This is what the agent edits against.
            'content'       => $post->post_content,
            'excerpt'       => $post->post_excerpt,
            // mysql2date() labels these GMT digits with the SITE offset, so the
            // offset is wrong. The app reads the digits as UTC (pluginGmtToUtc in
            // src/lib/agent/wp-plugin-client.ts), so any fix here must keep GMT
            // digits, e.g. get_post_modified_time('c', true, $post).
            'modified'      => mysql2date('c', $post->post_modified_gmt, false),
            'modified_local'=> mysql2date('c', $post->post_modified, false),
            'date'          => mysql2date('c', $post->post_date_gmt, false),
            'categories'    => $categories,
            'tags'          => $tags,
            'word_count'    => str_word_count(wp_strip_all_tags($post->post_content)),
            'seo'           => $this->get_seo_meta($post->ID),
            // Slug of the page builder that owns the front-end render (null =
            // post_content renders). The agent refuses body edits when set.
            'page_builder'  => $this->detect_page_builder($post->ID),
            'managed_by_rightblogger' => (bool) get_post_meta($post->ID, '_rightblogger_managed', true),
            'featured_image' => get_the_post_thumbnail_url($post->ID, 'full') ?: null,
        ));
    }

    /**
     * Surgically update an existing post. All fields are optional; only the
     * fields supplied in the request body are modified. The response returns
     * the post's new `modified` timestamp so RightBlogger can detect staleness
     * on subsequent operations.
     *
     * Accepted JSON body fields:
     *   - content          (post_content, HTML with optional Gutenberg blocks)
     *   - title            (post_title)
     *   - excerpt          (post_excerpt)
     *   - slug             (post_name)
     *   - status           (publish | draft | pending | private)
     *   - meta_title       (SEO title)
     *   - meta_description (SEO description)
     *   - focus_keyword    (SEO focus keyphrase)
     *   - categories       (array of term IDs, replaces current set when provided)
     *   - tags             (array of term IDs, replaces current set when provided)
     *   - featured_image_url (RightBlogger-hosted image, set as the featured image)
     *   - featured_image_alt (alt text for that image)
     *
     * URL param: id (required, the post ID to update)
     */
    public function handle_post_update($request) {
        $post_id = (int) $request->get_param('id');

        $post = get_post($post_id);
        if (!$post) {
            return new WP_Error(
                'post_not_found',
                __('Post not found', 'rightblogger'),
                array('status' => 404)
            );
        }

        if (in_array($post->post_status, array('trash', 'auto-draft', 'inherit'), true)) {
            return new WP_Error(
                'post_not_editable',
                __('Post is not in an editable state', 'rightblogger'),
                array('status' => 400)
            );
        }

        $params = $request->get_json_params();
        if (!is_array($params)) {
            $params = array();
        }

        // Require at least one meaningful field so a bare PUT can't clobber the
        // modified timestamp accidentally.
        $touchable_keys = array(
            'content', 'title', 'excerpt', 'slug', 'status',
            'meta_title', 'meta_description', 'focus_keyword',
            'categories', 'tags', 'featured_image_url',
        );
        $has_change = false;
        foreach ($touchable_keys as $key) {
            if (array_key_exists($key, $params)) {
                $has_change = true;
                break;
            }
        }
        if (!$has_change) {
            return new WP_Error(
                'no_fields',
                __('Request body must include at least one updatable field', 'rightblogger'),
                array('status' => 400)
            );
        }

        // Featured image first: it is the step most likely to fail (download,
        // allowed hosts), and failing before any other write leaves the post untouched.
        $featured_image_id = null;
        if (array_key_exists('featured_image_url', $params)) {
            $featured_image_id = $this->set_featured_image_from_url(
                $post_id,
                (string) $params['featured_image_url'],
                isset($params['featured_image_alt']) ? (string) $params['featured_image_alt'] : ''
            );
            if (!$featured_image_id) {
                return new WP_Error(
                    'featured_image_failed',
                    __('Could not set the featured image. It must be a RightBlogger-hosted image that can be downloaded.', 'rightblogger'),
                    array('status' => 400)
                );
            }
        }

        $post_data = array('ID' => $post_id);

        if (array_key_exists('title', $params)) {
            $post_data['post_title'] = sanitize_text_field((string) $params['title']);
        }

        if (array_key_exists('content', $params)) {
            // Preserve wp:html blocks the same way handle_publish does. Passing
            // the stored body limits the kses pass to the passage that actually
            // changed — the rest is the site's own content and re-sanitizing it
            // only deletes markup WordPress already accepted.
            $post_data['post_content'] = $this->strip_block_delimiters_if_unrendered(
                $this->sanitize_post_content_preserving_html_blocks(
                    (string) $params['content'],
                    (string) $post->post_content,
                    $this->author_can_post_raw_html($post->post_author)
                )
            );
        }

        if (array_key_exists('excerpt', $params)) {
            $post_data['post_excerpt'] = sanitize_textarea_field((string) $params['excerpt']);
        }

        if (array_key_exists('slug', $params) && $params['slug'] !== '') {
            $post_data['post_name'] = $this->unique_post_slug(
                $params['slug'],
                $post_id,
                $post->post_type,
                $post->post_parent
            );
        }

        if (array_key_exists('status', $params) && $params['status'] !== '') {
            $post_data['post_status'] = $this->sanitize_post_status((string) $params['status']);
        }

        // Run the update under the same kses-lifted scope used by handle_publish
        // so wp:html blocks (script / iframe / widget embeds) survive.
        $result = $this->update_post_with_unfiltered_html($post_data);

        if (is_wp_error($result)) {
            return new WP_Error(
                'update_failed',
                $result->get_error_message(),
                array('status' => 500)
            );
        }

        // Taxonomy updates (only when explicitly supplied — omitting the key
        // means "leave existing terms alone").
        if (array_key_exists('categories', $params) && is_array($params['categories'])) {
            wp_set_post_categories($post_id, array_map('intval', $params['categories']));
        }

        if (array_key_exists('tags', $params) && is_array($params['tags'])) {
            wp_set_post_tags($post_id, array_map('intval', $params['tags']));
        }

        // Sideload any new RightBlogger CDN images introduced by this edit so
        // they end up in the WP Media Library (and the post stops depending on
        // the external URL). Mirrors the publish path; only run when content
        // was actually touched to avoid rescanning on metadata-only updates.
        if (array_key_exists('content', $params)) {
            $this->sideload_inline_images($post_id);
        }

        // SEO meta updates (core fields only — matches save_seo_meta semantics)
        $seo_saved_for = array();
        if (array_key_exists('meta_title', $params)
            || array_key_exists('meta_description', $params)
            || array_key_exists('focus_keyword', $params)) {
            $seo_saved_for = $this->save_seo_meta(
                $post_id,
                isset($params['meta_title']) ? (string) $params['meta_title'] : '',
                isset($params['meta_description']) ? (string) $params['meta_description'] : '',
                isset($params['focus_keyword']) ? (string) $params['focus_keyword'] : ''
            );
        }

        // Refetch to return the authoritative post-update state
        $post = get_post($post_id);

        $response = array(
            'success'            => true,
            'post_id'            => (int) $post_id,
            'post_url'           => get_permalink($post_id),
            'status'             => $post->post_status,
            'modified'           => mysql2date('c', $post->post_modified_gmt, false),
            'post_content_saved' => $post->post_content,
            'page_builder'       => $this->detect_page_builder($post_id),
        );

        if ($featured_image_id) {
            $response['featured_image_id'] = (int) $featured_image_id;
        }

        if (!empty($seo_saved_for)) {
            $response['seo'] = array(
                'saved_for'        => $seo_saved_for,
                'meta_title'       => array_key_exists('meta_title', $params),
                'meta_description' => array_key_exists('meta_description', $params),
                'focus_keyword'    => array_key_exists('focus_keyword', $params),
            );
        }

        return rest_ensure_response($response);
    }

    /**
     * Search posts by keyword and/or structured filters.
     *
     * The Site Agent uses this for two cases the scan's vector search can't
     * handle well:
     *   1. Live data for posts created/updated since the last scan
     *   2. Structured filtering (category, tag, date range, post type)
     *
     * Only published items are returned. Drafts, private posts, and trashed
     * content are excluded server-side so the agent never considers them
     * as link targets.
     *
     * Query params:
     *   - q               (string, optional) — keyword search
     *   - post_type       (string, default 'post') — 'post' | 'page' | custom slug
     *   - category        (int|string)  — term ID or slug
     *   - tag             (int|string)  — term ID or slug
     *   - after           (ISO date)    — published on/after
     *   - before          (ISO date)    — published on/before
     *   - modified_after  (ISO date)    — modified on/after
     *   - modified_before (ISO date)    — modified on/before
     *   - exclude_ids     (csv of ints) — post IDs to omit
     *   - orderby         ('relevance' | 'date' | 'modified') — default relevance when q is set, else date
     *   - order           ('asc' | 'desc', default 'desc')
     *   - limit           (int, 1..20, default 10)
     */
    public function handle_search($request) {
        // Bound limit hard. Exposed as a query param for convenience but
        // never allowed above 20 to keep responses small.
        $limit = (int) ($request->get_param('limit') ?: 10);
        if ($limit < 1)  { $limit = 1; }
        if ($limit > 20) { $limit = 20; }

        $post_type = sanitize_key($request->get_param('post_type') ?: 'post');

        // Default to 'post'. We don't auto-include 'page' because the agent
        // has a different link-target policy for pages vs posts — the caller
        // can opt in explicitly.
        $query_args = array(
            'post_type'           => $post_type,
            'post_status'         => 'publish',
            'posts_per_page'      => $limit,
            'no_found_rows'       => true,
            'ignore_sticky_posts' => true,
            'suppress_filters'    => false,
        );

        $q = trim((string) $request->get_param('q'));
        if ($q !== '') {
            $query_args['s'] = $q;
        }

        $orderby = sanitize_key((string) $request->get_param('orderby'));
        if ($orderby === '') {
            $orderby = $q !== '' ? 'relevance' : 'date';
        }
        if (!in_array($orderby, array('relevance', 'date', 'modified'), true)) {
            $orderby = 'date';
        }
        $query_args['orderby'] = $orderby;

        $order = strtoupper((string) $request->get_param('order'));
        $query_args['order'] = ($order === 'ASC') ? 'ASC' : 'DESC';

        // Taxonomy filters: accept int ID or slug for each
        $category = $request->get_param('category');
        if ($category !== null && $category !== '') {
            if (is_numeric($category)) {
                $query_args['cat'] = (int) $category;
            } else {
                $query_args['category_name'] = sanitize_title((string) $category);
            }
        }

        $tag = $request->get_param('tag');
        if ($tag !== null && $tag !== '') {
            if (is_numeric($tag)) {
                $query_args['tag_id'] = (int) $tag;
            } else {
                $query_args['tag'] = sanitize_title((string) $tag);
            }
        }

        // Publish-date filters
        $date_query = array();
        $after  = trim((string) $request->get_param('after'));
        $before = trim((string) $request->get_param('before'));
        if ($after !== '' || $before !== '') {
            $entry = array('inclusive' => true);
            if ($after !== '')  { $entry['after']  = $after; }
            if ($before !== '') { $entry['before'] = $before; }
            $date_query[] = $entry;
        }

        // Modified-date filters (separate column in date_query)
        $modified_after  = trim((string) $request->get_param('modified_after'));
        $modified_before = trim((string) $request->get_param('modified_before'));
        if ($modified_after !== '' || $modified_before !== '') {
            $entry = array('column' => 'post_modified_gmt', 'inclusive' => true);
            if ($modified_after !== '')  { $entry['after']  = $modified_after; }
            if ($modified_before !== '') { $entry['before'] = $modified_before; }
            $date_query[] = $entry;
        }

        if (!empty($date_query)) {
            $query_args['date_query'] = $date_query;
        }

        // Exclusions
        $exclude_raw = (string) $request->get_param('exclude_ids');
        if ($exclude_raw !== '') {
            $exclude_ids = array_values(array_filter(array_map(
                'intval',
                array_map('trim', explode(',', $exclude_raw))
            )));
            if (!empty($exclude_ids)) {
                $query_args['post__not_in'] = $exclude_ids;
            }
        }

        $query = new WP_Query($query_args);

        $results = array();
        foreach ($query->posts as $post) {
            // Build a compact excerpt: use the stored excerpt when present,
            // otherwise strip tags from content and truncate.
            $excerpt = trim((string) $post->post_excerpt);
            if ($excerpt === '') {
                $plain = wp_strip_all_tags($post->post_content);
                $excerpt = function_exists('mb_substr')
                    ? mb_substr($plain, 0, 280)
                    : substr($plain, 0, 280);
                if (strlen($plain) > strlen($excerpt)) {
                    $excerpt = rtrim($excerpt) . '…';
                }
            }

            $results[] = array(
                'id'         => (int) $post->ID,
                'post_type'  => $post->post_type,
                'title'      => $post->post_title,
                'slug'       => $post->post_name,
                'link'       => get_permalink($post->ID),
                'excerpt'    => $excerpt,
                'date'       => mysql2date('c', $post->post_date_gmt, false),
                'modified'   => mysql2date('c', $post->post_modified_gmt, false),
                'word_count' => str_word_count(wp_strip_all_tags($post->post_content)),
            );
        }

        // Restore global state after WP_Query loop (defensive; we didn't
        // call setup_postdata, but keep this cheap).
        wp_reset_postdata();

        return rest_ensure_response(array(
            'total'   => count($results),
            'limit'   => $limit,
            'results' => $results,
        ));
    }

    /**
     * Security plugins and snippets that limit the REST API to logged-in users
     * (Nov 2026: gohomoney.com) answer every call from RightBlogger with
     * rest_not_logged_in before verify_api_request runs, so publishing fails
     * however often the site reconnects. Clear that error only for our own
     * routes, and only when the request carries this site's connection key:
     * the key is the same proof verify_api_request checks, so this lets in
     * nothing a logged-out visitor could not already reach without it.
     */
    public function allow_keyed_rest_requests($result) {
        // Only the logged-in lock. Any other block (IP ban, rate limit) stays.
        if (!is_wp_error($result) || $result->get_error_code() !== 'rest_not_logged_in') {
            return $result;
        }
        $route = isset($GLOBALS['wp']->query_vars['rest_route']) ? (string) $GLOBALS['wp']->query_vars['rest_route'] : '';
        if (strpos(ltrim($route, '/'), 'rightblogger/v1/') !== 0) {
            return $result;
        }
        $key = isset($_SERVER['HTTP_X_RIGHTBLOGGER_KEY']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_X_RIGHTBLOGGER_KEY'])) : '';
        $stored_key = $this->get_connection_key();
        if ($key === '' || empty($stored_key) || !hash_equals((string) $stored_key, $key)) {
            return $result;
        }
        return null;
    }

    /**
     * Verify API request
     */
    public function verify_api_request($request) {
        $connection_key = $request->get_header('X-RightBlogger-Key');
        
        if (empty($connection_key)) {
            return new WP_Error(
                'missing_key',
                __('Missing connection key', 'rightblogger'),
                array('status' => 401)
            );
        }
        
        $stored_key = $this->get_connection_key();
        
        if (empty($stored_key)) {
            return new WP_Error(
                'not_connected',
                __('Site is not connected to RightBlogger', 'rightblogger'),
                array('status' => 401)
            );
        }
        
        if (!hash_equals($stored_key, $connection_key)) {
            return new WP_Error(
                'invalid_key',
                __('Invalid connection key', 'rightblogger'),
                array('status' => 401)
            );
        }
        
        return true;
    }
    
    /**
     * WordPress's reserved/internal post types, minus post/page. RightBlogger
     * never publishes into or offers these (attachments, revisions, templates,
     * menu items, etc.). post_type_exists() would pass them — they're all real.
     */
    private function reserved_post_types() {
        return array(
            'attachment', 'revision', 'nav_menu_item', 'custom_css',
            'customize_changeset', 'oembed_cache', 'user_request',
            'wp_block', 'wp_template', 'wp_template_part',
            'wp_global_styles', 'wp_navigation',
        );
    }

    /**
     * Only allow publishing into a registered, non-reserved post type. Anything
     * unknown or reserved falls back to 'post', so a bad or malicious value can
     * never wedge publishing or write into a system type.
     */
    private function sanitize_publish_post_type($value) {
        $pt = sanitize_key((string) $value);
        if ($pt === '' || !post_type_exists($pt)) {
            return 'post';
        }
        return in_array($pt, $this->reserved_post_types(), true) ? 'post' : $pt;
    }

    /**
     * Resolve a requested slug to one that is actually free on this site.
     *
     * wp_unique_post_slug() returns early for draft/pending/auto-draft, and
     * RightBlogger publishes as a draft by default, so a slug that already
     * belongs to one of the site's own posts was being written to post_name
     * verbatim and two posts ended up fighting over the same permalink. Running
     * the uniquifier ourselves under 'publish' applies the "-2" suffix
     * WordPress would have applied at publish time anyway.
     *
     * @param string $slug        Raw slug from the request.
     * @param int    $post_id     Post being updated, or 0 for a new post.
     * @param string $post_type   Target post type.
     * @param int    $post_parent Parent ID, for hierarchical types.
     * @return string Sanitized, collision-free slug ('' if the input sanitizes away).
     */
    private function unique_post_slug($slug, $post_id, $post_type, $post_parent = 0) {
        $sanitized = sanitize_title((string) $slug);
        if ($sanitized === '') {
            return '';
        }
        return wp_unique_post_slug($sanitized, (int) $post_id, 'publish', $post_type, (int) $post_parent);
    }

    /**
     * Handle publish request
     */
    public function handle_publish($request) {
        $params = $request->get_json_params();
        
        // Validate required fields
        if (empty($params['title']) && empty($params['content'])) {
            return new WP_Error(
                'missing_content',
                __('Title or content is required', 'rightblogger'),
                array('status' => 400)
            );
        }
        
        // Prepare post data. post_type defaults to 'post' but can target any
        // registered, non-internal type (e.g. a "blogs" custom post type) when
        // RightBlogger sends one.
        $post_author = $this->resolve_post_author($params['author'] ?? null);
        $post_data = array(
            'post_title'   => sanitize_text_field($params['title'] ?? 'Untitled Post'),
            'post_content' => $this->strip_block_delimiters_if_unrendered(
                $this->sanitize_post_content_preserving_html_blocks(
                    $params['content'] ?? '',
                    '',
                    $this->author_can_post_raw_html($post_author)
                )
            ),
            'post_status'  => $this->sanitize_post_status($params['status'] ?? 'draft'),
            'post_type'    => $this->sanitize_publish_post_type($params['post_type'] ?? 'post'),
            'post_author'  => $post_author,
        );

        // Handle excerpt
        if (!empty($params['excerpt'])) {
            $post_data['post_excerpt'] = sanitize_textarea_field($params['excerpt']);
        }

        // Handle slug
        if (!empty($params['slug'])) {
            $post_data['post_name'] = $this->unique_post_slug($params['slug'], 0, $post_data['post_type']);
        }

        // Insert the post. Content was sanitized above, so the save-time kses pass
        // is lifted for this one insert (see with_post_kses_lifted()); otherwise
        // it would strip the wp:html blocks an unfiltered_html author is allowed
        // to keep, because connection-key requests have no logged-in user.
        $post_id = $this->insert_post_with_unfiltered_html($post_data);
        
        if (is_wp_error($post_id)) {
            return new WP_Error(
                'insert_failed',
                $post_id->get_error_message(),
                array('status' => 500)
            );
        }

        // Mark as RightBlogger-managed post for webhook tracking
        update_post_meta($post_id, '_rightblogger_managed', '1');
        if (!empty($params['rightblogger_scheduled_post_id'])) {
            update_post_meta($post_id, '_rightblogger_scheduled_post_id',
                sanitize_text_field($params['rightblogger_scheduled_post_id']));
        }

        // If the post was published directly (not as draft), the transition_post_status
        // hook fired before meta was set, so the webhook was skipped. Fire it manually.
        if ($post_data['post_status'] === 'publish') {
            $webhook_payload = array(
                'platform'          => 'wordpress',
                'external_post_id'  => $post_id,
                'scheduled_post_id' => !empty($params['rightblogger_scheduled_post_id'])
                    ? sanitize_text_field($params['rightblogger_scheduled_post_id']) : null,
                'old_status'        => 'new',
                'new_status'        => 'publish',
                'post_url'          => get_permalink($post_id),
                'post_title'        => $post_data['post_title'],
                'timestamp'         => current_time('c'),
                'site_url'          => home_url(),
                'plugin_version'    => RIGHTBLOGGER_VERSION,
            );

            // Include IndexNow key so RightBlogger can ping search engines
            $indexnow_key = get_option(self::OPTION_INDEXNOW_KEY);
            if (!empty($indexnow_key)) {
                $webhook_payload['indexnow_key'] = $indexnow_key;
            }

            $this->send_status_webhook($webhook_payload);
        }

        // Handle categories
        if (!empty($params['categories']) && is_array($params['categories'])) {
            wp_set_post_categories($post_id, array_map('intval', $params['categories']));
        }
        
        // Handle tags
        if (!empty($params['tags']) && is_array($params['tags'])) {
            wp_set_post_tags($post_id, array_map('intval', $params['tags']));
        }
        
        // Per-image metadata (Title / Caption / Description / Alt) keyed
        // by source URL. RightBlogger's publish endpoint sends this when
        // it has AI-generated metadata in its database for an image —
        // we apply those values directly to the attachment so the WP
        // Media Library shows distinct values per field instead of
        // depending on EXIF (which loses Title and Caption via sharp).
        $images_metadata = (!empty($params['images_metadata']) && is_array($params['images_metadata']))
            ? $params['images_metadata']
            : array();

        // Sideload inline images from RightBlogger CDN into WP Media Library
        $this->sideload_inline_images($post_id, $images_metadata);

        // Handle featured image
        if (!empty($params['featured_image_url'])) {
            $featured_alt = '';
            if (!empty($params['featured_image_alt'])) {
                $featured_alt = $params['featured_image_alt'];
            } elseif (!empty($params['featured_image_alt_text'])) {
                $featured_alt = $params['featured_image_alt_text'];
            }
            $featured_metadata = (!empty($params['featured_image_metadata']) && is_array($params['featured_image_metadata']))
                ? $params['featured_image_metadata']
                : null;
            $this->set_featured_image_from_url(
                $post_id,
                $params['featured_image_url'],
                $featured_alt,
                $featured_metadata
            );
        }
        
        // Handle meta fields (only allow non-protected keys)
        if (!empty($params['meta']) && is_array($params['meta'])) {
            foreach ($params['meta'] as $key => $value) {
                $key = sanitize_key($key);
                // Skip protected meta keys (starting with _) and WordPress internal keys
                if (strpos($key, '_') === 0 || in_array($key, array('_edit_lock', '_edit_last', '_wp_page_template'), true)) {
                    continue;
                }
                update_post_meta($post_id, $key, sanitize_text_field($value));
            }
        }
        
        // Handle SEO meta (title, description, focus keyphrase — core fields only, no OG/Twitter post meta)
        $seo_saved_for = array();
        if (!empty($params['meta_title']) || !empty($params['meta_description']) || !empty($params['focus_keyword'])) {
            $seo_saved_for = $this->save_seo_meta(
                $post_id,
                $params['meta_title'] ?? '',
                $params['meta_description'] ?? '',
                $params['focus_keyword'] ?? ''
            );
        }
        
        // Get the post URL
        $post_url = get_permalink($post_id);
        $post = get_post($post_id);
        
        // Build response. Include the saved post_content so RightBlogger can
        // verify that wp:html embeds (script/widget tags) survived the insert
        // round-trip on its end and warn the user if anything was stripped.
        $response = array(
            'success' => true,
            'post_id' => $post_id,
            'post_url' => $post_url,
            'status' => $post->post_status,
            'message' => __('Post created successfully', 'rightblogger'),
            'post_content_saved' => $post->post_content,
        );
        
        // Include SEO info if we saved SEO meta
        if (!empty($seo_saved_for)) {
            $response['seo'] = array(
                'saved_for' => $seo_saved_for,
                'meta_title' => !empty($params['meta_title']),
                'meta_description' => !empty($params['meta_description']),
                'focus_keyword' => !empty($params['focus_keyword']),
            );
        }
        
        return $response;
    }
    
    /**
     * Handle status request
     */
    public function handle_status($request) {
        $seo_plugin = $this->detect_seo_plugin();
        
        return array(
            'connected' => true,
            'site_name' => get_bloginfo('name'),
            'site_url' => home_url(),
            'wp_version' => get_bloginfo('version'),
            'plugin_version' => RIGHTBLOGGER_VERSION,
            'php_version' => PHP_VERSION,
            'seo_plugin' => $seo_plugin,
            'seo_supported' => !empty($seo_plugin),
        );
    }

    /**
     * Register the "RightBlogger Tool" Gutenberg block.
     *
     * Dynamic block with no build step: the editor script uses the wp.*
     * globals shipped by WordPress (declared as deps here), lets the user pick
     * one of their Tool Studio tools from a dropdown (populated via
     * /rightblogger/v1/studio-tools), and saves only the chosen tool hash. The
     * front end is rendered by render_studio_tool_block(), which emits the same
     * embed snippet the RightBlogger dashboard generates.
     */
    public function register_blocks() {
        // Gutenberg / block API required (WP 5.0+; plugin requires 5.9).
        if (!function_exists('register_block_type')) {
            return;
        }

        // The server block type is ALWAYS registered so render_callback keeps
        // working on the front end for any post that already embeds a tool —
        // even when the block is disabled or the account has no tools to offer.
        // The editor UI (inserter entry + edit component) comes from the editor
        // script, which is enqueued conditionally in
        // enqueue_block_editor_assets_maybe(). No editor_script here, so an
        // unavailable block simply never appears in the inserter.
        register_block_type('rightblogger/tool-studio', array(
            'api_version'     => 3,
            'render_callback' => array($this, 'render_studio_tool_block'),
            'attributes'      => array(
                'toolHash'  => array('type' => 'string', 'default' => ''),
                'toolTitle' => array('type' => 'string', 'default' => ''),
            ),
        ));
    }

    /**
     * Register the plugin's editor settings (the block enable/disable toggle).
     */
    public function register_settings() {
        register_setting(
            'rightblogger_settings',
            self::OPTION_BLOCK_ENABLED,
            array(
                'type'              => 'boolean',
                'default'           => true,
                'sanitize_callback' => array($this, 'sanitize_checkbox'),
                'show_in_rest'      => false,
            )
        );
        register_setting(
            'rightblogger_settings',
            self::OPTION_DASHBOARD_WIDGET,
            array(
                'type'              => 'boolean',
                'default'           => false,
                'sanitize_callback' => array($this, 'sanitize_checkbox'),
                'show_in_rest'      => false,
            )
        );
    }

    /**
     * Sanitize a checkbox option to a strict 0/1. options.php passes null when
     * the box is unchecked (the field isn't submitted), which becomes 0.
     */
    public function sanitize_checkbox($value) {
        return !empty($value) ? 1 : 0;
    }

    /**
     * Whether the admin has the editor block enabled. Defaults ON so the block
     * works out of the box; an admin can disable it to hide it from a client.
     */
    public function is_studio_block_enabled() {
        return (bool) get_option(self::OPTION_BLOCK_ENABLED, true);
    }

    /**
     * Whether the admin turned on the Site Agent Dashboard box. Defaults OFF.
     */
    public function is_dashboard_widget_enabled() {
        return (bool) get_option(self::OPTION_DASHBOARD_WIDGET, false);
    }

    /**
     * Register the Site Agent box on the wp-admin Dashboard. Admins only:
     * Approve edits the live site, the same trust level as this settings page.
     */
    public function register_dashboard_widget() {
        if (!$this->is_dashboard_widget_enabled() || !$this->is_connected() || !current_user_can('manage_options')) {
            return;
        }

        wp_add_dashboard_widget(
            'rightblogger_agent',
            /* translators: %s: Brand name, RightBlogger or the connected agency's name. */
            sprintf(__('%s Site Agent', 'rightblogger'), $this->get_menu_label()),
            array($this, 'render_dashboard_widget')
        );

        wp_enqueue_style(
            'rightblogger-dashboard-widget',
            RIGHTBLOGGER_PLUGIN_URL . 'assets/css/dashboard-widget.css',
            array(),
            RIGHTBLOGGER_VERSION
        );
        wp_enqueue_script(
            'rightblogger-dashboard-widget',
            RIGHTBLOGGER_PLUGIN_URL . 'assets/js/dashboard-widget.js',
            array(),
            RIGHTBLOGGER_VERSION,
            true
        );
        wp_localize_script('rightblogger-dashboard-widget', 'rightbloggerAgentWidget', array(
            'ajaxUrl'        => admin_url('admin-ajax.php'),
            'nonce'          => wp_create_nonce('rightblogger_agent_widget'),
            'confirmApprove' => __('Apply this to your live post? The current version is backed up so it can be undone.', 'rightblogger'),
            'working'        => __('Working...', 'rightblogger'),
            'failed'         => __('Could not reach the server. Try again.', 'rightblogger'),
        ));
    }

    /**
     * The box itself loads over AJAX so a slow or down RightBlogger never holds
     * up the Dashboard.
     */
    public function render_dashboard_widget() {
        echo '<div class="rightblogger-agent-widget" aria-live="polite"><p class="rightblogger-agent-muted">'
            . esc_html__('Loading...', 'rightblogger')
            . '</p></div>';
    }

    /**
     * AJAX: load the box, or approve / dismiss / add a task, then return the
     * re-rendered box. One endpoint so every reply is the same HTML.
     */
    public function ajax_agent_widget() {
        check_ajax_referer('rightblogger_agent_widget', 'nonce');
        if (!current_user_can('manage_options') || !$this->is_connected()) {
            wp_send_json_error(array('message' => __('Not allowed.', 'rightblogger')), 403);
        }

        $op      = isset($_POST['op']) ? sanitize_key(wp_unslash($_POST['op'])) : 'load';
        $notice  = null;
        $prefill = '';

        if (in_array($op, array('approve', 'dismiss', 'add_task'), true)) {
            $payload = array('action' => $op);
            if ($op === 'add_task') {
                $payload['task'] = isset($_POST['task']) ? sanitize_text_field(wp_unslash($_POST['task'])) : '';
            } else {
                $raw            = isset($_POST['ids']) ? sanitize_text_field(wp_unslash($_POST['ids'])) : '';
                $payload['ids'] = array_values(array_filter(array_map('absint', explode(',', $raw))));
            }

            $response = wp_remote_post(
                RIGHTBLOGGER_API_URL . '/api/wordpress-plugin/agent',
                array(
                    // Approving writes back to this site through the plugin's
                    // REST route, once per edit in the bundle.
                    'timeout' => $op === 'approve' ? 90 : 15,
                    'headers' => array(
                        'X-Connection-Key' => $this->get_connection_key(),
                        'Content-Type'     => 'application/json',
                        'Accept'           => 'application/json',
                    ),
                    'body'    => wp_json_encode($payload),
                )
            );

            $body = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), true);
            $ok   = !is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200;

            if ($ok) {
                $notice = array(
                    'type' => 'success',
                    'text' => $op === 'approve'
                        ? __('Applied to your site.', 'rightblogger')
                        : ($op === 'dismiss' ? __('Dismissed.', 'rightblogger') : __('Task added. Site Agent works on it during its scheduled runs, and its edits follow your approval setting.', 'rightblogger')),
                );
            } else {
                $message = is_array($body) && !empty($body['message']) ? $body['message']
                    : (is_array($body) && !empty($body['error']) ? $body['error'] : __('Could not finish. Try again.', 'rightblogger'));
                $notice = array('type' => 'error', 'text' => sanitize_text_field((string) $message));
                // Keep a refused task in the box so it can be fixed, not retyped.
                $prefill = $op === 'add_task' ? $payload['task'] : '';
            }

            delete_transient(self::TRANSIENT_AGENT_WIDGET);
        }

        wp_send_json_success(array('html' => $this->render_agent_widget_html($this->get_agent_widget_data(), $notice, $prefill)));
    }

    /**
     * Pending suggestions and this week's changes, cached for 10 minutes.
     * Failures aren't cached, so a blip doesn't blank the box for 10 minutes.
     *
     * @return array|null Null when RightBlogger couldn't be reached.
     */
    private function get_agent_widget_data() {
        $cached = get_transient(self::TRANSIENT_AGENT_WIDGET);
        if (is_array($cached)) {
            return $cached;
        }

        $response = wp_remote_get(
            RIGHTBLOGGER_API_URL . '/api/wordpress-plugin/agent',
            array(
                'timeout' => 10,
                'headers' => array(
                    'X-Connection-Key' => $this->get_connection_key(),
                    'Accept'           => 'application/json',
                ),
            )
        );
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($body)) {
            return null;
        }

        set_transient(self::TRANSIENT_AGENT_WIDGET, $body, 10 * MINUTE_IN_SECONDS);
        return $body;
    }

    /**
     * Render the box. Every value from the API is escaped here.
     */
    private function render_agent_widget_html($data, $notice, $prefill = '') {
        $brand      = $this->get_branding();
        $hide_links = !empty($brand['white_label']) && !empty($brand['hide_dashboard_links']);
        $project_id = intval(get_option(self::OPTION_PROJECT_ID));
        $review_url = RIGHTBLOGGER_API_URL . '/tool/agent?projectId=' . $project_id;

        ob_start();

        if ($notice) {
            printf(
                '<div class="notice notice-%s inline"><p>%s</p></div>',
                esc_attr($notice['type'] === 'success' ? 'success' : 'error'),
                esc_html($notice['text'])
            );
        }

        if (!is_array($data)) {
            echo '<p>' . esc_html__('Could not load Site Agent right now.', 'rightblogger') . '</p>';
            echo '<p><button type="button" class="button" data-rb-op="load">' . esc_html__('Try again', 'rightblogger') . '</button></p>';
            return ob_get_clean();
        }

        $pending       = isset($data['pending']) && is_array($data['pending']) ? $data['pending'] : array();
        $pending_count = isset($data['pendingCount']) ? intval($data['pendingCount']) : count($pending);
        $recent        = isset($data['recent']) && is_array($data['recent']) ? $data['recent'] : array();
        $recent_count  = isset($data['recentCount']) ? intval($data['recentCount']) : count($recent);
        $can_run       = !empty($data['canRun']);

        if (empty($pending)) {
            // Not runnable: the reason is the whole message, so no queue heading over it.
            $empty = $can_run || empty($data['reason'])
                ? __('All caught up. New suggestions show up here after each run.', 'rightblogger')
                : (string) $data['reason'];
            echo '<p class="rightblogger-agent-muted">' . esc_html($empty) . '</p>';
        } else {
            echo '<h3 class="rightblogger-agent-heading">' . esc_html__('Waiting for your review', 'rightblogger') . '</h3>';
            echo '<ul class="rightblogger-agent-list">';
            foreach ($pending as $item) {
                if (!is_array($item) || empty($item['ids']) || !is_array($item['ids'])) {
                    continue;
                }
                $ids   = implode(',', array_map('absint', $item['ids']));
                $title = !empty($item['title']) ? (string) $item['title']
                    : (!empty($item['url']) ? (string) $item['url'] : __('Untitled post', 'rightblogger'));
                echo '<li class="rightblogger-agent-item">';
                if (!empty($item['url'])) {
                    printf('<a class="rightblogger-agent-title" href="%s" target="_blank" rel="noopener">%s</a>', esc_url($item['url']), esc_html($title));
                } else {
                    printf('<span class="rightblogger-agent-title">%s</span>', esc_html($title));
                }
                if (!empty($item['summary'])) {
                    echo '<p class="rightblogger-agent-summary">' . esc_html((string) $item['summary']) . '</p>';
                }
                printf(
                    '<p class="rightblogger-agent-actions"><button type="button" class="button button-primary button-small" data-rb-op="approve" data-rb-ids="%1$s">%2$s</button> <button type="button" class="button button-small" data-rb-op="dismiss" data-rb-ids="%1$s">%3$s</button></p>',
                    esc_attr($ids),
                    esc_html__('Approve', 'rightblogger'),
                    esc_html__('Dismiss', 'rightblogger')
                );
                echo '</li>';
            }
            echo '</ul>';
            if ($pending_count > count($pending)) {
                $more = sprintf(
                    /* translators: %d: Number of further suggestions. */
                    _n('%d more waiting', '%d more waiting', $pending_count - count($pending), 'rightblogger'),
                    $pending_count - count($pending)
                );
                echo $hide_links
                    ? '<p class="rightblogger-agent-muted">' . esc_html($more) . '</p>'
                    : '<p><a href="' . esc_url($review_url) . '" target="_blank" rel="noopener">' . esc_html($more) . '</a></p>';
            }
        }

        if (!empty($recent)) {
            printf(
                '<h3 class="rightblogger-agent-heading">%s</h3>',
                esc_html(sprintf(
                    /* translators: %d: Number of changes Site Agent made in the last 7 days. */
                    _n('%d change this week', '%d changes this week', $recent_count, 'rightblogger'),
                    $recent_count
                ))
            );
            echo '<ul class="rightblogger-agent-recent">';
            foreach ($recent as $change) {
                if (!is_array($change) || empty($change['description'])) {
                    continue;
                }
                // Escaped inline so Plugin Check's output sniff can see it.
                if (!empty($change['url'])) {
                    printf('<li><a href="%s" target="_blank" rel="noopener">%s</a></li>', esc_url($change['url']), esc_html((string) $change['description']));
                } else {
                    echo '<li>' . esc_html((string) $change['description']) . '</li>';
                }
            }
            echo '</ul>';
        }

        if ($can_run) {
            echo '<h3 class="rightblogger-agent-heading">' . esc_html__('Ask Site Agent', 'rightblogger') . '</h3>';
            printf(
                '<form class="rightblogger-agent-task" data-rb-op="add_task"><input type="text" name="task" class="regular-text" maxlength="1000" value="%s" placeholder="%s" aria-label="%s" /> <button type="submit" class="button">%s</button></form>',
                esc_attr($prefill),
                esc_attr__('Add internal links to my newest post', 'rightblogger'),
                esc_attr__('Task for Site Agent', 'rightblogger'),
                esc_html__('Add task', 'rightblogger')
            );
        }

        if (!$hide_links) {
            echo '<p class="rightblogger-agent-footer"><a href="' . esc_url($review_url) . '" target="_blank" rel="noopener">' . esc_html__('Open full review', 'rightblogger') . '</a></p>';
        }

        return ob_get_clean();
    }

    /**
     * Whether the "RightBlogger Tool" block should be offered in the editor.
     * True only when the admin toggle is on AND RightBlogger returns at least
     * one embeddable tool for the connected account (it returns none when the
     * account can't embed). Used to gate the editor script so the block is
     * hidden from the inserter in every other case.
     */
    public function is_studio_block_available() {
        if (!$this->is_studio_block_enabled()) {
            return false;
        }
        $payload = $this->get_studio_payload();
        return !empty($payload['connected']) && !empty($payload['tools']);
    }

    /**
     * Enqueue the block editor script, but only when the block is available.
     * Not enqueuing the script means registerBlockType() never runs client-side,
     * so the block doesn't appear in the inserter (while the server block type
     * stays registered for front-end rendering of existing embeds).
     */
    public function enqueue_block_editor_assets_maybe() {
        if (!$this->is_studio_block_available()) {
            return;
        }

        wp_enqueue_script(
            'rightblogger-tool-studio-block',
            RIGHTBLOGGER_PLUGIN_URL . 'assets/js/tool-studio-block.js',
            array('wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n', 'wp-api-fetch'),
            RIGHTBLOGGER_VERSION,
            true
        );

        // White-label the editor block: pass the connected account's brand so
        // the block title and copy never leak "RightBlogger" on agency/client
        // sites. Falls back to RightBlogger branding for non-white-label.
        $brand       = $this->get_branding();
        $is_wl       = !empty($brand['white_label']) && trim((string) $brand['org_name']) !== '';
        $brand_name  = $is_wl ? trim((string) $brand['org_name']) : 'RightBlogger';
        $block_label = $brand_name !== ''
            /* translators: %s: Brand name, RightBlogger or the connected agency's name. */
            ? sprintf(__('%s Tool', 'rightblogger'), $brand_name)
            : __('Embed Tool', 'rightblogger');

        wp_localize_script('rightblogger-tool-studio-block', 'rightbloggerStudioBlock', array(
            'brandName'     => $brand_name,
            'isWhiteLabel'  => (bool) $is_wl,
            'blockLabel'    => $block_label,
            'settingsLabel' => $this->get_menu_label(),
        ));

        if (function_exists('wp_set_script_translations')) {
            wp_set_script_translations('rightblogger-tool-studio-block', 'rightblogger');
        }
    }

    /**
     * Resolve the connected account's embeddable Tool Studio tools, cached
     * briefly. RightBlogger decides what is embeddable.
     *
     * Shape: array( 'tools' => array<{hash_id,title}>, 'connected' => bool,
     *               'error' => bool ).
     * Failures aren't cached, so a transient blip doesn't hide the block for
     * five minutes.
     */
    private function get_studio_payload() {
        if (!$this->is_connected()) {
            return array('tools' => array(), 'connected' => false);
        }

        $cached = get_transient(self::TRANSIENT_STUDIO_TOOLS);
        if (is_array($cached) && isset($cached['tools'])) {
            return $cached;
        }

        $response = wp_remote_get(
            RIGHTBLOGGER_API_URL . '/api/wordpress-plugin/studio-tools',
            array(
                'timeout' => 15,
                'headers' => array(
                    'X-Connection-Key' => $this->get_connection_key(),
                    'Accept'           => 'application/json',
                ),
            )
        );

        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            // Connected but couldn't fetch — don't cache, signal an error.
            return array('tools' => array(), 'connected' => true, 'error' => true);
        }

        $body  = json_decode(wp_remote_retrieve_body($response), true);
        $tools = array();
        if (is_array($body) && !empty($body['tools']) && is_array($body['tools'])) {
            foreach ($body['tools'] as $tool) {
                if (!is_array($tool) || empty($tool['hash_id'])) {
                    continue;
                }
                $tools[] = array(
                    'hash_id' => sanitize_text_field((string) $tool['hash_id']),
                    'title'   => isset($tool['title']) && $tool['title'] !== ''
                        ? sanitize_text_field((string) $tool['title'])
                        : __('Untitled tool', 'rightblogger'),
                );
            }
        }

        $payload = array(
            'tools'     => $tools,
            'connected' => true,
        );

        // Short cache: new or removed tools should appear soon, but we don't
        // want every editor load to round-trip to RightBlogger.
        set_transient(self::TRANSIENT_STUDIO_TOOLS, $payload, 5 * MINUTE_IN_SECONDS);

        return $payload;
    }

    /**
     * Front-end render for the Tool Studio block.
     *
     * Emits a target <div> and enqueues the per-tool embed.js loader, which
     * injects a responsive, auto-resizing iframe into it. The container id is
     * unique per block instance so the same tool can be placed more than once
     * on a page without id collisions.
     *
     * @param array $attributes Block attributes (toolHash, toolTitle).
     * @return string HTML to output in place of the block.
     */
    public function render_studio_tool_block($attributes) {
        $hash = isset($attributes['toolHash']) ? trim((string) $attributes['toolHash']) : '';

        // Tool hashes are Hashids (alphanumeric only). Reject anything else so a
        // tampered attribute can never inject markup or a foreign script URL.
        if ($hash === '' || !preg_match('/^[A-Za-z0-9]+$/', $hash)) {
            // Nudge editors in-app; render nothing for public visitors.
            if (current_user_can('edit_posts')) {
                return '<div class="rightblogger-tool-embed-empty" style="padding:16px;border:1px dashed #c3c4c7;border-radius:8px;color:#646970;font-size:13px;">'
                    . esc_html__('Tool embed: no tool selected.', 'rightblogger')
                    . '</div>';
            }
            return '';
        }

        $base   = rtrim(RIGHTBLOGGER_API_URL, '/');
        // Unique target id so two embeds of the same tool don't collide.
        $target = 'rb-tool-' . $hash . '-' . wp_generate_uuid4();
        $src    = $base . '/studio/v1/' . rawurlencode($hash) . '/embed.js?target=' . rawurlencode($target);

        // Enqueued, not printed inline (wordpress.org requires it). The target id
        // is part of the src, so each instance needs its own handle. The loader
        // mounts into the div by id, which is why the footer is fine. ponytail:
        // content rendered outside a theme (REST, feeds) gets the div but no
        // script, since nothing prints footer scripts there.
        wp_enqueue_script(
            'rightblogger-tool-' . $target,
            $src,
            array(),
            RIGHTBLOGGER_VERSION,
            array('in_footer' => true, 'strategy' => 'async')
        );

        return sprintf(
            '<div class="wp-block-rightblogger-tool-studio"><div id="%s" class="rightblogger-embed"></div></div>',
            esc_attr($target)
        );
    }

    /**
     * REST callback for the block editor: return the connected account's Tool
     * Studio tools as { tools: [ { hash_id, title } ], connected: bool }.
     *
     * Gated on edit_posts (the editor's own cookie/nonce auth). The connection
     * key stays server-side — we use it here to proxy to RightBlogger and hand
     * back only the hash + title needed to build the dropdown. Cached in a
     * short transient so reopening the editor doesn't re-hit RightBlogger.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function handle_studio_tools_list($request) {
        $payload = $this->get_studio_payload();

        if (!empty($payload['error'])) {
            return new WP_Error(
                'rightblogger_error',
                __('Could not load your tools from RightBlogger. Please try again.', 'rightblogger'),
                array('status' => 502)
            );
        }

        return rest_ensure_response(array(
            'tools'     => isset($payload['tools']) ? $payload['tools'] : array(),
            'connected' => !empty($payload['connected']),
        ));
    }

    /**
     * Sanitize post status
     */
    private function sanitize_post_status($status) {
        $allowed = array('draft', 'pending', 'publish', 'private');
        return in_array($status, $allowed, true) ? $status : 'draft';
    }

    /**
     * Drop Gutenberg block delimiters (<!-- wp:... -->) on sites that never
     * render blocks, keeping what is inside them.
     *
     * RightBlogger always sends block markup. WordPress strips the delimiters
     * at render time in do_blocks(), but ClassicPress (and any site that
     * removed that filter) has no do_blocks on the_content, so wpautop wraps
     * every delimiter in an empty <p> on the live page and the Text tab shows
     * them all. Test the filter, not function_exists('do_blocks'): ClassicPress
     * 2.7+ defines a do_blocks() polyfill that just returns ''.
     *
     * Runs after sanitize_post_content_preserving_html_blocks(), which needs
     * the wp:html delimiters to find the blocks it protects. A delimiter is
     * only removed when it sits between a tag/whitespace and a tag/whitespace,
     * so removing it can never join two fragments of unsanitized bytes into a
     * new tag (<scr<!-- wp:x -->ipt>), and one inside a JS string survives.
     */
    private function strip_block_delimiters_if_unrendered($content) {
        // has_filter() returns the priority, and 0 is a valid one.
        if (!is_string($content) || $content === '' || false !== has_filter('the_content', 'do_blocks')) {
            return $content;
        }
        // null = PCRE gave up (backtrack limit on a huge body); keep it as is.
        return preg_replace('/(?<![^>\s])<!--\s*\/?wp:.*?-->(?![^<\s])(?:\r?\n)?/s', '', $content) ?? $content;
    }

    /**
     * Maximum byte size of a single <!-- wp:html --> block we'll preserve.
     * 256 KB is far larger than any legitimate widget snippet and prevents
     * runaway placeholder substitutions if the request body is malformed.
     */
    const RB_MAX_HTML_BLOCK_BYTES = 262144;

    /**
     * Sanitize post content, re-sanitizing only the part that actually changed.
     *
     * On an update the incoming body is overwhelmingly the site's OWN stored
     * content: the Site Agent rewrites a single passage and hands back the
     * whole post. Running kses over all of it deletes markup WordPress already
     * accepted — embedded videos and maps, inline SVG, responsive image
     * attributes — none of which the agent went near. Any run of bytes
     * identical to what is already in the database is by definition already
     * live on the site, so writing it back verbatim cannot introduce anything
     * that was not there a moment ago.
     *
     * So: locate the region that differs, widen it out to Gutenberg block
     * delimiters so kses only ever sees whole elements, and sanitize that.
     * Called without $existing_content (handle_publish, a brand new post) the
     * entire body counts as changed and gets the full pass.
     *
     * $allow_raw_html: keep new wp:html blocks verbatim. Pass
     * author_can_post_raw_html() for the post's author, never true outright.
     */
    private function sanitize_post_content_preserving_html_blocks($content, $existing_content = '', $allow_raw_html = false) {
        if (!is_string($content) || $content === '') {
            return '';
        }

        if (!is_string($existing_content) || $existing_content === '') {
            return $this->sanitize_content_fully($content, $allow_raw_html);
        }

        if ($content === $existing_content) {
            return $content;
        }

        $len_new = strlen($content);
        $len_old = strlen($existing_content);

        // Longest common prefix.
        $start = 0;
        $max = min($len_new, $len_old);
        while ($start < $max && $content[$start] === $existing_content[$start]) {
            $start++;
        }

        // Longest common suffix, not allowed to overlap the prefix.
        $tail = 0;
        $max_tail = $max - $start;
        while ($tail < $max_tail
            && $content[$len_new - 1 - $tail] === $existing_content[$len_old - 1 - $tail]) {
            $tail++;
        }
        $end = $len_new - $tail;

        // Widen the region out to offsets that are provably outside any tag or
        // comment. This is a security requirement, not tidiness: a raw byte
        // diff can land inside an attribute (…href="  |  javascript:…), and
        // kses handed that fragment would see no tag at all and never run its
        // protocol check.
        list($start, $end) = $this->widen_to_tag_boundaries($content, $start, $end);

        // Never cut through a wp:html block. sanitize_content_fully() shields
        // those by pairing an opening delimiter with its closing one, and half
        // a block pairs with nothing — so the script/widget markup the block
        // exists to protect would be the one thing sanitized away. Expand out
        // to cover any block the region only partly overlaps.
        if (preg_match_all(
                '/<!--\s*wp:html\s*-->[\s\S]*?<!--\s*\/wp:html\s*-->/',
                $content,
                $html_blocks,
                PREG_OFFSET_CAPTURE
            )) {
            foreach ($html_blocks[0] as $block) {
                $block_start = $block[1];
                $block_end   = $block_start + strlen($block[0]);
                if ($start > $block_start && $start < $block_end) {
                    $start = $block_start;
                }
                if ($end > $block_start && $end < $block_end) {
                    $end = $block_end;
                }
            }
        }

        return substr($content, 0, $start)
            . $this->sanitize_content_fully(substr($content, $start, $end - $start), $allow_raw_html)
            . substr($content, $end);
    }

    /**
     * Widen [$start, $end] out to the nearest offsets that sit outside any tag
     * or comment, so the slice between them always holds whole elements.
     *
     * Walks the body once, stepping over each tag and comment as a unit. Every
     * offset reached at the top of the loop is between elements, and therefore
     * a safe place to cut. Offset 0 always qualifies, so a boundary is always
     * found — including in classic-editor HTML with no block delimiters.
     *
     * @return array{0:int,1:int} The widened start and end offsets.
     */
    private function widen_to_tag_boundaries($content, $start, $end) {
        $len = strlen($content);
        $before = 0;
        $after = null;
        $i = 0;

        while ($i < $len) {
            // Reached only when $i is outside a tag or comment.
            if ($i <= $start) {
                $before = $i;
            }
            if ($after === null && $i >= $end) {
                $after = $i;
                break;
            }

            if ($content[$i] !== '<') {
                $i++;
                continue;
            }

            if (substr($content, $i, 4) === '<!--') {
                $close = strpos($content, '-->', $i + 4);
                $i = ($close === false) ? $len : $close + 3;
                continue;
            }

            $i = $this->skip_tag($content, $i);
        }

        if ($after === null) {
            $after = $len;
        }

        // A text run is walked byte by byte, so a cut can land mid-character.
        // Nudge both ends off any UTF-8 continuation byte before slicing.
        while ($before > 0 && (ord($content[$before]) & 0xC0) === 0x80) {
            $before--;
        }
        while ($after < $len && (ord($content[$after]) & 0xC0) === 0x80) {
            $after++;
        }

        return array($before, $after);
    }

    /**
     * Offset just past the '>' that closes the tag opening at $i, honouring
     * quoted attribute values so a '>' inside one doesn't end it early.
     * Returns the string length for an unterminated tag.
     */
    private function skip_tag($content, $i) {
        $len = strlen($content);
        $quote = '';
        for ($j = $i + 1; $j < $len; $j++) {
            $ch = $content[$j];
            if ($quote !== '') {
                if ($ch === $quote) {
                    $quote = '';
                }
            } elseif ($ch === '"' || $ch === "'") {
                $quote = $ch;
            } elseif ($ch === '>') {
                return $j + 1;
            }
        }
        return $len;
    }

    /**
     * Full kses pass over a body (or a slice of one), preserving Gutenberg
     * Custom HTML blocks.
     *
     * RightBlogger emits raw HTML / script / iframe / widget snippets that the
     * user explicitly requested as <!-- wp:html --> blocks. wp_kses_post would
     * strip <script> and most embed tags from inside those blocks, leaving the
     * user with an empty Custom HTML block on the published post. We protect
     * the contents of every wp:html block with placeholders, run wp_kses_post
     * on the rest (so prose, headings, links etc. are still sanitized
     * normally), then restore the blocks verbatim.
     *
     * The trust boundary: only content explicitly wrapped in <!-- wp:html -->
     * by RightBlogger's editor is preserved, and only when $allow_raw_html says
     * the post's author holds unfiltered_html, the same rule the WordPress
     * editor applies. Otherwise those blocks go through kses like the rest.
     */
    private function sanitize_content_fully($content, $allow_raw_html = false) {
        if (!is_string($content) || $content === '') {
            return '';
        }

        $blocks = array();
        // Use a placeholder that wp_kses_post passes through unchanged
        // (HTML comments are allowed) and that cannot collide with real
        // Gutenberg block markers (no `wp:` prefix, no slashes inside).
        $placeholder_format = '<!--RB_HTML_BLOCK_PLACEHOLDER_%d-->';

        // Anchored on the canonical Gutenberg serializer output:
        //   <!-- wp:html -->\n...content...\n<!-- /wp:html -->
        // The non-greedy capture is fine because Gutenberg never nests
        // wp:html blocks. We bound the body size as a defensive measure.
        $with_placeholders = $content;
        if ($allow_raw_html) {
            $with_placeholders = preg_replace_callback(
                '/<!--\s*wp:html\s*-->([\s\S]*?)<!--\s*\/wp:html\s*-->/',
                function ($match) use (&$blocks, $placeholder_format) {
                    if (strlen($match[0]) > self::RB_MAX_HTML_BLOCK_BYTES) {
                        // Block is suspiciously large; let kses sanitize it
                        // instead of preserving it verbatim.
                        return $match[0];
                    }
                    $idx = count($blocks);
                    $blocks[] = $match[0];
                    return sprintf($placeholder_format, $idx);
                },
                $content
            );
        }

        if ($with_placeholders === null || $with_placeholders === '') {
            // preg error or empty result - fall back to default sanitization
            return wp_kses_post($content);
        }

        // Lazy-load plugins (Optimole, WP Rocket, Smush, ...) persist their
        // placeholder in the img src and keep the real URL in a data-*
        // attribute. wp_kses_post strips the scheme, because `data:` is not in
        // wp_allowed_protocols(), leaving a broken relative src such as
        // "image/svg+xml,%3Csvg...". The lazy-load plugin then no longer
        // recognises the tag as one of its own and injects a fresh <img> beside
        // it, so every save stacks one more copy of the image until core/image
        // reports "Block contains unexpected or invalid content".
        //
        // Swap those srcs for inert tokens and restore them verbatim once kses
        // has run. Scoped to `data:image/` so `data:text/html` payloads are
        // still stripped; an SVG referenced through <img> never executes its
        // script, and kses still decides which elements may carry a src at all.
        $data_uris = array();
        $uri_placeholder_format = 'rb-data-uri-placeholder-%d-end';

        // Skip shielding entirely if the marker already occurs in the content,
        // so the restore pass can never overwrite real text.
        if (strpos($with_placeholders, 'rb-data-uri-placeholder-') === false) {
            // The lookbehind keeps this off `data-opt-src` and friends — only a
            // bare `src` attribute is protocol-checked by kses.
            $shielded = preg_replace_callback(
                '/(?<![\w-])src\s*=\s*(["\'])(data:image\/[^"\']*)\1/i',
                function ($match) use (&$data_uris, $uri_placeholder_format) {
                    $idx = count($data_uris);
                    $data_uris[] = $match[2];
                    return 'src=' . $match[1]
                        . sprintf($uri_placeholder_format, $idx)
                        . $match[1];
                },
                $with_placeholders
            );

            if ($shielded === null) {
                // preg error - sanitize unshielded rather than lose the content.
                $data_uris = array();
            } else {
                $with_placeholders = $shielded;
            }
        }

        $sanitized = wp_kses_post($with_placeholders);

        // Restore data: URIs before the wp:html blocks go back, so a block body
        // that happens to contain a token string cannot be clobbered. The `-end`
        // suffix keeps token 1 from matching inside token 10.
        foreach ($data_uris as $idx => $uri) {
            $sanitized = str_replace(
                sprintf($uri_placeholder_format, $idx),
                $uri,
                $sanitized
            );
        }

        foreach ($blocks as $idx => $block) {
            $sanitized = str_replace(
                sprintf($placeholder_format, $idx),
                $block,
                $sanitized
            );
        }

        return $sanitized;
    }

    /**
     * Run a wp_*_post() call with kses post-content filters lifted so wp:html
     * blocks (script/iframe/widget tags) survive. We use targeted filter
     * removal — NOT kses_remove_filters() — so comment, title, and other kses
     * paths stay armed.
     *
     * Why filter removal and not just current_user_can('unfiltered_html')?
     * Because wp_kses_post() / wp_filter_post_kses() do NOT consult the
     * capability at call time. WordPress decides whether to register the
     * post-content kses filters once, in kses_init() on the `init` hook,
     * based on the cap of the current user at that moment. Connection-key
     * auth means there's no logged-in user, so kses_init() registers the
     * filters and they run unconditionally on every wp_insert_post() call
     * later in the request — granting the cap afterwards has no effect on
     * which tags wp_kses() strips, because the 'post' context allowlist
     * (`$allowedposttags`) is a static array that never includes <script>
     * regardless of capability.
     *
     * Lifting is safe for every author: new content already went through
     * wp_kses_post in sanitize_post_content_preserving_html_blocks(), and only
     * bytes identical to what the site already stores skip it. Re-running kses
     * over the whole body at save is what deleted existing embeds (1.5.7).
     *
     * When the post's author holds unfiltered_html, we ALSO grant it via
     * user_has_cap for third-party security plugins that check the cap
     * directly (Wordfence, iThemes, Sucuri, etc.). Never for anyone else.
     *
     * try/finally guarantees both protections are torn down even if the
     * wrapped wp_*_post() call throws.
     *
     * @param callable $work      Callback that performs the wp_insert_post or
     *                            wp_update_post call and returns its result.
     * @param int      $author_id The post's author.
     * @return mixed              Whatever $work returns.
     */
    private function with_post_kses_lifted(callable $work, $author_id) {
        // 1. Targeted filter removal — the actually load-bearing protection.
        $had_content_save_pre          = remove_filter('content_save_pre',          'wp_filter_post_kses');
        $had_excerpt_save_pre          = remove_filter('excerpt_save_pre',          'wp_filter_post_kses');
        $had_content_filtered_save_pre = remove_filter('content_filtered_save_pre', 'wp_filter_post_kses');

        // 2. Cap grant for third-party plugins that gate on it, only for an
        //    author who already holds the cap.
        $grant_callback = null;
        if ($this->author_can_post_raw_html($author_id)) {
            $grant_callback = function ($allcaps) {
                $allcaps['unfiltered_html'] = true;
                return $allcaps;
            };
            add_filter('user_has_cap', $grant_callback, 10, 1);
        }

        try {
            return $work();
        } finally {
            if ($grant_callback) {
                remove_filter('user_has_cap', $grant_callback, 10);
            }

            // Only re-add filters that were actually present before, so we
            // don't add them on a site that intentionally removed them.
            if ($had_content_save_pre) {
                add_filter('content_save_pre', 'wp_filter_post_kses');
            }
            if ($had_excerpt_save_pre) {
                add_filter('excerpt_save_pre', 'wp_filter_post_kses');
            }
            if ($had_content_filtered_save_pre) {
                add_filter('content_filtered_save_pre', 'wp_filter_post_kses');
            }
        }
    }

    /**
     * Run wp_insert_post() under the kses-lifted scope.
     *
     * See update_post_with_unfiltered_html() for why $post_data is slashed.
     */
    private function insert_post_with_unfiltered_html($post_data) {
        return $this->with_post_kses_lifted(function () use ($post_data) {
            return wp_insert_post(wp_slash($post_data), true);
        }, isset($post_data['post_author']) ? (int) $post_data['post_author'] : 0);
    }

    /**
     * Whether raw HTML (scripts, iframes, widget code) may be kept for posts
     * credited to this user: the unfiltered_html check the WordPress editor
     * applies. user_can() runs through map_meta_cap, so multisite (super admins
     * only) and DISALLOW_UNFILTERED_HTML behave exactly as they do in core.
     */
    private function author_can_post_raw_html($author_id) {
        return (int) $author_id > 0 && user_can((int) $author_id, 'unfiltered_html');
    }

    /**
     * Run wp_update_post() under the kses-lifted scope. Used by the image
     * sideload routine after the original wp:html blocks have been preserved
     * on insert.
     *
     * wp_insert_post() / wp_update_post() expect SLASHED data — they call
     * wp_unslash() on $postarr internally. Our values come from REST request
     * params, which WP_REST_Server already unslashed, so passing them straight
     * through burns one level of backslashes on every save.
     *
     * Gutenberg block attribute JSON is the visible casualty: every escape
     * loses its leading backslash, so a u0022 / u003c sequence that used to
     * decode to a quote or an angle bracket arrives as bare literal text.
     *
     * The block JSON still parses, so Gutenberg loads the block and then finds
     * its escapes gone — "Block contains unexpected or invalid content". Hits
     * every block with escaped attribute JSON (Rank Math FAQ, quotes in block
     * attributes) plus any prose containing a literal backslash.
     */
    private function update_post_with_unfiltered_html($post_data) {
        return $this->with_post_kses_lifted(function () use ($post_data) {
            return wp_update_post(wp_slash($post_data), true);
        }, (int) get_post_field('post_author', $post_data['ID']));
    }
    
    /**
     * Resolve the author for a publish request.
     *
     * Accepts a user ID supplied by the caller. If it's a real user that can
     * edit posts, use it; otherwise (missing, deleted, or insufficient caps)
     * fall back to get_default_author() so a stale ID never blocks a publish.
     */
    private function resolve_post_author($requested) {
        if ($requested !== null && $requested !== '' && is_numeric($requested)) {
            $user_id = (int) $requested;
            if ($user_id > 0) {
                $user = get_userdata($user_id);
                if ($user && user_can($user, 'edit_posts')) {
                    return $user_id;
                }
            }
        }
        return $this->get_default_author();
    }

    /**
     * Get default author for posts
     */
    private function get_default_author() {
        // Use the first admin user
        $admins = get_users(array(
            'role' => 'administrator',
            'number' => 1,
            'orderby' => 'ID',
            'order' => 'ASC',
        ));
        
        if (!empty($admins)) {
            return $admins[0]->ID;
        }
        
        return get_current_user_id() ?: 1;
    }
    
    /**
     * Sideload inline images from RightBlogger CDN into the WordPress Media Library.
     *
     * Scans the post content for images hosted on trusted RightBlogger domains,
     * downloads each one, uploads it to the WP Media Library, and replaces the
     * external URL with the local one. This ensures images survive even if the
     * external CDN changes or goes offline.
     *
     * Best practices followed:
     * - Sequential downloads to avoid overloading the server
     * - 30s timeout per image to prevent hanging
     * - Deduplication via _source_url post meta
     * - Max 50 images per post to prevent abuse
     * - Max 10MB per image
     * - Graceful failure: if sideloading fails, the original URL is kept
     * - EXIF metadata (title, caption) is automatically read by media_handle_sideload
     *
     * @param int   $post_id           The post ID to process.
     * @param array $images_metadata   Optional URL -> metadata map from
     *                                 RightBlogger's publish payload.
     *                                 When provided, takes precedence
     *                                 over EXIF-derived values.
     * @return int Number of images sideloaded.
     */
    private function sideload_inline_images($post_id, $images_metadata = array()) {
        $post = get_post($post_id);
        if (!$post || empty($post->post_content)) {
            return 0;
        }

        // Include required files for media handling
        require_once(ABSPATH . 'wp-admin/includes/media.php');
        require_once(ABSPATH . 'wp-admin/includes/file.php');
        require_once(ABSPATH . 'wp-admin/includes/image.php');

        // Trusted domains — same list as set_featured_image_from_url
        $allowed_domains = array(
            'rightblogger.com',
            'user-images.rightblogger.com',
        );

        // Find all image URLs in the content
        $content = $post->post_content;
        $pattern = '/(?:src|href)=["\']?(https?:\/\/[^"\'>\s]+\.(?:jpg|jpeg|png|gif|webp)(?:\?[^"\'>\s]*)?)["\']?/i';

        if (!preg_match_all($pattern, $content, $matches)) {
            return 0;
        }

        $urls = array_unique($matches[1]);

        // Build a URL -> alt-text map from <img> tags so we can set
        // _wp_attachment_image_alt on the sideloaded attachment. WP stores
        // alt text in postmeta, not EXIF — media_handle_sideload does not
        // populate it for us.
        // Backreference \1 ensures the closing quote matches the opening quote
        // type, so apostrophes inside double-quoted alt text (e.g. alt="John's blog")
        // aren't truncated at the first inner apostrophe.
        $url_to_alt = array();
        if (preg_match_all('/<img\b[^>]*>/i', $content, $img_matches)) {
            foreach ($img_matches[0] as $img_tag) {
                if (!preg_match('/\bsrc\s*=\s*(["\'])(.*?)\1/i', $img_tag, $src_match)) {
                    continue;
                }
                $img_src = $src_match[2];
                $img_alt = '';
                if (preg_match('/\balt\s*=\s*(["\'])(.*?)\1/i', $img_tag, $alt_match)) {
                    $img_alt = trim($alt_match[2]);
                }
                if ($img_src !== '' && $img_alt !== '' && !isset($url_to_alt[$img_src])) {
                    $url_to_alt[$img_src] = $img_alt;
                }
            }
        }

        // Cap at 50 images per post to prevent abuse
        $urls = array_slice($urls, 0, 50);

        $sideloaded = 0;
        $max_file_size = 10 * 1024 * 1024; // 10MB

        foreach ($urls as $url) {
            // Validate URL format
            if (!filter_var($url, FILTER_VALIDATE_URL)) {
                continue;
            }

            // Only process images from trusted domains
            $parsed = wp_parse_url($url);
            $host = isset($parsed['host']) ? $parsed['host'] : '';
            $is_allowed = false;
            foreach ($allowed_domains as $domain) {
                if ($host === $domain || substr($host, -strlen('.' . $domain)) === '.' . $domain) {
                    $is_allowed = true;
                    break;
                }
            }
            if (!$is_allowed) {
                continue;
            }

            // Check if this URL was already sideloaded (deduplication)
            $existing = get_posts(array(
                'post_type'  => 'attachment',
                'meta_key'   => '_source_url',
                'meta_value' => $url,
                'posts_per_page' => 1,
                'fields'     => 'ids',
            ));

            if (!empty($existing)) {
                // Already sideloaded — just replace the URL
                $local_url = wp_get_attachment_url($existing[0]);
                if ($local_url) {
                    $content = str_replace($url, $local_url, $content);
                    // Backfill alt text if the existing attachment is missing it
                    $fallback_alt = isset($url_to_alt[$url]) ? $url_to_alt[$url] : '';
                    if ($fallback_alt !== '') {
                        $current_alt = get_post_meta($existing[0], '_wp_attachment_image_alt', true);
                        if (empty($current_alt)) {
                            update_post_meta($existing[0], '_wp_attachment_image_alt', sanitize_text_field($fallback_alt));
                        }
                    }
                    // Backfill title / caption / description. Prefer the
                    // metadata map sent by RightBlogger (authoritative
                    // AI-generated values); fall back to EXIF if there's
                    // no entry for this URL.
                    if (!empty($images_metadata[$url]) && is_array($images_metadata[$url])) {
                        $this->apply_attachment_metadata_from_data($existing[0], $images_metadata[$url]);
                    } else {
                        $this->apply_attachment_metadata_from_exif($existing[0]);
                    }
                    $sideloaded++;
                }
                continue;
            }

            // Download with a 30s timeout
            $tmp = download_url($url, 30);
            if (is_wp_error($tmp)) {
                continue; // Keep original URL
            }

            // Check file size
            $file_size = filesize($tmp);
            if ($file_size > $max_file_size) {
                wp_delete_file($tmp);
                continue; // Too large, keep original URL
            }

            // Prepare file array
            $path_parts = wp_parse_url($url, PHP_URL_PATH);
            $filename = basename($path_parts);
            // Clean up query strings from filename
            $filename = preg_replace('/\?.*$/', '', $filename);
            if (empty($filename)) {
                $filename = 'image-' . uniqid() . '.jpg';
            }

            $file_array = array(
                'name'     => sanitize_file_name($filename),
                'tmp_name' => $tmp,
            );

            // Sideload into media library, attached to this post
            $attachment_id = media_handle_sideload($file_array, $post_id);

            // Clean up temp file
            if (file_exists($tmp)) {
                wp_delete_file($tmp);
            }

            if (is_wp_error($attachment_id)) {
                continue; // Keep original URL
            }

            // Store the source URL for deduplication
            add_post_meta($attachment_id, '_source_url', $url);

            // Resolve metadata for this URL. Source priority:
            //   1. images_metadata passed by RightBlogger (authoritative
            //      AI-generated values from the generated_images table)
            //   2. The <img alt> attribute from post content
            //   3. EXIF/IPTC metadata read from the sideloaded file
            $direct_metadata = (!empty($images_metadata[$url]) && is_array($images_metadata[$url]))
                ? $images_metadata[$url]
                : null;

            $alt_text = '';
            if ($direct_metadata && !empty($direct_metadata['alt_text'])) {
                $alt_text = (string) $direct_metadata['alt_text'];
            } elseif (isset($url_to_alt[$url]) && $url_to_alt[$url] !== '') {
                $alt_text = $url_to_alt[$url];
            } else {
                $alt_text = $this->read_image_alt_from_exif($attachment_id);
            }
            if (!empty($alt_text)) {
                update_post_meta($attachment_id, '_wp_attachment_image_alt', sanitize_text_field($alt_text));
            }

            // Backfill Title (Image Title Attribute), Caption, and Description
            // on the attachment. Prefer the metadata RightBlogger sent (which
            // came from its generated_images DB and is guaranteed distinct
            // per field). Only fall back to EXIF when no direct metadata
            // was provided for this URL.
            if ($direct_metadata) {
                $this->apply_attachment_metadata_from_data($attachment_id, $direct_metadata);
            } else {
                $this->apply_attachment_metadata_from_exif($attachment_id);
            }

            // Replace the external URL with the local one in the content
            $local_url = wp_get_attachment_url($attachment_id);
            if ($local_url) {
                $content = str_replace($url, $local_url, $content);
                $sideloaded++;
            }
        }

        // Update the post content with local URLs if any images were sideloaded.
        // Use the unfiltered_html grant so wp:html blocks (custom embeds) survive
        // the update — see handle_publish() for the same protection on the
        // initial insert.
        if ($sideloaded > 0) {
            $this->update_post_with_unfiltered_html(array(
                'ID'           => $post_id,
                'post_content' => $content,
            ));
        }

        return $sideloaded;
    }

    /**
     * Read alt text from an attachment's EXIF/IPTC metadata.
     *
     * WordPress's wp_read_image_metadata() surfaces EXIF ImageDescription as
     * "caption" and XPTitle as "title" (plus IPTC equivalents). We embed
     * ImageDescription on RightBlogger AI images, so this gives us a usable
     * alt text fallback when the source HTML didn't carry one.
     *
     * @param int $attachment_id
     * @return string
     */
    private function read_image_alt_from_exif($attachment_id) {
        // For alt-text fallback we PREFER the long-form description (EXIF
        // ImageDescription) because it reads naturally to screen readers.
        // We never fall back to caption here because XPComment may not have
        // been read at all (see read_image_fields_from_exif) — and even if
        // it was, captions are intentionally short phrases that read poorly
        // standing alone.
        $fields = $this->read_image_fields_from_exif($attachment_id);
        if (!empty($fields['description'])) {
            return $fields['description'];
        }
        if (!empty($fields['title'])) {
            return $fields['title'];
        }
        return '';
    }

    /**
     * Read title / caption / description from an attachment's EXIF/IPTC metadata.
     *
     * RightBlogger AI images embed:
     *   - EXIF XPTitle         -> exposed by wp_read_image_metadata() as `title`
     *   - EXIF XPComment       -> our short caption (image_caption from RB)
     *   - EXIF ImageDescription -> exposed as `caption` (full description)
     *
     * `media_handle_sideload()` populates `post_excerpt` from the EXIF caption
     * automatically, but it leaves `post_title` as the filename slug and
     * `post_content` (Description) empty. This helper returns all three so we
     * can backfill the WP Media Library "Image Title Attribute", Caption, and
     * Description fields that show up when a user clicks Edit on an image.
     *
     * @param int $attachment_id
     * @return array{title:string,caption:string,description:string}
     */
    private function read_image_fields_from_exif($attachment_id) {
        $empty = array('title' => '', 'caption' => '', 'description' => '');

        if (!function_exists('wp_read_image_metadata')) {
            require_once(ABSPATH . 'wp-admin/includes/image.php');
        }
        $path = get_attached_file($attachment_id);
        if (!$path || !file_exists($path)) {
            return $empty;
        }
        $meta = wp_read_image_metadata($path);
        if (!is_array($meta)) {
            return $empty;
        }

        // EXIF ImageDescription / IPTC caption-abstract — long-form description
        $description = !empty($meta['caption']) ? (string) $meta['caption'] : '';
        // EXIF XPTitle / IPTC title — short human title
        $title       = !empty($meta['title'])   ? (string) $meta['title']   : '';
        // EXIF XPComment — short display caption embedded by RightBlogger's
        // image generator. Not surfaced by wp_read_image_metadata(), so we
        // read it ourselves via exif_read_data() when available. If reading
        // fails we LEAVE THE CAPTION BLANK rather than borrowing the
        // description — duplicating fields is worse than an empty caption
        // because it makes the Media Library editor show identical text in
        // multiple slots.
        $caption = '';
        if (function_exists('exif_read_data')) {
            $raw = @exif_read_data($path, 'COMPUTED,IFD0', true);
            if (is_array($raw)) {
                $sources = array();
                if (isset($raw['IFD0']) && is_array($raw['IFD0'])) {
                    $sources[] = $raw['IFD0'];
                }
                if (isset($raw['COMPUTED']) && is_array($raw['COMPUTED'])) {
                    $sources[] = $raw['COMPUTED'];
                }
                foreach ($sources as $section) {
                    if (!empty($section['XPComment']) && $caption === '') {
                        // XPComment is UTF-16LE byte string; decode if needed.
                        $candidate = $section['XPComment'];
                        if (function_exists('mb_convert_encoding')) {
                            $decoded = @mb_convert_encoding($candidate, 'UTF-8', 'UTF-16LE');
                            if (is_string($decoded) && $decoded !== '') {
                                $candidate = $decoded;
                            }
                        }
                        $caption = trim((string) $candidate);
                    }
                }
            }
        }

        return array(
            'title'       => $title,
            'caption'     => $caption,
            'description' => $description,
        );
    }

    /**
     * Apply EXIF-derived title / caption / description onto an attachment so
     * the WordPress Media Library shows meaningful values when a user clicks
     * Edit on an image.
     *
     * Safe to call after media_handle_sideload(): we only fill empty fields
     * (or replace the filename-derived auto-title) so we never overwrite a
     * value the user customized in WP.
     *
     * Each of the three attachment fields (post_title / post_excerpt /
     * post_content) is filled INDEPENDENTLY from its own EXIF source — we
     * deliberately do NOT fall back across fields, because duplicating
     * content into multiple slots is the bug this function exists to fix.
     * If a particular EXIF field couldn't be read, that attachment field
     * stays empty rather than borrowing from a sibling.
     *
     * @param int $attachment_id
     */
    private function apply_attachment_metadata_from_exif($attachment_id) {
        $fields = $this->read_image_fields_from_exif($attachment_id);

        $attachment = get_post($attachment_id);
        if (!$attachment) {
            return;
        }

        $update = array('ID' => $attachment_id);

        // Title (post_title, shown as "Image Title Attribute" in the Media
        // Library). Only overwrite when WP's filename-derived auto-title is
        // still in place — never stomp a user edit. Source order:
        //   1. EXIF XPTitle from RightBlogger's image generator
        //   2. Humanized filename (strip trailing dedup hash, Title Case)
        // We do NOT fall back to alt text or description — those are
        // separate fields and using them here would create duplicates.
        $current_title = (string) $attachment->post_title;
        $filename_title = pathinfo(get_attached_file($attachment_id) ?: '', PATHINFO_FILENAME);
        $looks_like_filename = ($current_title === $filename_title) ||
            ($filename_title !== '' && strcasecmp($current_title, $filename_title) === 0);
        if ($looks_like_filename || $current_title === '') {
            $title = $fields['title'];
            if ($title === '' && $filename_title !== '') {
                // Humanize the filename. RightBlogger appends an 8-char hex
                // dedup hash (e.g. "modern-office-workspace-a3b2c1d4") —
                // strip it before Title Casing so the result reads
                // naturally. Pattern matches a trailing -[hex]{6,12}.
                $clean = preg_replace('/-[a-f0-9]{6,12}$/i', '', $filename_title);
                $clean = preg_replace('/[-_]+/', ' ', $clean);
                $clean = preg_replace('/\s+/', ' ', trim((string) $clean));
                if ($clean !== '') {
                    $title = function_exists('mb_convert_case')
                        ? mb_convert_case($clean, MB_CASE_TITLE, 'UTF-8')
                        : ucwords($clean);
                }
            }
            if ($title !== '') {
                $update['post_title'] = sanitize_text_field($title);
            }
        }

        // Caption (post_excerpt). Only fill when empty AND we actually have
        // a caption from EXIF XPComment. If reading XPComment failed, leave
        // the caption blank rather than duplicating something else.
        if ((string) $attachment->post_excerpt === '' && $fields['caption'] !== '') {
            $update['post_excerpt'] = wp_kses_post($fields['caption']);
        }

        // Description (post_content). Same empty-only rule.
        if ((string) $attachment->post_content === '' && $fields['description'] !== '') {
            $update['post_content'] = wp_kses_post($fields['description']);
        }

        if (count($update) > 1) {
            // Slashed for the same reason as update_post_with_unfiltered_html().
            wp_update_post(wp_slash($update));
        }
    }

    /**
     * Apply a direct metadata array (Title / Caption / Description / Alt)
     * onto an attachment. This is the primary path used when the
     * publishing endpoint receives images_metadata or
     * featured_image_metadata from RightBlogger's generated_images table.
     *
     * Why direct instead of EXIF: sharp/libvips silently drops the
     * Microsoft EXIF extensions (XPTitle, XPComment, XPKeywords) that
     * WordPress reads for Title and a short caption. When we have the
     * AI-generated metadata from our database we should write it
     * directly to the attachment fields, skipping the lossy EXIF round
     * trip entirely.
     *
     * Respects the same "don't stomp on user edits" guards as the EXIF
     * version: only overwrites post_title when WP's filename-derived
     * auto-title is still in place, and only fills caption/description
     * when those fields are empty. Alt text is handled by the caller.
     *
     * @param int   $attachment_id
     * @param array $metadata Expected keys: title, caption, description.
     *                        Any missing keys are skipped (no fallbacks
     *                        across fields — duplicating content into
     *                        multiple slots is the bug this exists to
     *                        avoid).
     */
    private function apply_attachment_metadata_from_data($attachment_id, $metadata) {
        if (!is_array($metadata)) {
            return;
        }

        $attachment = get_post($attachment_id);
        if (!$attachment) {
            return;
        }

        $title       = isset($metadata['title']) && is_string($metadata['title']) ? trim($metadata['title']) : '';
        $caption     = isset($metadata['caption']) && is_string($metadata['caption']) ? trim($metadata['caption']) : '';
        $description = isset($metadata['description']) && is_string($metadata['description']) ? trim($metadata['description']) : '';

        $update = array('ID' => $attachment_id);

        // Title: only overwrite when WP's filename-derived auto-title is
        // still in place. Never stomp on a value the user customized.
        if ($title !== '') {
            $current_title = (string) $attachment->post_title;
            $filename_title = pathinfo(get_attached_file($attachment_id) ?: '', PATHINFO_FILENAME);
            $looks_like_filename = ($current_title === $filename_title) ||
                ($filename_title !== '' && strcasecmp($current_title, $filename_title) === 0);
            if ($looks_like_filename || $current_title === '') {
                $update['post_title'] = sanitize_text_field($title);
            }
        }

        // Caption (post_excerpt) and Description (post_content): only
        // fill when empty so we never stomp on user edits.
        if ($caption !== '' && (string) $attachment->post_excerpt === '') {
            $update['post_excerpt'] = wp_kses_post($caption);
        }
        if ($description !== '' && (string) $attachment->post_content === '') {
            $update['post_content'] = wp_kses_post($description);
        }

        if (count($update) > 1) {
            // Slashed for the same reason as update_post_with_unfiltered_html().
            wp_update_post(wp_slash($update));
        }
    }

    /**
     * Set featured image from URL
     *
     * @param int        $post_id
     * @param string     $image_url
     * @param string     $alt_text Optional alt text to apply to the attachment.
     *                             Falls back to EXIF ImageDescription when empty.
     * @param array|null $metadata Optional direct metadata array from
     *                             RightBlogger's generated_images table
     *                             with keys: title, caption, description,
     *                             alt_text. Takes precedence over EXIF
     *                             when provided.
     */
    private function set_featured_image_from_url($post_id, $image_url, $alt_text = '', $metadata = null) {
        // Validate URL format
        if (!filter_var($image_url, FILTER_VALIDATE_URL)) {
            return false;
        }

        // Only allow images from trusted domains
        $allowed_domains = array(
            'rightblogger.com',
            'user-images.rightblogger.com',
        );

        $parsed_url = wp_parse_url($image_url);
        $host = isset($parsed_url['host']) ? $parsed_url['host'] : '';

        $is_allowed = false;
        foreach ($allowed_domains as $domain) {
            if ($host === $domain || substr($host, -strlen('.' . $domain)) === '.' . $domain) {
                $is_allowed = true;
                break;
            }
        }

        if (!$is_allowed) {
            return false;
        }

        // Check if already sideloaded (may have been handled by sideload_inline_images)
        $existing = get_posts(array(
            'post_type'  => 'attachment',
            'meta_key'   => '_source_url',
            'meta_value' => $image_url,
            'posts_per_page' => 1,
            'fields'     => 'ids',
        ));

        if (!empty($existing)) {
            set_post_thumbnail($post_id, $existing[0]);
            // Backfill alt text on the existing attachment when missing.
            // Prefer the direct metadata alt over EXIF alt when provided.
            $resolved_alt = $alt_text;
            $current_alt = get_post_meta($existing[0], '_wp_attachment_image_alt', true);
            if (empty($current_alt)) {
                if ($resolved_alt === '' && is_array($metadata) && !empty($metadata['alt_text'])) {
                    $resolved_alt = (string) $metadata['alt_text'];
                }
                if ($resolved_alt === '') {
                    $resolved_alt = $this->read_image_alt_from_exif($existing[0]);
                }
                if (!empty($resolved_alt)) {
                    update_post_meta($existing[0], '_wp_attachment_image_alt', sanitize_text_field($resolved_alt));
                }
            }
            // Backfill Title / Caption / Description. Prefer direct
            // metadata over EXIF when available so existing attachments
            // pick up the AI-generated values too.
            if (is_array($metadata)) {
                $this->apply_attachment_metadata_from_data($existing[0], $metadata);
            } else {
                $this->apply_attachment_metadata_from_exif($existing[0]);
            }
            return $existing[0];
        }

        // Include required files
        require_once(ABSPATH . 'wp-admin/includes/media.php');
        require_once(ABSPATH . 'wp-admin/includes/file.php');
        require_once(ABSPATH . 'wp-admin/includes/image.php');

        // Download the image
        $tmp = download_url($image_url, 30);

        if (is_wp_error($tmp)) {
            return false;
        }

        // Get file info
        $file_array = array(
            'name' => sanitize_file_name(basename(wp_parse_url($image_url, PHP_URL_PATH))),
            'tmp_name' => $tmp,
        );

        // Upload to media library
        $attachment_id = media_handle_sideload($file_array, $post_id);

        // Clean up temp file
        if (file_exists($tmp)) {
            wp_delete_file($tmp);
        }

        if (is_wp_error($attachment_id)) {
            return false;
        }

        // Store source URL for deduplication
        add_post_meta($attachment_id, '_source_url', $image_url);

        // Apply alt text. Source priority: caller-provided alt -> direct
        // metadata alt_text -> EXIF.
        $resolved_alt = $alt_text;
        if ($resolved_alt === '' && is_array($metadata) && !empty($metadata['alt_text'])) {
            $resolved_alt = (string) $metadata['alt_text'];
        }
        if ($resolved_alt === '') {
            $resolved_alt = $this->read_image_alt_from_exif($attachment_id);
        }
        if (!empty($resolved_alt)) {
            update_post_meta($attachment_id, '_wp_attachment_image_alt', sanitize_text_field($resolved_alt));
        }

        // Backfill Title (Image Title Attribute), Caption, and Description
        // on the attachment. Prefer direct metadata sent by RightBlogger
        // over EXIF — direct values come from the generated_images table
        // and are guaranteed to be distinct per field. EXIF only carries
        // Description reliably (sharp drops Microsoft XP* tags), so
        // depending on EXIF alone leaves Title and Caption blank.
        if (is_array($metadata)) {
            $this->apply_attachment_metadata_from_data($attachment_id, $metadata);
        } else {
            $this->apply_attachment_metadata_from_exif($attachment_id);
        }

        // Set as featured image
        set_post_thumbnail($post_id, $attachment_id);

        return $attachment_id;
    }

    // ──────────────────────────────────────────────
    //  IndexNow Integration
    // ──────────────────────────────────────────────

    /**
     * Generate the IndexNow key if the plugin is connected but no key exists yet.
     * Handles existing installs that upgrade to the IndexNow-enabled version.
     */
    public function maybe_generate_indexnow_key() {
        if ($this->is_connected() && !get_option(self::OPTION_INDEXNOW_KEY)) {
            $this->get_indexnow_key();
        }
    }

    /**
     * Get or generate the IndexNow API key.
     * Key is a 32-character hex string (a-f, 0-9) per IndexNow spec.
     *
     * @return string The IndexNow key.
     */
    private function get_indexnow_key() {
        $key = get_option(self::OPTION_INDEXNOW_KEY);
        if (empty($key)) {
            $key = bin2hex(random_bytes(16));
            update_option(self::OPTION_INDEXNOW_KEY, $key);
        }
        return $key;
    }

    /**
     * Serve the IndexNow key verification file.
     * Responds to requests at /{key}.txt with the key contents.
     */
    public function serve_indexnow_key_file() {
        if (!$this->is_connected()) {
            return;
        }

        $key = get_option(self::OPTION_INDEXNOW_KEY);
        if (empty($key)) {
            return;
        }

        // Check if the request URI matches /{key}.txt
        $request_uri = isset($_SERVER['REQUEST_URI'])
            ? trim((string) wp_parse_url(sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])), PHP_URL_PATH), '/')
            : '';
        if ($request_uri !== $key . '.txt') {
            return;
        }

        header('Content-Type: text/plain; charset=utf-8');
        header('X-Robots-Tag: noindex');
        echo esc_html($key);
        exit;
    }

    /**
     * Handle post status transitions for RightBlogger-managed posts.
     * Fires a webhook to notify RightBlogger when a managed post changes status.
     *
     * @param string  $new_status New post status.
     * @param string  $old_status Old post status.
     * @param WP_Post $post       Post object.
     */
    public function handle_post_status_change($new_status, $old_status, $post) {
        // Only fire if the plugin is connected
        if (!$this->is_connected()) {
            return;
        }

        // Only fire for posts managed by RightBlogger
        if (!get_post_meta($post->ID, '_rightblogger_managed', true)) {
            return;
        }

        // Skip if status didn't actually change
        if ($new_status === $old_status) {
            return;
        }

        // Skip auto-drafts, revisions, inherit (attachments), and new post creation
        if (in_array($new_status, array('auto-draft', 'inherit'), true) || $post->post_type === 'revision') {
            return;
        }

        // Skip the initial save (new → draft) — not a meaningful status change
        if ($old_status === 'new' || $old_status === 'auto-draft') {
            return;
        }

        $scheduled_post_id = get_post_meta($post->ID, '_rightblogger_scheduled_post_id', true);

        $webhook_payload = array(
            'platform'          => 'wordpress',
            'external_post_id'  => $post->ID,
            'scheduled_post_id' => $scheduled_post_id ? $scheduled_post_id : null,
            'old_status'        => $old_status,
            'new_status'        => $new_status,
            'post_url'          => get_permalink($post->ID),
            'post_title'        => $post->post_title,
            'timestamp'         => current_time('c'),
            'site_url'          => home_url(),
            'plugin_version'    => RIGHTBLOGGER_VERSION,
        );

        // Include IndexNow key so RightBlogger can ping search engines on publish
        $indexnow_key = get_option(self::OPTION_INDEXNOW_KEY);
        if ($new_status === 'publish' && !empty($indexnow_key)) {
            $webhook_payload['indexnow_key'] = $indexnow_key;
        }

        $this->send_status_webhook($webhook_payload);
    }

    /**
     * Send a status webhook to RightBlogger (non-blocking).
     *
     * @param array $payload Webhook payload.
     */
    private function send_status_webhook($payload) {
        $connection_key = get_option(self::OPTION_CONNECTION_KEY);
        if (empty($connection_key)) {
            return;
        }

        $webhook_url = RIGHTBLOGGER_API_URL . '/api/webhook/post-status';

        $response = wp_remote_post($webhook_url, array(
            'timeout'   => 5,
            'blocking'  => false,
            'headers'   => array(
                'Content-Type'     => 'application/json',
                'X-Connection-Key' => $connection_key,
            ),
            'body' => wp_json_encode($payload),
        ));

        // Schedule a single retry if the non-blocking call fails
        if (is_wp_error($response)) {
            wp_schedule_single_event(
                time() + 60,
                'rightblogger_retry_webhook',
                array($payload)
            );
        }
    }

    /**
     * Retry a failed status webhook (blocking, single attempt).
     *
     * @param array $payload Webhook payload.
     */
    public function retry_status_webhook($payload) {
        $connection_key = get_option(self::OPTION_CONNECTION_KEY);
        if (empty($connection_key)) {
            return;
        }

        wp_remote_post(RIGHTBLOGGER_API_URL . '/api/webhook/post-status', array(
            'timeout'  => 10,
            'blocking' => true,
            'headers'  => array(
                'Content-Type'     => 'application/json',
                'X-Connection-Key' => $connection_key,
            ),
            'body' => wp_json_encode($payload),
        ));
        // No further retries — give up silently
    }
}

// Initialize the plugin
function rightblogger_connect_init() {
    return RightBlogger_Connect::get_instance();
}

add_action('plugins_loaded', 'rightblogger_connect_init');


// Activation hook
register_activation_hook(__FILE__, function() {
    // Check WordPress version
    if (version_compare(get_bloginfo('version'), '5.8', '<')) {
        deactivate_plugins(plugin_basename(__FILE__));
        wp_die(esc_html__('RightBlogger requires WordPress 5.8 or higher.', 'rightblogger'));
    }
    
    // Check PHP version
    if (version_compare(PHP_VERSION, '7.4', '<')) {
        deactivate_plugins(plugin_basename(__FILE__));
        wp_die(esc_html__('RightBlogger requires PHP 7.4 or higher.', 'rightblogger'));
    }
    
    // Clear update cache on activation
    delete_transient('rightblogger_update_check');
    
    // Reset notice dismissed flag on fresh activation so the setup notice shows
    delete_option('rightblogger_notice_dismissed');
    
    // Flush rewrite rules
    flush_rewrite_rules();
});

// Deactivation hook
register_deactivation_hook(__FILE__, function() {
    delete_transient('rightblogger_update_check');
    delete_option('rightblogger_notice_dismissed');
    flush_rewrite_rules();
});

