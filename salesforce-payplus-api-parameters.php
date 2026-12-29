<?php
/*
Plugin Name: API Parameters (SalesForce + PayPlus)
Description: Unified admin settings page for Salesforce and PayPlus API parameters.
Version: 2.0
Author: Ofer Or
25-3-2026
*/

/* ------------------------------------------------------
 * 1. Create Settings Submenu Page
 * ------------------------------------------------------ */
add_action('admin_menu', 'api_params_create_settings_submenu');
function api_params_create_settings_submenu() {
    add_options_page(
        'SalesForce & PayPlus Parameters',
        'SalesForce & PayPlus Parameters',
        'manage_options',
        'api-parameters',
        'api_params_settings_page_html'
    );
}

/* ------------------------------------------------------
 * 2. Register Settings
 * ------------------------------------------------------ */
add_action('admin_init', 'api_params_register_settings');
function api_params_register_settings() {

    /* Salesforce */
    register_setting('api_params_settings_group', 'sf_client_id');
    register_setting('api_params_settings_group', 'sf_username');
    register_setting('api_params_settings_group', 'sf_handles_signups', [
        'sanitize_callback' => 'absint',
        'default'           => 0,
    ]);

    register_setting('api_params_settings_group', 'donation_queue_owner', [
        'sanitize_callback' => 'sanitize_email',
    ]);
    register_setting('api_params_settings_group', 'donation_queue_escalation', [
        'sanitize_callback' => 'sanitize_email',
    ]);

    register_setting('api_params_settings_group', 'sf_client_secret', [
        'sanitize_callback' => 'api_params_masked_password_sanitizer'
    ]);

    register_setting('api_params_settings_group', 'sf_password', [
        'sanitize_callback' => 'api_params_masked_password_sanitizer'
    ]);

    /* Salesforce External Client App (OAuth 2.0 client credentials) */
    register_setting('api_params_settings_group', 'sf_auth_method', [
        'sanitize_callback' => 'api_params_sanitize_sf_auth_method',
        'default'           => 'password',
    ]);
    register_setting('api_params_settings_group', 'sf_my_domain', [
        'sanitize_callback' => 'api_params_sanitize_sf_my_domain',
    ]);
    register_setting('api_params_settings_group', 'sf_eca_client_id', [
        'sanitize_callback' => 'sanitize_text_field',
    ]);
    register_setting('api_params_settings_group', 'sf_eca_client_secret', [
        'sanitize_callback' => 'api_params_masked_password_sanitizer'
    ]);

    /* PayPlus */
    register_setting('api_params_settings_group', 'pp_api_key');

    register_setting('api_params_settings_group', 'pp_secret_key', [
        'sanitize_callback' => 'api_params_masked_password_sanitizer'
    ]);

    register_setting('api_params_settings_group', 'pp_debug_level', [
        'sanitize_callback' => 'api_params_sanitize_debug_level',
        'default'           => 'none',
    ]);

    register_setting('api_params_settings_group', 'pp_payment_page_uid');
	
	register_setting('api_params_settings_group', 'pp_env_type', [
		'sanitize_callback' => 'api_params_sanitize_env_type',
		'default'           => 'testing',
	]);
}

/* ------------------------------------------------------
 * 3. Sanitizers
 * ------------------------------------------------------ */
function api_params_masked_password_sanitizer($value) {
    $mask = '**************';
    $option = str_replace('sanitize_option_', '', current_filter());

    if ($value === $mask || empty($value)) {
        return get_option($option);
    }
    return $value;
}

function api_params_sanitize_debug_level($value) {
    $allowed = ['none', 'debug', 'panic'];
    $value = strtolower(trim((string)$value));
    return in_array($value, $allowed, true) ? $value : 'none';
}

function api_params_sanitize_env_type($value) {
    $allowed = ['production', 'testing'];
    $value = strtolower(trim((string)$value));
    return in_array($value, $allowed, true) ? $value : 'testing';
}

function api_params_sanitize_sf_auth_method($value) {
    return $value === 'client_credentials' ? 'client_credentials' : 'password';
}

/**
 * Keeps only "https://<name>.my.salesforce.com" (or a sandbox's), because the
 * client secret is sent to this address. Anything else leaves the saved value.
 */
