<?php

/**
 * Receives Adoology's signed "plugin_updated" event and hands the release to
 * WordPress's own updater. The plugin never polls for releases and never
 * downloads or replaces its own files: WordPress downloads the GitHub Release
 * ZIP named by the event, through Update Now or automatic updates.
 */

namespace Adoology;

use stdClass;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

class PluginUpdate
{
    const EVENT = 'plugin_updated';

    const ROUTE = '/plugin-update';

    /** Must match the host of the plugin header "Update URI". */
    const UPDATE_HOST = 'adoology.com';

    const UPDATE_URI = 'https://adoology.com/adoology-for-woocommerce';

    /** Releases are only ever downloaded from this repository's GitHub Releases. */
    const DOWNLOAD_PREFIX = 'https://github.com/adoology/adoology-wp-plugin/releases/download/';

    const RELEASE_OPTION = 'adoology_plugin_release';

    const REPORTED_OPTION = 'adoology_reported_plugin_version';

    const INSTALLED_OPTION = 'adoology_plugin_version';

    const REPORT_HOOK = 'adoology_report_plugin_version';

    const CHANGELOG_MAX = 20000;

    /**
     * SHA-256 expected for the package WordPress is downloading in this request.
     *
     * @var string|null
     */
    private static $pending_checksum = null;

    /**
     * Register hooks. Works without WooCommerce so updates stay available.
     */
    public static function register()
    {
        add_action('rest_api_init', [self::class, 'register_routes']);
        add_filter('update_plugins_' . self::UPDATE_HOST, [self::class, 'update_entry'], 10, 3);
        add_filter('plugins_api', [self::class, 'plugin_information'], 20, 3);
        add_filter('upgrader_pre_download', [self::class, 'remember_package'], 10, 2);
        add_filter('pre_unzip_file', [self::class, 'verify_package'], 10, 2);
        add_action(self::REPORT_HOOK, [self::class, 'report_version']);
        add_action('admin_init', [self::class, 'detect_version_change']);
    }

    /**
     * Register the signed event endpoint.
     */
    public static function register_routes()
    {
        register_rest_route('adoology/v1', self::ROUTE, [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [self::class, 'handle'],
            'permission_callback' => [self::class, 'verify_request'],
        ]);
    }

    /**
     * Allow only events signed with this store's connection secret.
     *
     * @param  WP_REST_Request  $request  Request.
     * @return true|WP_Error
     */
    public static function verify_request($request)
    {
        $verified = SignedRequest::verify((string) $request->get_body(), (string) $request->get_header(SignedRequest::HEADER));

        return is_wp_error($verified) ? $verified : true;
    }

    /**
     * Accept a verified plugin_updated event.
     *
     * @param  WP_REST_Request  $request  Request.
     * @return WP_REST_Response|WP_Error
     */
    public static function handle($request)
    {
        $payload = SignedRequest::verify((string) $request->get_body(), (string) $request->get_header(SignedRequest::HEADER));
        if (is_wp_error($payload)) {
            return $payload;
        }

        $offered = self::accept($payload);
        if (is_wp_error($offered)) {
            return $offered;
        }

        return new WP_REST_Response([
            'accepted' => true,
            'offered' => $offered,
            'plugin_version' => ADOOLOGY_VERSION,
        ], 202);
    }

    /**
     * Missed-event safety: the existing connection check may carry the same
     * signed event in meta.plugin_release as {payload: raw JSON, signature}.
     *
     * @param  mixed  $response  GET /channel-connections/{id} response.
     * @return bool|WP_Error|null Null when the response carries no release.
     */
    public static function accept_from_sync($response)
    {
        $release = is_array($response) && isset($response['meta']['plugin_release']) ? $response['meta']['plugin_release'] : null;
        if (!is_array($release) || !isset($release['payload'], $release['signature']) ||
            !is_string($release['payload']) || !is_string($release['signature'])) {
            return null;
        }

        $payload = SignedRequest::verify($release['payload'], $release['signature']);
        if (is_wp_error($payload)) {
            Logger::log('warning', 'Ignored an unsigned plugin release from the connection check.');

            return $payload;
        }

        return self::accept($payload);
    }

