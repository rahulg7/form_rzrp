<?php

if (!defined('ABSPATH')) {
    exit;
}

final class CVA_Plugin
{
    const OPTION_FIELDS = 'cva_fields';
    const OPTION_SETTINGS = 'cva_settings';

    private static $instance;
    private $table;

    public static function instance()
    {
        if (!self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public static function activate()
    {
        global $wpdb;

        $table = $wpdb->prefix . 'cva_applications';
        $charset = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            application_id varchar(40) NOT NULL,
            email varchar(190) NOT NULL,
            passport_hash char(64) NOT NULL DEFAULT '',
            status varchar(32) NOT NULL DEFAULT 'submitted',
            payment_id varchar(100) NOT NULL,
            fields_data longtext NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY application_id (application_id),
            KEY email (email),
            KEY passport_hash (passport_hash),
            KEY status (status)
        ) {$charset};");

        if (!get_option(self::OPTION_FIELDS)) {
            update_option(self::OPTION_FIELDS, self::default_fields());
        }
        if (!get_option(self::OPTION_SETTINGS)) {
            update_option(self::OPTION_SETTINGS, array(
                'amount' => '1000.00',
                'currency' => 'INR',
                'mode' => 'test',
                'test_key_id' => '',
                'test_key_secret' => '',
                'live_key_id' => '',
                'live_key_secret' => '',
                'success_redirect_url' => '',
                'failure_redirect_url' => '',
            ));
        }

        self::protect_private_uploads();
    }

    public static function default_fields()
    {
        return array(
            array('label' => 'First name', 'slug' => 'first-name', 'type' => 'text', 'required' => 1, 'options' => ''),
            array('label' => 'Last name', 'slug' => 'last-name', 'type' => 'text', 'required' => 1, 'options' => ''),
            array('label' => 'Email address', 'slug' => 'email', 'type' => 'email', 'required' => 1, 'options' => ''),
            array('label' => 'Phone number', 'slug' => 'phone', 'type' => 'phone', 'required' => 1, 'options' => '', 'max_digits' => 25),
            array('label' => 'Passport number', 'slug' => 'passport-number', 'type' => 'text', 'required' => 1, 'options' => ''),
            array('label' => 'Date of birth', 'slug' => 'date-of-birth', 'type' => 'date', 'required' => 1, 'options' => ''),
            array('label' => 'Travel date', 'slug' => 'travel-date', 'type' => 'date', 'required' => 1, 'options' => ''),
            array('label' => 'Visa category', 'slug' => 'visa-category', 'type' => 'select', 'required' => 1, 'options' => "Tourist\nBusiness\nStudent\nOther"),
            array('label' => 'Supporting documents', 'slug' => 'documents', 'type' => 'file', 'required' => 1, 'options' => ''),
        );
    }

    private function __construct()
    {
        global $wpdb;
        $this->table = $wpdb->prefix . 'cva_applications';

        add_action('admin_menu', array($this, 'admin_menu'));
        add_action('admin_enqueue_scripts', array($this, 'admin_assets'));
        add_action('admin_post_cva_save_settings', array($this, 'save_settings'));
        add_action('admin_post_cva_update_status', array($this, 'update_status'));
        add_action('admin_post_cva_download_file', array($this, 'download_file'));
        add_action('cva_cleanup_private_draft', array($this, 'cleanup_private_draft'));
        add_action('rest_api_init', array($this, 'register_routes'));
        add_filter('rest_authentication_errors', array($this, 'bypass_cva_cookie_auth'), 10);
        add_shortcode('crown_visa_application', array($this, 'application_shortcode'));
        add_shortcode('crown_visa_status', array($this, 'status_shortcode'));
        add_shortcode('custom_form_rzr_application', array($this, 'application_shortcode'));
        add_shortcode('custom_form_rzr_status', array($this, 'status_shortcode'));
    }

    public function admin_menu()
    {
        add_menu_page(
            __('Visa Applications', 'custom-form-rzr-application'),
            __('Visa Applications', 'custom-form-rzr-application'),
            'manage_options',
            'cva-applications',
            array($this, 'applications_page'),
            'dashicons-forms'
        );
        add_submenu_page('cva-applications', __('Applications', 'custom-form-rzr-application'), __('Applications', 'custom-form-rzr-application'), 'manage_options', 'cva-applications', array($this, 'applications_page'));
        add_submenu_page('cva-applications', __('Form and Payments', 'custom-form-rzr-application'), __('Form and Payments', 'custom-form-rzr-application'), 'manage_options', 'cva-settings', array($this, 'settings_page'));
    }

    public function admin_assets($hook)
    {
        if (strpos($hook, 'cva-settings') !== false) {
            wp_enqueue_script('cva-admin', CVA_URL . 'assets/admin.js', array(), CVA_VERSION, true);
        }
    }

    public function settings_page()
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $fields = $this->fields();
        $settings = $this->settings();
        ?>
        <div class="wrap cva-admin">
            <h1><?php esc_html_e('Visa application form and payments', 'custom-form-rzr-application'); ?></h1>
            <?php
            if (isset($_GET['cva_notice'])) {
                $notice = sanitize_key(wp_unslash($_GET['cva_notice']));
                $messages = array(
                    'saved' => __('Settings saved.', 'custom-form-rzr-application'),
                    'email_field' => __('The form must contain exactly one email field.', 'custom-form-rzr-application'),
                    'duplicate_field' => __('Each form field must have a unique name.', 'custom-form-rzr-application'),
                    'invalid_amount' => __('Enter a valid application fee greater than zero.', 'custom-form-rzr-application'),
                    'invalid_currency' => __('Enter a valid three-letter currency code.', 'custom-form-rzr-application'),
                    'invalid_prices' => __('Dropdown price overrides must match an option exactly and use a valid amount greater than zero.', 'custom-form-rzr-application'),
                    'invalid_options' => __('Dropdown options must be unique and cannot be blank.', 'custom-form-rzr-application'),
                    'multiple_priced_fields' => __('Only one dropdown field can control the application price.', 'custom-form-rzr-application'),
                    'invalid_redirect_url' => __('Enter valid redirect URLs on this site, or leave them blank.', 'custom-form-rzr-application'),
                    'invalid_phone_digits' => __('Phone field maximum digits must be a whole number between 6 and 25.', 'custom-form-rzr-application'),
                );
                if (isset($messages[$notice])) {
                    echo '<div class="notice ' . ($notice === 'saved' ? 'notice-success' : 'notice-error') . ' is-dismissible"><p>' . esc_html($messages[$notice]) . '</p></div>';
                }
            }
            ?>
            <p><?php esc_html_e('Add the shortcodes [custom_form_rzr_application] and [custom_form_rzr_status] to the pages where applicants should apply and check their status. The old [crown_visa_application] and [crown_visa_status] shortcodes remain supported.', 'custom-form-rzr-application'); ?></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="cva-settings-form">
                <input type="hidden" name="action" value="cva_save_settings">
                <?php wp_nonce_field('cva_save_settings'); ?>
                <h2><?php esc_html_e('Application fields', 'custom-form-rzr-application'); ?></h2>
                <p><?php esc_html_e('Use “passport” in a field label or name to enable passport-number status lookup. Phone fields accept digits only; set their maximum length to 6–25 digits. File uploads accept PDF, JPG, and PNG files up to 10 MB each. For one dropdown, you can optionally set total prices with one “Option = amount” entry per line; unmatched choices use the base application fee.', 'custom-form-rzr-application'); ?></p>
                <table class="widefat striped" id="cva-fields-table">
                    <thead><tr>
                        <th><?php esc_html_e('Label', 'custom-form-rzr-application'); ?></th>
                        <th><?php esc_html_e('Field name', 'custom-form-rzr-application'); ?></th>
                        <th><?php esc_html_e('Type', 'custom-form-rzr-application'); ?></th>
                        <th><?php esc_html_e('Options (one per line)', 'custom-form-rzr-application'); ?></th>
                        <th><?php esc_html_e('Price overrides (option = amount)', 'custom-form-rzr-application'); ?></th>
                        <th><?php esc_html_e('Phone max digits', 'custom-form-rzr-application'); ?></th>
                        <th><?php esc_html_e('Required', 'custom-form-rzr-application'); ?></th>
                        <th><?php esc_html_e('Order', 'custom-form-rzr-application'); ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($fields as $index => $field) : ?>
                        <?php $this->render_field_row($field, $index); ?>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <p><button type="button" class="button" id="cva-add-field"><?php esc_html_e('Add field', 'custom-form-rzr-application'); ?></button></p>

                <h2><?php esc_html_e('Razorpay', 'custom-form-rzr-application'); ?></h2>
                <table class="form-table"><tbody>
                    <tr><th><label for="cva-amount"><?php esc_html_e('Required application fee', 'custom-form-rzr-application'); ?></label></th>
                        <td><input id="cva-amount" name="settings[amount]" type="number" min="0.01" step="0.01" required value="<?php echo esc_attr($settings['amount']); ?>">
                        <input name="settings[currency]" type="text" maxlength="3" required value="<?php echo esc_attr($settings['currency']); ?>" aria-label="<?php esc_attr_e('Currency code', 'custom-form-rzr-application'); ?>"></td></tr>
                    <tr><th><?php esc_html_e('Razorpay mode', 'custom-form-rzr-application'); ?></th><td>
                        <label><input type="radio" name="settings[mode]" value="test" <?php checked($settings['mode'], 'test'); ?>> <?php esc_html_e('Test / sandbox', 'custom-form-rzr-application'); ?></label>
                        &nbsp; <label><input type="radio" name="settings[mode]" value="live" <?php checked($settings['mode'], 'live'); ?>> <?php esc_html_e('Live', 'custom-form-rzr-application'); ?></label>
                    </td></tr>
                    <?php foreach (array('test' => __('Test keys', 'custom-form-rzr-application'), 'live' => __('Live keys', 'custom-form-rzr-application')) as $mode => $heading) : ?>
                        <tr><th><?php echo esc_html($heading); ?></th><td>
                            <input type="password" autocomplete="new-password" name="settings[<?php echo esc_attr($mode); ?>_key_id]" placeholder="<?php echo esc_attr($settings[$mode . '_key_id'] ? __('Saved; leave blank to keep', 'custom-form-rzr-application') : __('Key ID', 'custom-form-rzr-application')); ?>" aria-label="<?php echo esc_attr($heading . ' key ID'); ?>">
                            <input type="password" autocomplete="new-password" name="settings[<?php echo esc_attr($mode); ?>_key_secret]" placeholder="<?php echo esc_attr($settings[$mode . '_key_secret'] ? __('Saved; leave blank to keep', 'custom-form-rzr-application') : __('Key secret', 'custom-form-rzr-application')); ?>" aria-label="<?php echo esc_attr($heading . ' key secret'); ?>">
                            <label><input type="checkbox" name="settings[clear_<?php echo esc_attr($mode); ?>]" value="1"> <?php esc_html_e('Clear these keys', 'custom-form-rzr-application'); ?></label>
                        </td></tr>
                    <?php endforeach; ?>
                    <tr><th><label for="cva-success-redirect"><?php esc_html_e('Payment success redirect URL', 'custom-form-rzr-application'); ?></label></th>
                        <td><input class="regular-text" id="cva-success-redirect" name="settings[success_redirect_url]" type="url" value="<?php echo esc_attr($settings['success_redirect_url']); ?>">
                        <p class="description"><?php esc_html_e('Optional. Applicants are redirected here after successful payment and application submission. Use a URL on this site.', 'custom-form-rzr-application'); ?></p></td></tr>
                    <tr><th><label for="cva-failure-redirect"><?php esc_html_e('Payment failure redirect URL', 'custom-form-rzr-application'); ?></label></th>
                        <td><input class="regular-text" id="cva-failure-redirect" name="settings[failure_redirect_url]" type="url" value="<?php echo esc_attr($settings['failure_redirect_url']); ?>">
                        <p class="description"><?php esc_html_e('Optional. Applicants are redirected here if payment fails or is cancelled. Use a URL on this site.', 'custom-form-rzr-application'); ?></p></td></tr>
                </tbody></table>
                <?php submit_button(__('Save form and payment settings', 'custom-form-rzr-application')); ?>
            </form>
        </div>
        <?php
    }