function api_params_sanitize_sf_my_domain($value) {
    $value = strtolower(trim((string) $value));
    if ($value === '') {
        return '';
    }
    $host = preg_replace('#^https://#', '', rtrim($value, '/'));

    if (!isSalesforceMyDomainHost($host)) {
        add_settings_error('sf_my_domain', 'sf_my_domain', 'The Salesforce My Domain address was not saved: it must look like https://name.my.salesforce.com');
        return get_option('sf_my_domain', '');
    }
    return 'https://' . $host;
}

function isSalesforceMyDomainHost($host): bool {
    return (bool) preg_match('/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.sandbox)?\.my\.salesforce\.com\z/', (string) $host);
}

/* ------------------------------------------------------
 * 3b. "Test connection" button: asks Salesforce for a token, sends no donor data
 * ------------------------------------------------------ */
add_action('admin_post_sf_test_connection', 'api_params_test_sf_connection');
function api_params_test_sf_connection() {
    if (!current_user_can('manage_options')) {
        wp_die('Not allowed', '', ['response' => 403]);
    }
    check_admin_referer('sf_test_connection');

    $method = isset($_POST['method']) && $_POST['method'] === 'client_credentials' ? 'client_credentials' : 'password';
    $error  = (new SalesForce())->testConnection($method);

    set_transient('sf_test_result_' . get_current_user_id(), ['method' => $method, 'error' => $error], MINUTE_IN_SECONDS);
    wp_safe_redirect(admin_url('options-general.php?page=api-parameters'));
    exit;
}

function api_params_render_sf_test() {
    $key    = 'sf_test_result_' . get_current_user_id();
    $result = get_transient($key);
    $labels = ['password' => 'Old connection', 'client_credentials' => 'New connection'];

    if (is_array($result)) {
        delete_transient($key);
        printf(
            '<div class="notice notice-%s"><p>%s</p></div>',
            $result['error'] === '' ? 'success' : 'error',
            esc_html($labels[$result['method']] . ': ' . ($result['error'] === '' ? 'Salesforce accepted the credentials.' : $result['error']))
        );
    }
    ?>
    <h2>Test the Salesforce connection</h2>
    <p class="description">Uses the saved values, so save first. No donation is sent.</p>
    <?php foreach (array_reverse($labels, true) as $method => $label) : ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block">
            <input type="hidden" name="action" value="sf_test_connection">
            <input type="hidden" name="method" value="<?php echo esc_attr($method); ?>">
            <?php wp_nonce_field('sf_test_connection'); ?>
            <?php submit_button('Test: ' . $label, 'secondary', 'submit', false); ?>
        </form>
    <?php endforeach;
}

/* ------------------------------------------------------
 * 4. Settings Page HTML
 * ------------------------------------------------------ */