    /**
     * Validate, store, and offer a release from a verified payload.
     *
     * @param  array<string, mixed>  $payload  Verified payload.
     * @return bool|WP_Error Whether WordPress now offers the update.
     */
    public static function accept($payload)
    {
        if (($payload['event'] ?? '') !== self::EVENT) {
            return new WP_Error('adoology_plugin_update_event', __('Unsupported Adoology event.', 'adoology-for-woocommerce'), ['status' => 400]);
        }

        $release = self::validate_release($payload);
        if (is_wp_error($release)) {
            Logger::log('warning', 'Rejected an invalid plugin release event.', ['reason' => $release->get_error_message()]);

            return $release;
        }

        Options::update(self::RELEASE_OPTION, $release);
        $offered = self::is_offerable($release);
        self::refresh_update_transient();
        Logger::log('info', 'Received a plugin release from Adoology.', ['version' => $release['version'], 'offered' => $offered]);

        return $offered;
    }

    /**
     * Normalize the release fields, pinning the download to this repository.
     *
     * @param  array<string, mixed>  $payload  Payload.
     * @return array{version: string, download_url: string, sha256: string, requires_wp: string, requires_php: string, changelog: string}|WP_Error
     */
    public static function validate_release($payload)
    {
        $invalid = static fn ($message) => new WP_Error('adoology_plugin_release_invalid', $message, ['status' => 422]);

        $version = is_string($payload['latest_version'] ?? null) ? $payload['latest_version'] : '';
        if (!preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/D', $version) || strlen($version) > 64) {
            return $invalid(__('Invalid release version.', 'adoology-for-woocommerce'));
        }

        $download_url = is_string($payload['download_url'] ?? null) ? $payload['download_url'] : '';
        if (!hash_equals(self::expected_download_url($version), $download_url)) {
            return $invalid(__('Release download URL is not this plugin\'s GitHub Release asset.', 'adoology-for-woocommerce'));
        }

        $sha256 = is_string($payload['checksum_sha256'] ?? null) ? strtolower($payload['checksum_sha256']) : '';
        if (!preg_match('/^[a-f0-9]{64}$/D', $sha256)) {
            return $invalid(__('Release checksum must be a SHA-256 hex digest.', 'adoology-for-woocommerce'));
        }

        $requirements = [];
        foreach (['requires_wp', 'requires_php'] as $field) {
            $value = $payload[$field] ?? '';
            if (!is_string($value) || ($value !== '' && !preg_match('/^\d+(?:\.\d+){0,2}$/D', $value))) {
                return $invalid(__('Invalid release requirement.', 'adoology-for-woocommerce'));
            }
            $requirements[$field] = $value;
        }

        $changelog = is_string($payload['changelog'] ?? null) ? sanitize_textarea_field($payload['changelog']) : '';
        if (strlen($changelog) > self::CHANGELOG_MAX) {
            $changelog = substr($changelog, 0, self::CHANGELOG_MAX);
        }

        return [
            'version' => $version,
            'download_url' => $download_url,
            'sha256' => $sha256,
            'requires_wp' => $requirements['requires_wp'],
            'requires_php' => $requirements['requires_php'],
            'changelog' => $changelog,
        ];
    }

    /**
     * The only accepted download URL for a version.
     *
     * @param  string  $version  Release version.
     * @return string
     */
    public static function expected_download_url($version)
    {
        return self::DOWNLOAD_PREFIX . 'v' . $version . '/adoology-for-woocommerce-' . $version . '.zip';
    }

    /**
     * Stored release, if valid.
     *
     * @return array{version: string, download_url: string, sha256: string, requires_wp: string, requires_php: string, changelog: string}|null
     */
    public static function stored_release()
    {
        $stored = Options::get(self::RELEASE_OPTION, []);
        if (!is_array($stored) || !isset($stored['version'], $stored['download_url'], $stored['sha256'])) {
            return null;
        }
        $release = self::validate_release([
            'latest_version' => $stored['version'],
            'download_url' => $stored['download_url'],
            'checksum_sha256' => $stored['sha256'],
            'requires_wp' => $stored['requires_wp'] ?? '',
            'requires_php' => $stored['requires_php'] ?? '',
            'changelog' => $stored['changelog'] ?? '',
        ]);

        return is_wp_error($release) ? null : $release;
    }