    private function render_field_row($field, $index)
    {
        $types = $this->field_types();
        $prefix = 'fields[' . (int) $index . ']';
        $max_digits = isset($field['max_digits']) ? (int) $field['max_digits'] : 25;
        if ($max_digits < 6 || $max_digits > 25) {
            $max_digits = 25;
        }
        ?>
        <tr class="cva-field-row">
            <td><input class="regular-text" data-key="label" name="<?php echo esc_attr($prefix); ?>[label]" value="<?php echo esc_attr($field['label']); ?>" required></td>
            <td><input data-key="slug" name="<?php echo esc_attr($prefix); ?>[slug]" value="<?php echo esc_attr($field['slug']); ?>" required pattern="[A-Za-z0-9_-]+"></td>
            <td><select data-key="type" name="<?php echo esc_attr($prefix); ?>[type]">
                <?php foreach ($types as $value => $label) : ?><option value="<?php echo esc_attr($value); ?>" <?php selected($field['type'], $value); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?>
            </select></td>
            <td><textarea data-key="options" name="<?php echo esc_attr($prefix); ?>[options]" rows="2"><?php echo esc_textarea($field['options']); ?></textarea></td>
            <td><textarea data-key="prices" name="<?php echo esc_attr($prefix); ?>[prices]" rows="2" placeholder="<?php esc_attr_e("Tourist = 1000\nBusiness = 2000", 'custom-form-rzr-application'); ?>"><?php echo esc_textarea($this->format_prices(isset($field['prices']) ? $field['prices'] : array())); ?></textarea></td>
            <td><input data-key="max_digits" type="number" min="6" max="25" step="1" value="<?php echo $field['type'] === 'phone' ? esc_attr($max_digits) : ''; ?>" aria-label="<?php esc_attr_e('Phone field maximum digits', 'custom-form-rzr-application'); ?>"></td>
            <td><input data-key="required" type="checkbox" name="<?php echo esc_attr($prefix); ?>[required]" value="1" <?php checked(!empty($field['required'])); ?> aria-label="<?php esc_attr_e('Required', 'custom-form-rzr-application'); ?>"></td>
            <td><button type="button" class="button cva-up" aria-label="<?php esc_attr_e('Move up', 'custom-form-rzr-application'); ?>">↑</button>
                <button type="button" class="button cva-down" aria-label="<?php esc_attr_e('Move down', 'custom-form-rzr-application'); ?>">↓</button>
                <button type="button" class="button-link-delete cva-remove"><?php esc_html_e('Remove', 'custom-form-rzr-application'); ?></button></td>
        </tr>
        <?php
    }