function api_params_settings_page_html() {
    if (!current_user_can('manage_options')) {
        return;
    }

    $mask = '**************';
    ?>

    <style>
        /* Reduce vertical spacing between rows */
        .form-table th,
        .form-table td {
            padding-top: 4px !important;
            padding-bottom: 4px !important;
        }

        /* Reduce spacing above/below section titles */
        .wrap h2 {
            margin-top: 20px;
            margin-bottom: 10px;
        }

        /* Reduce spacing around <hr> */
        .wrap hr {
            margin: 15px 0;
        }
    </style>

    <div class="wrap">
        <h1>SalesForce & PayPlus Parameters</h1>

        <form method="post" action="options.php">
            <?php settings_fields('api_params_settings_group'); ?>

            <h2>SalesForce Parameters</h2>
            <table class="form-table">

                <tr>
                    <th><label for="sf_auth_method">Connection in use</label></th>
                    <td>
                        <?php $sf_method = getSalesforceAuthMethod(); ?>
                        <select id="sf_auth_method" name="sf_auth_method">
                            <option value="password" <?php selected($sf_method, 'password'); ?>>Old: username and password</option>
                            <option value="client_credentials" <?php selected($sf_method, 'client_credentials'); ?>>New: External Client App</option>
                        </select>
                        <p class="description">Salesforce stops accepting the old connection on 20 February 2027.</p>
                    </td>
                </tr>

                <tr>
                    <th><label for="sf_my_domain">New: My Domain address</label></th>
                    <td><input type="url" id="sf_my_domain" name="sf_my_domain" class="regular-text"
                               placeholder="https://name.my.salesforce.com"
                               value="<?php echo esc_attr(get_option('sf_my_domain', '')); ?>"></td>
                </tr>

                <tr>
                    <th><label for="sf_eca_client_id">New: Consumer Key</label></th>
                    <td><input type="text" id="sf_eca_client_id" name="sf_eca_client_id"
                               value="<?php echo esc_attr(get_option('sf_eca_client_id', '')); ?>"></td>
                </tr>

                <tr>
                    <th><label for="sf_eca_client_secret">New: Consumer Secret</label></th>
                    <td><input type="password" id="sf_eca_client_secret" name="sf_eca_client_secret"
                               value="<?php echo $mask; ?>" autocomplete="new-password"></td>
                </tr>

                <tr>
                    <th><label for="sf_client_id">Old: Client ID</label></th>
                    <td><input type="text" id="sf_client_id" name="sf_client_id"
                               value="<?php echo esc_attr(get_option('sf_client_id')); ?>"></td>
                </tr>

                <tr>
                    <th><label for="sf_client_secret">Old: Client Secret</label></th>
                    <td><input type="password" id="sf_client_secret" name="sf_client_secret"
                               value="<?php echo $mask; ?>" autocomplete="new-password"></td>
                </tr>

                <tr>
                    <th><label for="sf_username">Old: Username</label></th>
                    <td><input type="text" id="sf_username" name="sf_username"
                               value="<?php echo esc_attr(get_option('sf_username')); ?>"></td>
                </tr>

                <tr>
                    <th><label for="sf_password">Old: Password</label></th>
                    <td><input type="password" id="sf_password" name="sf_password"
                               value="<?php echo $mask; ?>" autocomplete="new-password"></td>
                </tr>

                <tr>
                    <th><label for="sf_handles_signups">Monthly sign-ups with no charge yet</label></th>
                    <td>
                        <input type="checkbox" id="sf_handles_signups" name="sf_handles_signups" value="1"
                               <?php checked((bool) get_option('sf_handles_signups', 0)); ?>>
                        <label for="sf_handles_signups">Salesforce is ready to receive them</label>
                        <p class="description">Tick only once the Salesforce changes are live. Unticked, these sign-ups reach Salesforce as leads and are listed on the donations page to record by hand.</p>
                    </td>
                </tr>

                <tr>
                    <th><label for="donation_queue_owner">Held donations: owner's email</label></th>
                    <td>
                        <input type="email" id="donation_queue_owner" name="donation_queue_owner"
                               value="<?php echo esc_attr(get_option('donation_queue_owner', '')); ?>">
                        <p class="description">Gets each hold as it happens, and a daily list while anything is waiting. Empty: the site admin email.</p>
                    </td>
                </tr>

                <tr>
                    <th><label for="donation_queue_escalation">Held donations: escalation email</label></th>
                    <td>
                        <input type="email" id="donation_queue_escalation" name="donation_queue_escalation"
                               value="<?php echo esc_attr(get_option('donation_queue_escalation', '')); ?>">
                        <p class="description">Also gets the daily list once a donation has waited <?php echo (int) GreenDonationPayments::QUEUE_ESCALATE_AFTER_DAYS; ?> days. Empty: the site admin email.</p>
                    </td>
                </tr>

            </table>

            <hr>

            <h2>PayPlus Parameters</h2>
            <table class="form-table">

                <tr>
                    <th><label for="pp_api_key">API Key</label></th>
                    <td><input type="text" id="pp_api_key" name="pp_api_key"
                               value="<?php echo esc_attr(get_option('pp_api_key')); ?>"></td>
                </tr>

                <tr>
                    <th><label for="pp_secret_key">Secret Key</label></th>
                    <td><input type="password" id="pp_secret_key" name="pp_secret_key"
                               value="<?php echo $mask; ?>" autocomplete="new-password"></td>
                </tr>

                <tr>
                    <th><label for="pp_payment_page_uid">Payment Page UID</label></th>
                    <td><input type="text" id="pp_payment_page_uid" name="pp_payment_page_uid"
                               value="<?php echo esc_attr(get_option('pp_payment_page_uid')); ?>"></td>
                </tr>

            </table>

            <hr>

            <h2>Other Parameters</h2>
            <table class="form-table">

				<tr>
					<th><label for="pp_env_type">Environment Type</label></th>
					<td>
						<?php $env = get_option('pp_env_type', 'testing'); ?>
						<select id="pp_env_type" name="pp_env_type">
							<option value="production" <?php selected($env, 'production'); ?>>Production</option>
							<option value="testing" <?php selected($env, 'testing'); ?>>Testing</option>
						</select>
					</td>
				</tr>

                <tr>
                    <th><label for="pp_debug_level">Debug Level</label></th>
                    <td>
                        <?php $pp_debug_level = get_option('pp_debug_level', 'none'); ?>
                        <select id="pp_debug_level" name="pp_debug_level">
                            <option value="none"  <?php selected($pp_debug_level, 'none'); ?>>None</option>
                            <option value="debug" <?php selected($pp_debug_level, 'debug'); ?>>Debug</option>
                            <option value="panic" <?php selected($pp_debug_level, 'panic'); ?>>Panic</option>
                        </select>
                    </td>
                </tr>

            </table>

            <?php submit_button(); ?>
        </form>

        <hr>
        <?php api_params_render_sf_test(); ?>
    </div>

    <?php
}