    /**
     * Newer than the running version, and this site meets its requirements.
     *
     * @param  array{version: string, requires_wp: string, requires_php: string}  $release  Release.
     * @return bool
     */
    public static function is_offerable($release)
    {
        return version_compare($release['version'], ADOOLOGY_VERSION, '>') && self::is_compatible($release);
    }

    /**
     * Whether this site meets the release's WordPress and PHP requirements.
     *
     * @param  array{requires_wp: string, requires_php: string}  $release  Release.
     * @return bool
     */
    public static function is_compatible($release)
    {
        return ($release['requires_wp'] === '' || is_wp_version_compatible($release['requires_wp'])) &&
            ($release['requires_php'] === '' || is_php_version_compatible($release['requires_php']));
    }

    /**
     * Native WordPress update entry for this plugin ("Update URI" filter).
     *
     * Without a newer compatible release it reports the running version, so
     * WordPress lists the plugin under no_update and shows the auto-update toggle.
     *
     * @param  array|false  $update  Update from earlier filters.
     * @param  array  $plugin_data  Plugin headers.
     * @param  string  $plugin_file  Plugin basename.
     * @return array|false
     */
    public static function update_entry($update, $plugin_data, $plugin_file)
    {
        if ($plugin_file !== self::basename()) {
            return $update;
        }

        return self::entry();
    }

    /**
     * Update entry in the shape WordPress stores in the update_plugins transient.
     *
     * @return array<string, mixed>
     */
    public static function entry()
    {
        $release = self::stored_release();
        $offer = $release !== null && self::is_offerable($release);

        return [
            'id' => self::UPDATE_URI,
            'slug' => self::slug(),
            'plugin' => self::basename(),
            'version' => $offer ? $release['version'] : ADOOLOGY_VERSION,
            'new_version' => $offer ? $release['version'] : ADOOLOGY_VERSION,
            'url' => 'https://adoology.com',
            'package' => $offer ? $release['download_url'] : '',
            'requires' => $offer ? $release['requires_wp'] : '',
            'requires_php' => $offer ? $release['requires_php'] : '',
            'icons' => [],
            'banners' => [],
            'banners_rtl' => [],
        ];
    }

    /**
     * Put the current entry into the stored update_plugins transient now,
     * so the Plugins screen shows the update without waiting for WordPress's
     * next scheduled check. Later checks rebuild it through update_entry().
     *
     * @return bool Whether the transient was changed.
     */
    public static function refresh_update_transient()
    {
        $transient = get_site_transient('update_plugins');
        if (!is_object($transient)) {
            return false;
        }

        $basename = self::basename();
        $entry = (object) self::entry();
        $response = isset($transient->response) && is_array($transient->response) ? $transient->response : [];
        $no_update = isset($transient->no_update) && is_array($transient->no_update) ? $transient->no_update : [];
        unset($response[$basename], $no_update[$basename]);
        if ($entry->package !== '') {
            $response[$basename] = $entry;
        } else {
            $no_update[$basename] = $entry;
        }
        $transient->response = $response;
        $transient->no_update = $no_update;

        return (bool) set_site_transient('update_plugins', $transient);
    }

    /**
     * "View details" information, with the release changelog.
     *
     * @param  false|object|array  $result  Earlier result.
     * @param  string  $action  API action.
     * @param  object  $args  API arguments.
     * @return false|object|array
     */
    public static function plugin_information($result, $action, $args)
    {
        if ($action !== 'plugin_information' || !is_object($args) || !isset($args->slug) || $args->slug !== self::slug()) {
            return $result;
        }

        $release = self::stored_release();
        $info = new stdClass;
        $info->name = 'Adoology for WooCommerce';
        $info->slug = self::slug();
        $info->version = $release !== null ? $release['version'] : ADOOLOGY_VERSION;
        $info->author = '<a href="https://adoology.com">Adoology</a>';
        $info->homepage = 'https://adoology.com';
        $info->requires = $release !== null ? $release['requires_wp'] : '';
        $info->requires_php = $release !== null ? $release['requires_php'] : '';
        $info->download_link = $release !== null ? $release['download_url'] : '';
        $info->sections = [
            'changelog' => $release !== null && $release['changelog'] !== ''
                ? wpautop(esc_html($release['changelog']))
                : esc_html__('No changelog was provided for this release.', 'adoology-for-woocommerce'),
        ];

        return $info;
    }