    private function format_prices($prices)
    {
        if (!is_array($prices)) {
            return '';
        }
        $lines = array();
        foreach ($prices as $option => $amount) {
            $lines[] = $option . ' = ' . $amount;
        }
        return implode("\n", $lines);
    }

    public function save_settings()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to manage visa applications.', 'custom-form-rzr-application'));
        }
        check_admin_referer('cva_save_settings');

        $raw_fields = isset($_POST['fields']) && is_array($_POST['fields']) ? wp_unslash($_POST['fields']) : array();
        $fields = array();
        $used_slugs = array();
        foreach ($raw_fields as $item) {
            if (!is_array($item) || empty($item['label']) || empty($item['slug']) || empty($item['type'])) {
                continue;
            }
            $type = sanitize_key($item['type']);
            if (!isset($this->field_types()[$type])) {
                continue;
            }
            $max_digits = 0;
            if ($type === 'phone') {
                $raw_max_digits = isset($item['max_digits']) ? $item['max_digits'] : '';
                if ($raw_max_digits === '') {
                    $max_digits = 25;
                } elseif (!is_scalar($raw_max_digits) || !preg_match('/^\d+$/', (string) $raw_max_digits) || (int) $raw_max_digits < 6 || (int) $raw_max_digits > 25) {
                    $this->redirect_admin('cva-settings', 'invalid_phone_digits');
                } else {
                    $max_digits = (int) $raw_max_digits;
                }
            }
            $slug = sanitize_title($item['slug']);
            if (!$slug || $type === 'email' && $slug !== 'email') {
                if ($type === 'email') {
                    $slug = 'email';
                } else {
                    continue;
                }
            }
            if (isset($used_slugs[$slug])) {
                $this->redirect_admin('cva-settings', 'duplicate_field');
            }
            $used_slugs[$slug] = true;
            $options = isset($item['options']) ? sanitize_textarea_field($item['options']) : '';
            if ($type === 'select') {
                $option_values = array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $options)), 'strlen');
                if (!$option_values || count($option_values) !== count(array_unique($option_values))) {
                    $this->redirect_admin('cva-settings', 'invalid_options');
                }
                $option_values = array_values($option_values);
                $options = implode("\n", $option_values);
            }
            $prices = array();
            $price_text = isset($item['prices']) ? sanitize_textarea_field($item['prices']) : '';
            if ($price_text !== '') {
                if ($type !== 'select') {
                    $this->redirect_admin('cva-settings', 'invalid_prices');
                }
                $option_values = preg_split('/\r\n|\r|\n/', $options);
                foreach (preg_split('/\r\n|\r|\n/', $price_text) as $price_line) {
                    if (trim($price_line) === '') {
                        continue;
                    }
                    $parts = explode('=', $price_line, 2);
                    if (count($parts) !== 2) {
                        $this->redirect_admin('cva-settings', 'invalid_prices');
                    }
                    $option = sanitize_text_field(trim($parts[0]));
                    $price = trim($parts[1]);
                    if (!$option || !in_array($option, $option_values, true) || isset($prices[$option]) || !preg_match('/^\d+(?:\.\d{1,2})?$/', $price) || (float) $price < 0.01) {
                        $this->redirect_admin('cva-settings', 'invalid_prices');
                    }
                    $prices[$option] = number_format((float) $price, 2, '.', '');
                }
            }
            $fields[] = array(
                'label' => sanitize_text_field($item['label']),
                'slug' => $slug,
                'type' => $type,
                'options' => $options,
                'prices' => $prices,
                'max_digits' => $max_digits,
                'required' => !empty($item['required']) ? 1 : 0,
            );
        }
        if (count(array_filter($fields, function ($field) { return $field['type'] === 'email'; })) !== 1) {
            $this->redirect_admin('cva-settings', 'email_field');
        }
        $priced_selects = count(array_filter($fields, function ($field) {
            return $field['type'] === 'select' && !empty($field['prices']);
        }));
        if ($priced_selects > 1) {
            $this->redirect_admin('cva-settings', 'multiple_priced_fields');
        }

        $current = $this->settings();
        $input = isset($_POST['settings']) && is_array($_POST['settings']) ? wp_unslash($_POST['settings']) : array();
        $amount = isset($input['amount']) ? filter_var($input['amount'], FILTER_VALIDATE_FLOAT) : false;
        if ($amount === false || $amount < 0.01) {
            $this->redirect_admin('cva-settings', 'invalid_amount');
        }
        $current['amount'] = number_format((float) $amount, 2, '.', '');
        $currency = isset($input['currency']) ? strtoupper(sanitize_text_field($input['currency'])) : '';
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            $this->redirect_admin('cva-settings', 'invalid_currency');
        }
        $current['currency'] = $currency;
        foreach (array('success_redirect_url', 'failure_redirect_url') as $redirect_setting) {
            $redirect_url = isset($input[$redirect_setting]) ? esc_url_raw(trim($input[$redirect_setting])) : '';
            if ($redirect_url !== '' && !wp_validate_redirect($redirect_url, '')) {
                $this->redirect_admin('cva-settings', 'invalid_redirect_url');
            }
            $current[$redirect_setting] = $redirect_url;
        }
        $current['mode'] = isset($input['mode']) && $input['mode'] === 'live' ? 'live' : 'test';
        foreach (array('test', 'live') as $mode) {
            if (!empty($input['clear_' . $mode])) {
                $current[$mode . '_key_id'] = '';
                $current[$mode . '_key_secret'] = '';
            } else {
                foreach (array('key_id', 'key_secret') as $key) {
                    $name = $mode . '_' . $key;
                    if (!empty($input[$name])) {
                        $current[$name] = sanitize_text_field($input[$name]);
                    }
                }
            }
        }
        update_option(self::OPTION_SETTINGS, $current);
        update_option(self::OPTION_FIELDS, $fields);
        $this->redirect_admin('cva-settings', 'saved');
    }

    private function redirect_admin($page, $notice)
    {
        wp_safe_redirect(add_query_arg(array('page' => $page, 'cva_notice' => $notice), admin_url('admin.php')));
        exit;
    }

    public function applications_page()
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        global $wpdb;
        $application_id = isset($_GET['application_id']) ? sanitize_text_field(wp_unslash($_GET['application_id'])) : '';
        echo '<div class="wrap"><h1>' . esc_html__('Visa applications', 'custom-form-rzr-application') . '</h1>';
        if ($application_id) {
            $application = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table} WHERE application_id = %s", $application_id), ARRAY_A);
            if (!$application) {
                echo '<p>' . esc_html__('Application not found.', 'custom-form-rzr-application') . '</p></div>';
                return;
            }
            if (isset($_GET['email_sent'])) {
                $email_notice = sanitize_key(wp_unslash($_GET['email_sent']));
                if ($email_notice === 'yes' || $email_notice === 'no') {
                    $email_message = $email_notice === 'yes'
                        ? __('Status updated and email has been sent to the applicant.', 'custom-form-rzr-application')
                        : __('Status updated, but the email could not be sent to the applicant.', 'custom-form-rzr-application');
                    echo '<div class="notice ' . ($email_notice === 'yes' ? 'notice-success' : 'notice-error') . ' is-dismissible"><p>' . esc_html($email_message) . '</p></div>';
                }
            }
            $data = json_decode($application['fields_data'], true);
            echo '<p><a href="' . esc_url(admin_url('admin.php?page=cva-applications')) . '">&larr; ' . esc_html__('All applications', 'custom-form-rzr-application') . '</a></p>';
            echo '<h2>' . esc_html($application['application_id']) . '</h2><p>' . esc_html(sprintf(__('Submitted: %s', 'custom-form-rzr-application'), $application['created_at'])) . '</p>';
            echo '<table class="widefat striped"><tbody>';
            foreach ($this->fields() as $field) {
                if (!array_key_exists($field['slug'], $data)) {
                    continue;
                }
                echo '<tr><th>' . esc_html($field['label']) . '</th><td>';
                $value = $data[$field['slug']];
                if (is_array($value) && isset($value['file'])) {
                    $url = wp_nonce_url(add_query_arg(array(
                        'action' => 'cva_download_file',
                        'application_id' => $application['application_id'],
                        'field' => $field['slug'],
                    ), admin_url('admin-post.php')), 'cva_download_' . $application['application_id'] . '_' . $field['slug']);
                    echo '<a href="' . esc_url($url) . '">' . esc_html($value['file']) . '</a>';
                } else {
                    echo nl2br(esc_html(is_array($value) ? implode(', ', $value) : (string) $value));
                }
                echo '</td></tr>';
            }
            echo '</tbody></table>';
            ?>
            <h2><?php esc_html_e('Update application status', 'custom-form-rzr-application'); ?></h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="cva_update_status">
                <input type="hidden" name="application_id" value="<?php echo esc_attr($application['application_id']); ?>">
                <?php wp_nonce_field('cva_update_status_' . $application['application_id']); ?>
                <select name="status">
                    <?php foreach ($this->statuses() as $status) : ?><option value="<?php echo esc_attr($status); ?>" <?php selected($application['status'], $status); ?>><?php echo esc_html(ucfirst(str_replace('_', ' ', $status))); ?></option><?php endforeach; ?>
                </select>
                <?php submit_button(__('Save status and notify applicant', 'custom-form-rzr-application'), 'primary', 'submit', false); ?>
            </form>
            <?php
        } else {
            $rows = $wpdb->get_results("SELECT application_id,email,status,created_at FROM {$this->table} ORDER BY created_at DESC LIMIT 200", ARRAY_A);
            if (!$rows) {
                echo '<p>' . esc_html__('No applications have been submitted yet.', 'custom-form-rzr-application') . '</p>';
            } else {
                echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Application ID', 'custom-form-rzr-application') . '</th><th>' . esc_html__('Email', 'custom-form-rzr-application') . '</th><th>' . esc_html__('Status', 'custom-form-rzr-application') . '</th><th>' . esc_html__('Submitted', 'custom-form-rzr-application') . '</th></tr></thead><tbody>';
                foreach ($rows as $row) {
                    $url = add_query_arg(array('page' => 'cva-applications', 'application_id' => $row['application_id']), admin_url('admin.php'));
                    echo '<tr><td><a href="' . esc_url($url) . '">' . esc_html($row['application_id']) . '</a></td><td>' . esc_html($row['email']) . '</td><td>' . esc_html(ucfirst(str_replace('_', ' ', $row['status']))) . '</td><td>' . esc_html($row['created_at']) . '</td></tr>';
                }
                echo '</tbody></table>';
            }
        }
        echo '</div>';
    }

    public function update_status()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to manage visa applications.', 'custom-form-rzr-application'));
        }
        $application_id = isset($_POST['application_id']) ? sanitize_text_field(wp_unslash($_POST['application_id'])) : '';
        check_admin_referer('cva_update_status_' . $application_id);
        $status = isset($_POST['status']) ? sanitize_key($_POST['status']) : '';
        if (!in_array($status, $this->statuses(), true)) {
            wp_die(esc_html__('Invalid application status.', 'custom-form-rzr-application'));
        }
        global $wpdb;
        $application = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table} WHERE application_id = %s", $application_id), ARRAY_A);
        if (!$application) {
            wp_die(esc_html__('Application not found.', 'custom-form-rzr-application'));
        }
        $wpdb->update($this->table, array('status' => $status, 'updated_at' => current_time('mysql', true)), array('application_id' => $application_id), array('%s', '%s'), array('%s'));
        $body = $this->email_summary($application_id, $status, json_decode($application['fields_data'], true));
        $email_sent = wp_mail($application['email'], sprintf(__('Visa application %s: %s', 'custom-form-rzr-application'), $application_id, ucfirst(str_replace('_', ' ', $status))), $body, array('Content-Type: text/plain; charset=UTF-8'));
        if (!$email_sent) {
            error_log('Custom Form RZR Application: status notification could not be sent for ' . $application_id);
        }
        wp_safe_redirect(add_query_arg(array('page' => 'cva-applications', 'application_id' => $application_id, 'email_sent' => $email_sent ? 'yes' : 'no'), admin_url('admin.php')));
        exit;
    }

    public function download_file()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to download application files.', 'custom-form-rzr-application'));
        }
        $application_id = isset($_GET['application_id']) ? sanitize_text_field(wp_unslash($_GET['application_id'])) : '';
        $field_slug = isset($_GET['field']) ? sanitize_title(wp_unslash($_GET['field'])) : '';
        check_admin_referer('cva_download_' . $application_id . '_' . $field_slug);
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT fields_data FROM {$this->table} WHERE application_id = %s", $application_id), ARRAY_A);
        $data = $row ? json_decode($row['fields_data'], true) : array();
        $file = isset($data[$field_slug]['file']) ? sanitize_file_name($data[$field_slug]['file']) : '';
        $path = self::private_directory() . '/' . $application_id . '/' . $file;
        if (!$file || !is_file($path) || strpos(realpath($path), realpath(self::private_directory())) !== 0) {
            wp_die(esc_html__('Application file not found.', 'custom-form-rzr-application'));
        }
        nocache_headers();
        header('Content-Type: ' . (function_exists('mime_content_type') ? mime_content_type($path) : 'application/octet-stream'));
        header('Content-Disposition: attachment; filename="' . rawurlencode($file) . '"');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }

    public function register_routes()
    {
        register_rest_route('cva/v1', '/order', array('methods' => 'POST', 'callback' => array($this, 'create_order'), 'permission_callback' => '__return_true'));
        register_rest_route('cva/v1', '/confirm', array('methods' => 'POST', 'callback' => array($this, 'confirm_payment'), 'permission_callback' => '__return_true'));
        register_rest_route('cva/v1', '/lookup', array('methods' => 'POST', 'callback' => array($this, 'lookup_application'), 'permission_callback' => '__return_true'));
    }

    public function bypass_cva_cookie_auth($result)
    {
        if (!empty($result) || empty($_SERVER['REQUEST_URI'])) {
            return $result;
        }
        $request_uri = rawurldecode(wp_unslash($_SERVER['REQUEST_URI']));
        if (strpos($request_uri, '/cva/v1/') !== false) {
            return true;
        }
        return $result;
    }

    public function application_shortcode()
    {
        $this->enqueue_assets();
        ob_start();
        ?>
        <form class="cva-application-form">
            <div class="cva-message" role="status" aria-live="polite"></div>
            <?php foreach ($this->fields() as $field) : ?>
                <label class="cva-field">
                    <span><?php echo esc_html($field['label']); ?><?php if (!empty($field['required'])) : ?> <span aria-hidden="true">*</span><?php endif; ?></span>
                    <?php $this->render_public_field($field); ?>
                </label>
            <?php endforeach; ?>
            <p class="cva-payment-note" data-currency="<?php echo esc_attr($this->settings()['currency']); ?>" data-base-amount="<?php echo esc_attr($this->settings()['amount']); ?>"><?php echo esc_html(sprintf(__('A required payment of %1$s %2$s will be collected securely by Razorpay.', 'custom-form-rzr-application'), $this->settings()['currency'], $this->settings()['amount'])); ?></p>
            <button type="submit"><?php esc_html_e('Continue to secure payment', 'custom-form-rzr-application'); ?></button>
        </form>
        <?php
        return ob_get_clean();
    }

    private function render_public_field($field)
    {
        $required = !empty($field['required']) ? ' required' : '';
        $name = 'fields[' . esc_attr($field['slug']) . ']';
        $id = 'cva-' . esc_attr($field['slug']);
        if ($field['type'] === 'textarea') {
            echo '<textarea id="' . $id . '" name="' . $name . '"' . $required . '></textarea>';
        } elseif ($field['type'] === 'select') {
            $price_attribute = !empty($field['prices']) ? ' data-prices="' . esc_attr(wp_json_encode($field['prices'])) . '"' : '';
            echo '<select id="' . $id . '" name="' . $name . '"' . $price_attribute . $required . '><option value="">' . esc_html__('Select an option', 'custom-form-rzr-application') . '</option>';
            foreach (preg_split('/\r\n|\r|\n/', $field['options']) as $option) {
                if ($option !== '') {
                    echo '<option value="' . esc_attr($option) . '">' . esc_html($option) . '</option>';
                }
            }
            echo '</select>';
        } elseif ($field['type'] === 'checkbox') {
            echo '<input id="' . $id . '" type="checkbox" name="' . $name . '" value="1"' . $required . '>';
        } elseif ($field['type'] === 'file') {
            echo '<input id="' . $id . '" type="file" name="' . $name . '" accept=".pdf,.jpg,.jpeg,.png" data-max-size="10485760"' . $required . '>';
            echo '<small>' . esc_html__('PDF, JPG, or PNG; maximum 10 MB.', 'custom-form-rzr-application') . '</small>';
        } else {
            if ($field['type'] === 'phone') {
                $max_digits = isset($field['max_digits']) ? (int) $field['max_digits'] : 25;
                if ($max_digits < 6 || $max_digits > 25) {
                    $max_digits = 25;
                }
                echo '<input id="' . $id . '" type="tel" inputmode="numeric" pattern="[0-9]{6,' . $max_digits . '}" minlength="6" maxlength="' . $max_digits . '" data-numeric-only="true" name="' . $name . '"' . $required . '>';
            } else {
                echo '<input id="' . $id . '" type="' . esc_attr($field['type']) . '" name="' . $name . '"' . ($field['type'] === 'number' ? ' step="any"' : '') . $required . '>';
            }
        }
    }

    public function status_shortcode()
    {
        $this->enqueue_assets();
        ob_start();
        ?>
        <form class="cva-status-form">
            <div class="cva-message" role="status" aria-live="polite"></div>
            <label class="cva-field"><span><?php esc_html_e('Application ID or passport number', 'custom-form-rzr-application'); ?></span><input name="identifier" required></label>
            <button type="submit"><?php esc_html_e('Check status', 'custom-form-rzr-application'); ?></button>
            <div class="cva-result" aria-live="polite"></div>
        </form>
        <?php
        return ob_get_clean();
    }

    private function enqueue_assets()
    {
        wp_enqueue_style('cva-application', CVA_URL . 'assets/application.css', array(), CVA_VERSION);
        wp_enqueue_script('cva-razorpay', 'https://checkout.razorpay.com/v1/checkout.js', array(), null, true);
        wp_enqueue_script('cva-application', CVA_URL . 'assets/application.js', array('cva-razorpay'), CVA_VERSION, true);
        $settings = $this->settings();
        $mode = $settings['mode'];
        wp_localize_script('cva-application', 'cvaConfig', array(
            'apiUrl' => esc_url_raw(rest_url('cva/v1/')),
            'nonce' => wp_create_nonce('wp_rest'),
            'keyId' => $settings[$mode . '_key_id'],
            'amount' => $settings['amount'],
            'currency' => $settings['currency'],
            'name' => get_bloginfo('name'),
            'successRedirectUrl' => $settings['success_redirect_url'],
            'failureRedirectUrl' => $settings['failure_redirect_url'],
        ));
    }

    public function create_order(WP_REST_Request $request)
    {
        $nonce = $this->verify_public_request($request);
        if (is_wp_error($nonce)) {
            return $nonce;
        }
        $settings = $this->settings();
        $mode = $settings['mode'];
        $key_id = $settings[$mode . '_key_id'];
        $secret = $settings[$mode . '_key_secret'];
        if (!$key_id || !$secret) {
            return new WP_Error('cva_missing_keys', __('Razorpay is not configured for the selected mode.', 'custom-form-rzr-application'), array('status' => 503));
        }
        $input = $request->get_param('fields');
        if (!is_array($input)) {
            return new WP_Error('cva_invalid_form', __('Please complete the application form.', 'custom-form-rzr-application'), array('status' => 400));
        }
        $fields = $this->validate_submission($input, $request->get_file_params());
        if (is_wp_error($fields)) {
            return $fields;
        }
        $amount = $this->application_amount($fields);
        $order = $this->razorpay_request('POST', '/orders', array(
            'amount' => (int) round($amount * 100),
            'currency' => $settings['currency'],
            'receipt' => 'cva_' . strtolower(wp_generate_password(18, false, false)),
            'notes' => array('plugin' => 'custom-form-rzr-application'),
        ), $key_id, $secret);
        if (is_wp_error($order)) {
            return $order;
        }
        if (empty($order['id'])) {
            return new WP_Error('cva_order_failed', __('Razorpay did not return a valid payment order.', 'custom-form-rzr-application'), array('status' => 502));
        }
        $token = wp_generate_password(48, false, false);
        set_transient('cva_draft_' . $token, array(
            'fields' => $fields,
            'order_id' => sanitize_text_field($order['id']),
            'amount' => (int) round($amount * 100),
            'currency' => $settings['currency'],
            'mode' => $mode,
        ), 2 * HOUR_IN_SECONDS);
        return rest_ensure_response(array('token' => $token, 'order_id' => $order['id'], 'key_id' => $key_id, 'amount' => $order['amount'], 'currency' => $order['currency']));
    }

    public function confirm_payment(WP_REST_Request $request)
    {
        $nonce = $this->verify_public_request($request);
        if (is_wp_error($nonce)) {
            return $nonce;
        }
        $token = sanitize_text_field((string) $request->get_param('token'));
        $draft = $token ? get_transient('cva_draft_' . $token) : false;
        if (!$draft) {
            return new WP_Error('cva_expired', __('This payment session expired. Please submit the form again.', 'custom-form-rzr-application'), array('status' => 400));
        }
        $payment_id = sanitize_text_field((string) $request->get_param('razorpay_payment_id'));
        $order_id = sanitize_text_field((string) $request->get_param('razorpay_order_id'));
        $signature = sanitize_text_field((string) $request->get_param('razorpay_signature'));
        $settings = $this->settings();
        $secret = $settings[$draft['mode'] . '_key_secret'];
        $expected = hash_hmac('sha256', $draft['order_id'] . '|' . $payment_id, $secret);
        if (!hash_equals($expected, $signature) || $order_id !== $draft['order_id'] || !$payment_id) {
            return new WP_Error('cva_payment_invalid', __('Payment verification failed. Please contact support if your account was charged.', 'custom-form-rzr-application'), array('status' => 400));
        }
        $payment = $this->razorpay_request('GET', '/payments/' . rawurlencode($payment_id), null, $settings[$draft['mode'] . '_key_id'], $secret);
        if (is_wp_error($payment)) {
            return $payment;
        }
        if (empty($payment['order_id']) || $payment['order_id'] !== $draft['order_id']) {
            return new WP_Error('cva_payment_mismatch', __('Payment does not match the application order.', 'custom-form-rzr-application'), array('status' => 400));
        }
        if (isset($payment['status']) && $payment['status'] === 'authorized') {
            $payment = $this->razorpay_request('POST', '/payments/' . rawurlencode($payment_id) . '/capture', array('amount' => $draft['amount'], 'currency' => $draft['currency']), $settings[$draft['mode'] . '_key_id'], $secret);
            if (is_wp_error($payment)) {
                return $payment;
            }
        }
        if (empty($payment['status']) || $payment['status'] !== 'captured' || (int) $payment['amount'] !== $draft['amount'] || $payment['currency'] !== $draft['currency']) {
            return new WP_Error('cva_payment_uncaptured', __('The payment has not been captured. Please contact support if your account was charged.', 'custom-form-rzr-application'), array('status' => 402));
        }

        global $wpdb;
        $pending_application_id = 'PENDING-' . strtoupper(wp_generate_password(24, false, false));
        $email = sanitize_email($draft['fields']['email']);
        $passport = $this->passport_value($draft['fields']);
        $now = current_time('mysql', true);
        $inserted = $wpdb->insert($this->table, array(
            'application_id' => $pending_application_id,
            'email' => $email,
            'passport_hash' => $passport ? hash_hmac('sha256', $passport, wp_salt('auth')) : '',
            'status' => 'submitted',
            'payment_id' => $payment_id,
            'fields_data' => wp_json_encode($draft['fields']),
            'created_at' => $now,
            'updated_at' => $now,
        ), array('%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s'));
        if (!$inserted) {
            return new WP_Error('cva_save_failed', __('Payment succeeded, but the application could not be saved. Please contact support with your Razorpay payment ID.', 'custom-form-rzr-application'), array('status' => 500));
        }
        $record_id = (int) $wpdb->insert_id;
        $application_id = sprintf('AP%05d', $record_id);
        $updated = $wpdb->update(
            $this->table,
            array('application_id' => $application_id),
            array('id' => $record_id),
            array('%s'),
            array('%d')
        );
        if ($updated !== 1) {
            $wpdb->delete($this->table, array('id' => $record_id), array('%d'));
            return new WP_Error('cva_save_failed', __('Payment succeeded, but the application number could not be assigned. Please contact support with your Razorpay payment ID.', 'custom-form-rzr-application'), array('status' => 500));
        }
        delete_transient('cva_draft_' . $token);
        $documents_saved = self::move_application_files($application_id, $draft['fields']);
        $sent = wp_mail($email, sprintf(__('Visa application received: %s', 'custom-form-rzr-application'), $application_id), $this->email_summary($application_id, 'submitted', $draft['fields']), array('Content-Type: text/plain; charset=UTF-8'));
        if (!$sent) {
            error_log('Custom Form RZR Application: receipt email could not be sent for ' . $application_id);
        }
        return rest_ensure_response(array('application_id' => $application_id, 'email_sent' => (bool) $sent, 'documents_saved' => $documents_saved));
    }

    public function lookup_application(WP_REST_Request $request)
    {
        $nonce = $this->verify_public_request($request);
        if (is_wp_error($nonce)) {
            return $nonce;
        }
        $identifier = sanitize_text_field((string) $request->get_param('identifier'));
        if (!$identifier) {
            return new WP_Error('cva_lookup_invalid', __('Enter an application ID or passport number.', 'custom-form-rzr-application'), array('status' => 400));
        }
        global $wpdb;
        $passport_hash = hash_hmac('sha256', $this->normalize_passport($identifier), wp_salt('auth'));
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT application_id,status,fields_data,created_at FROM {$this->table} WHERE application_id = %s OR passport_hash = %s ORDER BY created_at DESC LIMIT 1",
            $identifier,
            $passport_hash
        ), ARRAY_A);
        if (!$row) {
            return new WP_Error('cva_not_found', __('No application matched that ID or passport number.', 'custom-form-rzr-application'), array('status' => 404));
        }
        $response = array('application_id' => $row['application_id'], 'status' => $row['status'], 'created_at' => $row['created_at']);
        if ($row['status'] === 'approved') {
            $response['details'] = $this->display_data(json_decode($row['fields_data'], true));
        }
        return rest_ensure_response($response);
    }

    private function verify_public_request($request)
    {
        $nonce = $request->get_header('X-WP-Nonce');
        if (!$nonce || !wp_verify_nonce($nonce, 'wp_rest')) {
            return new WP_Error('cva_invalid_nonce', __('Please refresh the page and try again.', 'custom-form-rzr-application'), array('status' => 403));
        }
        return true;
    }

    private function validate_submission($input, $files)
    {
        $result = array();
        foreach ($this->fields() as $field) {
            $slug = $field['slug'];
            $value = isset($input[$slug]) ? $input[$slug] : null;
            if ($field['type'] === 'file') {
                $uploaded = null;
                if (isset($files['fields'][$slug]) && is_array($files['fields'][$slug])) {
                    $uploaded = $files['fields'][$slug];
                } elseif (isset($files['fields']) && is_array($files['fields'])) {
                    $uploaded = array();
                    foreach (array('name', 'type', 'tmp_name', 'error', 'size') as $file_property) {
                        if (isset($files['fields'][$file_property]) && is_array($files['fields'][$file_property]) && array_key_exists($slug, $files['fields'][$file_property])) {
                            $uploaded[$file_property] = $files['fields'][$file_property][$slug];
                        }
                    }
                }
                if (!$uploaded || !isset($uploaded['error']) || $uploaded['error'] === UPLOAD_ERR_NO_FILE) {
                    if (!empty($field['required'])) {
                        return new WP_Error('cva_required', sprintf(__('%s is required.', 'custom-form-rzr-application'), $field['label']), array('status' => 400));
                    }
                    continue;
                }
                $file = $this->save_uploaded_file($uploaded);
                if (is_wp_error($file)) {
                    return $file;
                }
                $result[$slug] = array('file' => $file['name'], 'path' => $file['path']);
                continue;
            }
            if ($field['type'] === 'checkbox') {
                $value = !empty($value) ? '1' : '';
            } elseif (is_array($value)) {
                return new WP_Error('cva_invalid_field', __('Invalid form field value.', 'custom-form-rzr-application'), array('status' => 400));
            } else {
                $value = sanitize_textarea_field((string) $value);
            }
            if (!empty($field['required']) && $value === '') {
                return new WP_Error('cva_required', sprintf(__('%s is required.', 'custom-form-rzr-application'), $field['label']), array('status' => 400));
            }
            if ($field['type'] === 'email' && !is_email($value)) {
                return new WP_Error('cva_invalid_email', __('Enter a valid email address.', 'custom-form-rzr-application'), array('status' => 400));
            }
            if ($field['type'] === 'phone' && $value !== '') {
                $max_digits = isset($field['max_digits']) ? (int) $field['max_digits'] : 25;
                if ($max_digits < 6 || $max_digits > 25) {
                    $max_digits = 25;
                }
                if (!preg_match('/^[0-9]{6,' . $max_digits . '}$/', $value)) {
                    return new WP_Error('cva_invalid_phone', sprintf(__('Enter a phone number containing 6 to %d digits for %s.', 'custom-form-rzr-application'), $max_digits, $field['label']), array('status' => 400));
                }
            }
            if ($field['type'] === 'number' && $value !== '' && !is_numeric($value)) {
                return new WP_Error('cva_invalid_number', sprintf(__('%s must be a number.', 'custom-form-rzr-application'), $field['label']), array('status' => 400));
            }
            if ($field['type'] === 'select' && $value !== '' && !in_array($value, preg_split('/\r\n|\r|\n/', $field['options']), true)) {
                return new WP_Error('cva_invalid_option', __('Choose a valid option.', 'custom-form-rzr-application'), array('status' => 400));
            }
            if ($field['type'] === 'date' && $value !== '') {
                $date = DateTime::createFromFormat('Y-m-d', $value);
                if (!$date || $date->format('Y-m-d') !== $value) {
                    return new WP_Error('cva_invalid_date', __('Enter a valid date.', 'custom-form-rzr-application'), array('status' => 400));
                }
            }
            $result[$slug] = $value;
        }
        if (empty($result['email'])) {
            return new WP_Error('cva_email_required', __('An email field is required in the form configuration.', 'custom-form-rzr-application'), array('status' => 400));
        }
        return $result;
    }

    private function application_amount($values)
    {
        $settings = $this->settings();
        foreach ($this->fields() as $field) {
            if ($field['type'] === 'select' && !empty($field['prices']) && isset($values[$field['slug']], $field['prices'][$values[$field['slug']]])) {
                return (float) $field['prices'][$values[$field['slug']]];
            }
        }
        return (float) $settings['amount'];
    }

    private function save_uploaded_file($file)
    {
        if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK || empty($file['tmp_name']) || $file['size'] > 10 * MB_IN_BYTES) {
            return new WP_Error('cva_file_invalid', __('A document upload is invalid or exceeds 10 MB.', 'custom-form-rzr-application'), array('status' => 400));
        }
        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (in_array($extension, array('jpg', 'jpeg'), true)) {
            $image = wp_getimagesize($file['tmp_name']);
            $valid_type = is_array($image) && isset($image[2]) && $image[2] === IMAGETYPE_JPEG;
        } elseif ($extension === 'png') {
            $image = wp_getimagesize($file['tmp_name']);
            $valid_type = is_array($image) && isset($image[2]) && $image[2] === IMAGETYPE_PNG;
        } elseif ($extension === 'pdf') {
            $check = wp_check_filetype_and_ext($file['tmp_name'], $file['name'], array('pdf' => 'application/pdf'));
            $valid_type = !empty($check['type']) && $check['type'] === 'application/pdf';
        } else {
            $valid_type = false;
        }
        if (!$valid_type) {
            return new WP_Error('cva_file_type', __('Only PDF, JPG, and PNG documents are accepted.', 'custom-form-rzr-application'), array('status' => 400));
        }
        $token = wp_generate_password(32, false, false);
        $directory = self::private_directory() . '/draft-' . $token;
        if (!wp_mkdir_p($directory)) {
            return new WP_Error('cva_file_storage', __('The uploaded document could not be stored securely.', 'custom-form-rzr-application'), array('status' => 500));
        }
        wp_schedule_single_event(time() + 3 * HOUR_IN_SECONDS, 'cva_cleanup_private_draft', array(basename($directory)));
        self::protect_private_uploads();
        $filename = wp_unique_filename($directory, sanitize_file_name($file['name']));
        $target = trailingslashit($directory) . $filename;
        if (!move_uploaded_file($file['tmp_name'], $target)) {
            return new WP_Error('cva_file_storage', __('The uploaded document could not be stored securely.', 'custom-form-rzr-application'), array('status' => 500));
        }
        return array('name' => $filename, 'path' => $target);
    }

    public function cleanup_private_draft($directory_name)
    {
        if (!is_string($directory_name) || !preg_match('/^draft-[A-Za-z0-9]+$/', $directory_name)) {
            return;
        }
        $directory = self::private_directory() . '/' . $directory_name;
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $path = $directory . '/' . $entry;
                if (is_file($path) && !is_link($path)) {
                    unlink($path);
                }
            }
        }
        rmdir($directory);
    }

    private static function move_application_files($application_id, &$fields)
    {
        $destination = self::private_directory() . '/' . $application_id;
        if (!wp_mkdir_p($destination)) {
            error_log('Custom Form RZR Application: secure document directory could not be created for ' . $application_id);
            return false;
        }
        $saved = true;
        foreach ($fields as &$value) {
            if (is_array($value) && !empty($value['path']) && is_file($value['path'])) {
                $source = $value['path'];
                $target = trailingslashit($destination) . sanitize_file_name($value['file']);
                if (rename($source, $target) || (copy($source, $target) && unlink($source))) {
                    $value['path'] = $target;
                    $draft_directory = dirname($source);
                    if (strpos(basename($draft_directory), 'draft-') === 0) {
                        @rmdir($draft_directory);
                    }
                } else {
                    $saved = false;
                    error_log('Custom Form RZR Application: uploaded document could not be moved for ' . $application_id);
                }
            }
        }
        unset($value);
        global $wpdb;
        $wpdb->update(self::table_name(), array('fields_data' => wp_json_encode($fields)), array('application_id' => $application_id), array('%s'), array('%s'));
        return $saved;
    }

    private static function table_name()
    {
        global $wpdb;
        return $wpdb->prefix . 'cva_applications';
    }

    private static function private_directory()
    {
        $parent = realpath(dirname(untrailingslashit(ABSPATH)));
        $document_root = isset($_SERVER['DOCUMENT_ROOT']) ? realpath(wp_unslash($_SERVER['DOCUMENT_ROOT'])) : false;
        $parent_normalized = $parent ? strtolower(str_replace('\\', '/', $parent)) : '';
        $root_normalized = $document_root ? strtolower(str_replace('\\', '/', $document_root)) : '';
        $is_outside_web_root = $parent_normalized && $root_normalized
            && strpos($parent_normalized . '/', trailingslashit($root_normalized)) !== 0;
        $outside_web_root = $parent ? trailingslashit($parent) . 'crown-visa-private' : '';
        if ($is_outside_web_root && ($outside_web_root && is_dir($outside_web_root) || is_writable($parent))) {
            return $outside_web_root;
        }
        $uploads = wp_upload_dir();
        return trailingslashit($uploads['basedir']) . 'crown-visa-private';
    }

    private static function protect_private_uploads()
    {
        $directory = self::private_directory();
        if (!wp_mkdir_p($directory)) {
            return;
        }
        $htaccess = trailingslashit($directory) . '.htaccess';
        if (!file_exists($htaccess)) {
            file_put_contents($htaccess, "Options -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        }
        $webconfig = trailingslashit($directory) . 'web.config';
        if (!file_exists($webconfig)) {
            file_put_contents($webconfig, '<configuration><system.webServer><directoryBrowse enabled="false" /><security><authorization><remove users="*" roles="" verbs="" /><add accessType="Deny" users="*" /></authorization></security></system.webServer></configuration>');
        }
        $index = trailingslashit($directory) . 'index.php';
        if (!file_exists($index)) {
            file_put_contents($index, "<?php\n// Silence is golden.\n");
        }
    }

    private function razorpay_request($method, $path, $body, $key_id, $secret)
    {
        $args = array(
            'method' => $method,
            'timeout' => 20,
            'headers' => array(
                'Authorization' => 'Basic ' . base64_encode($key_id . ':' . $secret),
                'Content-Type' => 'application/json',
            ),
        );
        if ($body !== null) {
            $args['body'] = wp_json_encode($body);
        }
        $response = wp_remote_request('https://api.razorpay.com/v1' . $path, $args);
        if (is_wp_error($response)) {
            return new WP_Error('cva_gateway_unavailable', __('Could not connect to Razorpay. Please try again.', 'custom-form-rzr-application'), array('status' => 502));
        }
        $status = wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if ($status < 200 || $status >= 300 || !is_array($data)) {
            error_log('Custom Form RZR Application: Razorpay API request failed with HTTP ' . (int) $status);
            return new WP_Error('cva_gateway_error', __('Razorpay could not process the payment request. Please try again or contact support.', 'custom-form-rzr-application'), array('status' => 502));
        }
        return $data;
    }

    private function display_data($data)
    {
        if (isset($data['full-name']) && !is_array($data['full-name'])) {
            $parts = preg_split('/\s+/', trim((string) $data['full-name']), 2);
            if (!isset($data['first-name'])) {
                $data['first-name'] = isset($parts[0]) ? $parts[0] : '';
            }
            if (!isset($data['last-name'])) {
                $data['last-name'] = isset($parts[1]) ? $parts[1] : '';
            }
        }
        $result = array();
        foreach ($this->fields() as $field) {
            if (!isset($data[$field['slug']])) {
                continue;
            }
            $value = $data[$field['slug']];
            $result[] = array(
                'label' => $field['label'],
                'value' => is_array($value) ? (isset($value['file']) ? $value['file'] : implode(', ', $value)) : (string) $value,
            );
        }
        return $result;
    }

    private function email_summary($application_id, $status, $data)
    {
        $lines = array(
            sprintf(__('Application ID: %s', 'custom-form-rzr-application'), $application_id),
            sprintf(__('Status: %s', 'custom-form-rzr-application'), ucfirst(str_replace('_', ' ', $status))),
            '',
            __('Application details:', 'custom-form-rzr-application'),
        );
        foreach ($this->display_data($data) as $item) {
            $lines[] = $item['label'] . ': ' . $item['value'];
        }
        return implode("\n", $lines);
    }

    private function passport_value($data)
    {
        foreach ($this->fields() as $field) {
            if (strpos(strtolower($field['slug'] . '-' . $field['label']), 'passport') !== false && !empty($data[$field['slug']]) && !is_array($data[$field['slug']])) {
                return $this->normalize_passport($data[$field['slug']]);
            }
        }
        return '';
    }

    private function normalize_passport($value)
    {
        return strtolower(preg_replace('/\s+/', '', trim((string) $value)));
    }

    private function fields()
    {
        $fields = get_option(self::OPTION_FIELDS, self::default_fields());
        if (!is_array($fields)) {
            return self::default_fields();
        }
        $has_first = false;
        $has_last = false;
        foreach ($fields as $field) {
            if (isset($field['slug'])) {
                $has_first = $has_first || $field['slug'] === 'first-name';
                $has_last = $has_last || $field['slug'] === 'last-name';
            }
        }
        $migrated = array();
        $changed = false;
        foreach ($fields as $field) {
            if (isset($field['slug']) && $field['slug'] === 'full-name') {
                $changed = true;
                $required = !empty($field['required']) ? 1 : 0;
                if (!$has_first) {
                    $migrated[] = array('label' => 'First name', 'slug' => 'first-name', 'type' => 'text', 'required' => $required, 'options' => '');
                    $has_first = true;
                }
                if (!$has_last) {
                    $migrated[] = array('label' => 'Last name', 'slug' => 'last-name', 'type' => 'text', 'required' => $required, 'options' => '');
                    $has_last = true;
                }
                continue;
            }
            $migrated[] = $field;
        }
        if ($changed) {
            update_option(self::OPTION_FIELDS, $migrated);
            return $migrated;
        }
        return $fields;
    }

    private function settings()
    {
        $settings = get_option(self::OPTION_SETTINGS, array());
        return wp_parse_args(is_array($settings) ? $settings : array(), array(
            'amount' => '1000.00', 'currency' => 'INR', 'mode' => 'test',
            'test_key_id' => '', 'test_key_secret' => '', 'live_key_id' => '', 'live_key_secret' => '',
            'success_redirect_url' => '', 'failure_redirect_url' => '',
        ));
    }

    private function field_types()
    {
        return array(
            'text' => __('Text', 'custom-form-rzr-application'),
            'textarea' => __('Long text', 'custom-form-rzr-application'),
            'email' => __('Email', 'custom-form-rzr-application'),
            'phone' => __('Phone', 'custom-form-rzr-application'),
            'number' => __('Number', 'custom-form-rzr-application'),
            'date' => __('Calendar / date', 'custom-form-rzr-application'),
            'select' => __('Dropdown', 'custom-form-rzr-application'),
            'checkbox' => __('Checkbox', 'custom-form-rzr-application'),
            'file' => __('File upload', 'custom-form-rzr-application'),
        );
    }

    private function statuses()
    {
        return array('submitted', 'under_review', 'additional_information_required', 'approved', 'rejected');
    }
}