// ------------------------------------------------------
// 5. Helper functions
// ------------------------------------------------------
function getPayPlusParams() {
    return [
        'api_key'    => get_option('pp_api_key'),
        'secret_key' => get_option('pp_secret_key'),
    ];
}

function getDebugLevelParam() {
    $v = get_option('pp_debug_level', 'none');
    return in_array($v, array('none', 'debug', 'panic'), true) ? $v : 'none';
}

// NEW: Payment Page UID getter
function getPaymentPageUidParam() {
    return get_option('pp_payment_page_uid');
}

function getApiParamsEnvType() {
    $env = get_option('pp_env_type', 'testing');
    return $env === 'production' ? 'production' : 'testing';
}

function getPayPlusApiBaseUrl() {
    if (getApiParamsEnvType() === 'production') {
        return 'https://restapi.payplus.co.il/api/v1.0';
    }

    return 'https://restapidev.payplus.co.il/api/v1.0';
}

function getPayPlusCallbackUrl() {
    return esc_url_raw(home_url('/payplus-callback/'));
}

/**
 * Global logger used to replace legacy error_log(...) calls.
 *
 * Rules (based on pp_debug_level):
 * - level=panic -> log only when setting=panic
 * - level=debug -> log when setting=debug OR setting=panic
 * - level other -> always log
 *
 * @param string $level
 * @param mixed  $message
 */
function debug_log($level, $message) {
    $setting = getDebugLevelParam();
    $level_key = strtolower(is_string($level) ? sanitize_key($level) : '');

    $log_it = false;
    if ($level_key === 'panic') {
        $log_it = ($setting === 'panic');
    } elseif ($level_key === 'debug') {
        $log_it = ($setting === 'debug' || $setting === 'panic');
    } elseif ($level_key !== 'panic' && $level_key !== 'debug') {
        $log_it = true;
    }

    if ($log_it) {
        $line = is_string($message) ? $message : print_r($message, true);
        error_log($line . PHP_EOL);
    }
}


/**
 * Whether Salesforce has been taught the sign-up Case origin (see SalesForce.php)
 * and the Web_Event_Key__c field. Until it has, a sign-up with no charge yet can
 * only reach it as a lead.
 */
function salesforceHandlesSignups(): bool {
    return (bool) get_option('sf_handles_signups', 0);
}

/**
 * Who answers for the donations held for review, and who hears when they wait too long.
 */
function donationQueueOwner(): string {
    return get_option('donation_queue_owner') ?: get_option('admin_email');
}

function donationQueueEscalation(): string {
    return get_option('donation_queue_escalation') ?: get_option('admin_email');
}

function getSalesforceAuthMethod() {
    return api_params_sanitize_sf_auth_method(get_option('sf_auth_method', 'password'));
}

function getSalesforceParams($method = null) {
    if (($method ?? getSalesforceAuthMethod()) === 'client_credentials') {
        return [
            'grant_type'    => 'client_credentials',
            'client_id'     => get_option('sf_eca_client_id'),
            'client_secret' => get_option('sf_eca_client_secret'),
        ];
    }

    return [
        'grant_type'    => 'password',
        'client_id'     => get_option('sf_client_id'),
        'client_secret' => get_option('sf_client_secret'),
        'username'      => get_option('sf_username'),
        'password'      => get_option('sf_password'),
    ];
}

function getSalesforceEnvType() {
    return getApiParamsEnvType();
}

// The live site's host. Staging and development are www-stage and www-dev.
const SALESFORCE_LIVE_HOST = 'www.greenpeace.org';

/**
 * Staging and development receive a copy of the live database, Environment Type and
 * credentials included. So "production" is believed only at the live site's address.
 */
function isCopyOfLiveSite(): bool {
    return getSalesforceEnvType() === 'production'
        && strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST)) !== SALESFORCE_LIVE_HOST;
}