    /**
     * Note the checksum when WordPress starts downloading this release.
     *
     * @param  mixed  $reply  Earlier reply; returned unchanged.
     * @param  string  $package  Package URL.
     * @return mixed
     */
    public static function remember_package($reply, $package)
    {
        self::$pending_checksum = null;
        $release = self::stored_release();
        if ($release !== null && is_string($package) && hash_equals($release['download_url'], $package)) {
            self::$pending_checksum = $release['sha256'];
        }

        return $reply;
    }

    /**
     * Refuse to unpack a downloaded release whose SHA-256 does not match.
     * Uses the pre_unzip_file filter (WordPress 6.4+); older WordPress
     * installs the HTTPS download without this extra check.
     *
     * @param  mixed  $result  Earlier result.
     * @param  string  $file  Downloaded ZIP path.
     * @return mixed
     */
    public static function verify_package($result, $file)
    {
        if (self::$pending_checksum === null) {
            return $result;
        }
        $expected = self::$pending_checksum;
        self::$pending_checksum = null;

        $actual = is_string($file) && is_readable($file) ? (string) hash_file('sha256', $file) : '';
        if (!hash_equals($expected, $actual)) {
            Logger::log('error', 'Refused a plugin update package with a mismatched checksum.');

            return new WP_Error('adoology_package_checksum', __('The downloaded Adoology for WooCommerce package failed its SHA-256 check. The update was not installed.', 'adoology-for-woocommerce'));
        }

        return $result;
    }

    /**
     * First admin load of a new version: report it to Adoology once, in the
     * background. Sites without admin traffic report from the hourly check.
     */
    public static function detect_version_change()
    {
        if ((string) Options::get(self::INSTALLED_OPTION, '') === ADOOLOGY_VERSION) {
            return;
        }
        Options::update(self::INSTALLED_OPTION, ADOOLOGY_VERSION);
        if (Connection::is_connected() && !wp_next_scheduled(self::REPORT_HOOK)) {
            wp_schedule_single_event(time(), self::REPORT_HOOK);
        }
    }

    /**
     * Retry an unreported version from the existing hourly connection check.
     */
    public static function report_if_needed()
    {
        if (Connection::is_connected() && (string) Options::get(self::REPORTED_OPTION, '') !== ADOOLOGY_VERSION) {
            self::report_version();
        }
    }

    /**
     * Tell Adoology which plugin version this site now runs.
     *
     * @return true|WP_Error
     */
    public static function report_version()
    {
        $connection_id = Connection::connection_id();
        if ($connection_id === '') {
            return new WP_Error('adoology_not_connected', __('Connect the store before reporting its plugin version.', 'adoology-for-woocommerce'));
        }

        $previous = (string) Options::get(self::REPORTED_OPTION, '');
        if ($previous === ADOOLOGY_VERSION) {
            return true;
        }

        $result = ApiClient::report_plugin_version($connection_id, [
            'plugin_version' => ADOOLOGY_VERSION,
            'previous_version' => $previous !== '' ? $previous : null,
            'wp_version' => (string) get_bloginfo('version'),
            'php_version' => PHP_VERSION,
        ]);
        if (is_wp_error($result)) {
            return $result;
        }

        Options::update(self::REPORTED_OPTION, ADOOLOGY_VERSION);
        $release = self::stored_release();
        if ($release !== null && !version_compare($release['version'], ADOOLOGY_VERSION, '>')) {
            Options::delete(self::RELEASE_OPTION);
        }

        return true;
    }

    /**
     * Plugin basename, e.g. adoology-for-woocommerce/adoology-connector.php.
     *
     * @return string
     */
    public static function basename()
    {
        return plugin_basename(ADOOLOGY_PLUGIN_FILE);
    }

    /**
     * Plugin directory slug.
     *
     * @return string
     */
    public static function slug()
    {
        $directory = dirname(self::basename());

        return $directory === '.' ? 'adoology-for-woocommerce' : $directory;
    }
}
