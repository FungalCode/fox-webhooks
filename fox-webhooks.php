<?php
/**
 * Plugin Name: Fox Webhooks
 * Description: Sendet Veranstaltungsanmeldungen, Formularübermittlungen und WooCommerce-Bestellungen an einen Webhook.
 * Version:     2.0
 * Author:      Fox Concepts und Samuel Lackner
 */

declare(strict_types=1);

namespace FoxConcepts\Webhooks;

if (!defined('ABSPATH')) {
    exit;
}

// ── Bootstrap ────────────────────────────────────────────────────────────────

add_action('plugins_loaded', [Plugin::class, 'init']);
register_activation_hook(__FILE__, [Plugin::class, 'activate']);
register_deactivation_hook(__FILE__, [Plugin::class, 'deactivate']);


// ── Config ───────────────────────────────────────────────────────────────────

final class Config
{
    private const OPTION_KEY = 'fox_webhooks_settings';

    private static array $defaults = [
        'webhook_url'    => '',
        'webhook_secret' => '',
        'enable_logging' => true,
        'enable_retry'   => true,
        'retry_count'    => 3,
    ];

    public static function get(string $key): mixed
    {
        $options = get_option(self::OPTION_KEY, []);
        $merged  = array_merge(self::$defaults, $options);
        return $merged[$key] ?? null;
    }

    public static function all(): array
    {
        return array_merge(self::$defaults, get_option(self::OPTION_KEY, []));
    }

    public static function save(array $data): void
    {
        $clean = [
            'webhook_url'    => esc_url_raw(trim($data['webhook_url'] ?? '')),
            'webhook_secret' => sanitize_text_field($data['webhook_secret'] ?? ''),
            'enable_logging' => !empty($data['enable_logging']),
            'enable_retry'   => !empty($data['enable_retry']),
            'retry_count'    => max(1, min(10, (int) ($data['retry_count'] ?? 3))),
        ];
        update_option(self::OPTION_KEY, $clean);
    }

    public static function defaults(): array
    {
        return self::$defaults;
    }
}


// ── Logger ───────────────────────────────────────────────────────────────────

final class Logger
{
    /**
     * Log file is stored outside the public web root in wp-content/fox-webhooks/,
     * which is created with a deny-all .htaccess on activation.
     */
    private static function logPath(): string
    {
        return WP_CONTENT_DIR . '/fox-webhooks/webhook.log';
    }

    public static function write(string $message): void
    {
        if (!Config::get('enable_logging')) {
            return;
        }

        $dir = dirname(self::logPath());
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
            self::protectDirectory($dir);
        }

        $entry = '[' . current_time('Y-m-d H:i:s') . '] ' . $message . PHP_EOL;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
        file_put_contents(self::logPath(), $entry, FILE_APPEND | LOCK_EX);
    }

    public static function read(int $lines = 100): string
    {
        $path = self::logPath();
        if (!file_exists($path)) {
            return '';
        }
        // Read last N lines without loading the whole file
        $file    = new \SplFileObject($path, 'r');
        $file->seek(PHP_INT_MAX);
        $total   = $file->key();
        $start   = max(0, $total - $lines);
        $file->seek($start);
        $output  = '';
        while (!$file->eof()) {
            $output .= $file->fgets();
        }
        return $output;
    }

    public static function clear(): void
    {
        $path = self::logPath();
        if (file_exists($path)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            file_put_contents($path, '');
        }
    }

    private static function protectDirectory(string $dir): void
    {
        $htaccess = $dir . '/.htaccess';
        if (!file_exists($htaccess)) {
            file_put_contents($htaccess, "Require all denied\n");
        }
        $index = $dir . '/index.php';
        if (!file_exists($index)) {
            file_put_contents($index, "<?php // silence\n");
        }
    }
}


// ── Webhook Sender ───────────────────────────────────────────────────────────

final class Sender
{
    public const RETRY_HOOK = 'fox_webhooks_retry';

    /**
     * Primary entry point: fire once immediately; on failure schedule retries
     * via WP-Cron (non-blocking, no sleep()).
     */
    public static function dispatch(string $source, array $data): void
    {
        $payload = self::buildPayload($source, $data);
        $success = self::send($payload);

        if (!$success && Config::get('enable_retry')) {
            $retryCount = (int) Config::get('retry_count');
            if ($retryCount > 1) {
                self::scheduleRetry($payload, 1, $retryCount);
            }
        }
    }

    /**
     * Called by WP-Cron for retry attempts.
     */
    public static function handleRetry(array $payload, int $attempt, int $maxAttempts): void
    {
        $success = self::send($payload);

        if (!$success && $attempt < $maxAttempts) {
            self::scheduleRetry($payload, $attempt + 1, $maxAttempts);
        } elseif (!$success) {
            Logger::write("Webhook permanently failed ({$payload['source']}) after {$attempt} attempts.");
        }
    }

    private static function buildPayload(string $source, array $data): array
    {
        return [
            'source'    => $source,
            'site_url'  => get_site_url(),
            'timestamp' => current_time('mysql'),
            'data'      => $data,
        ];
    }

    private static function send(array $payload): bool
    {
        $url = Config::get('webhook_url');
        if (empty($url)) {
            Logger::write('Webhook URL not configured.');
            return false;
        }

        $body      = wp_json_encode($payload);
        $signature = self::sign($body);

        $response = wp_remote_post($url, [
            'method'  => 'POST',
            'headers' => [
                'Content-Type'       => 'application/json',
                'X-Fox-Signature'    => 'sha256=' . $signature,
            ],
            'body'    => $body,
            'timeout' => 20,
        ]);

        if (is_wp_error($response)) {
            Logger::write("Webhook error ({$payload['source']}): " . $response->get_error_message());
            return false;
        }

        $code = wp_remote_retrieve_response_code($response);
        if ($code === 200) {
            Logger::write("Webhook OK ({$payload['source']}) → HTTP {$code}");
            return true;
        }

        Logger::write("Webhook failed ({$payload['source']}) → HTTP {$code}");
        return false;
    }

    public static function sendTest(): bool
    {
        return self::send([
            'event' => 'test',
            'time'  => time(),
        ]);
    }

    private static function sign(string $body): string
    {
        $secret = Config::get('webhook_secret');
        if (empty($secret)) {
            return '';
        }
        return hash_hmac('sha256', $body, $secret);
    }

    private static function scheduleRetry(array $payload, int $attempt, int $maxAttempts): void
    {
        // Exponential back-off: 30 s, 60 s, 120 s …
        $delay = 30 * (2 ** ($attempt - 1));
        wp_schedule_single_event(time() + $delay, self::RETRY_HOOK, [$payload, $attempt, $maxAttempts]);
    }
}


// ── Admin UI ─────────────────────────────────────────────────────────────────

final class AdminPage
{
    private const MENU_SLUG = 'fox-webhooks';
    private const NONCE     = 'fox_webhooks_nonce';

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'addMenu']);
        add_action('admin_post_fox_webhooks_save', [self::class, 'handleSave']);
        add_action('admin_post_fox_webhooks_clear_log', [self::class, 'handleClearLog']);
    }

    public static function addMenu(): void
    {
        add_options_page(
            'Fox Webhooks',
            'Fox Webhooks',
            'manage_options',
            self::MENU_SLUG,
            [self::class, 'render']
        );
    }

    public static function handleSave(): void
    {
        if (!current_user_can('manage_options') || !check_admin_referer(self::NONCE)) {
            wp_die('Unauthorized');
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        Config::save($_POST);
        wp_redirect(admin_url('options-general.php?page=' . self::MENU_SLUG . '&saved=1'));
        exit;
    }

    public static function handleClearLog(): void
    {
        if (!current_user_can('manage_options') || !check_admin_referer(self::NONCE)) {
            wp_die('Unauthorized');
        }
        Logger::clear();
        wp_redirect(admin_url('options-general.php?page=' . self::MENU_SLUG . '&cleared=1'));
        exit;
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $cfg     = Config::all();
        $saved   = isset($_GET['saved']);
        $cleared = isset($_GET['cleared']);
        $log     = Logger::read(150);
        $test_result = null;

        if (
            isset($_POST['fox_send_test']) &&
            isset($_POST['fox_webhook_test_nonce']) &&
            wp_verify_nonce($_POST['fox_webhook_test_nonce'], 'fox_webhook_test_action')
        ) {
            $test_result = \FoxConcepts\Webhooks\Sender::sendTest();
        }
        ?>
        <div class="wrap" style="max-width:860px">
            <h1>🦊 Fox Webhooks</h1>

            <?php if ($saved): ?>
                <div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>
            <?php elseif ($cleared): ?>
                <div class="notice notice-success is-dismissible"><p>Log cleared.</p></div>
            <?php endif; ?>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field(self::NONCE); ?>
                <input type="hidden" name="action" value="fox_webhooks_save">

                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="webhook_url">Webhook URL</label></th>
                        <td>
                            <input type="url" id="webhook_url" name="webhook_url"
                                   value="<?php echo esc_attr($cfg['webhook_url']); ?>"
                                   class="regular-text" placeholder="https://…" required>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="webhook_secret">Webhook Secret</label></th>
                        <td>
                            <input type="password" id="webhook_secret" name="webhook_secret"
                                   value="<?php echo esc_attr($cfg['webhook_secret']); ?>"
                                   class="regular-text" autocomplete="new-password">
                            <p class="description">Used for HMAC-SHA256 signature (<code>X-Fox-Signature</code> header). Leave blank to skip signing.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Options</th>
                        <td>
                            <label>
                                <input type="checkbox" name="enable_logging" value="1"
                                    <?php checked($cfg['enable_logging']); ?>>
                                Enable logging
                            </label><br>
                            <label>
                                <input type="checkbox" name="enable_retry" value="1"
                                    <?php checked($cfg['enable_retry']); ?>>
                                Enable retry on failure
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="retry_count">Max retry attempts</label></th>
                        <td>
                            <input type="number" id="retry_count" name="retry_count"
                                   value="<?php echo (int) $cfg['retry_count']; ?>"
                                   min="1" max="10" style="width:70px">
                            <p class="description">Retries use exponential back-off via WP-Cron (no blocking).</p>
                        </td>
                    </tr>
                </table>
                <?php submit_button('Save Settings'); ?>
            </form>
            <form method="post">
                <?php wp_nonce_field('fox_webhook_test_action', 'fox_webhook_test_nonce'); ?>

                <button type="submit" name="fox_send_test" class="button button-secondary">
                    Send Test Webhook
                </button>
            </form>
            <?php if ($test_result !== null): ?>
                <?php if ($test_result): ?>
                    <div class="notice notice-success is-dismissible">
                        <p>Test webhook sent successfully.</p>
                    </div>
                <?php else: ?>
                    <div class="notice notice-error is-dismissible">
                        <p>Test webhook failed.</p>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

            <hr>
            <h2>Log <span style="font-size:.8em;font-weight:400;color:#777">(last 150 lines)</span></h2>

            <?php if (empty(trim($log))): ?>
                <p style="color:#888"><em>Log is empty.</em></p>
            <?php else: ?>
                <pre style="background:#1e1e1e;color:#d4d4d4;padding:16px;border-radius:4px;
                            overflow-x:auto;font-size:12px;line-height:1.6;max-height:400px;
                            overflow-y:scroll"><?php echo esc_html($log); ?></pre>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                      style="margin-top:8px">
                    <?php wp_nonce_field(self::NONCE); ?>
                    <input type="hidden" name="action" value="fox_webhooks_clear_log">
                    <button type="submit" class="button button-secondary"
                            onclick="return confirm('Clear the log?')">Clear Log</button>
                </form>
            <?php endif; ?>
        </div>
        <?php
    }
}


// ── Hooks / Integrations ─────────────────────────────────────────────────────

final class Integrations
{
    public static function register(): void
    {
        // Action to log hooks for rtec, uncomment to enable
        /*add_action('all', function($hook) {
            if (str_starts_with($hook, 'rtec')) {
                Logger::write("RTEC hook fired: $hook");
            }
        });*/

        // TEC RSVP
        add_action('event_tickets_rsvp_tickets_generated', function ($order_id, $event_id, $tickets) {
            Logger::write("TEC RSVP hook fired! order_id={$order_id} event_id={$event_id}");
            Sender::dispatch('tec_rsvp', compact('order_id', 'event_id', 'tickets'));
        }, 10, 3);

        //! Disabled since not working, replaced by action below
        // Registrations for TEC / Roundup WP
        /*add_action('save_post', function ($post_id, $post, $update) {
            if ($update || !is_object($post)) {
                return;
            }
            $types = ['rtec_registration', 'tec_registration', 'event_registration'];
            if (in_array($post->post_type, $types, true)) {
                Sender::dispatch('rtec_registration', [
                    'registration_id' => $post_id,
                    'post_type'       => $post->post_type,
                    'title'           => $post->post_title,
                    'meta'            => get_post_meta($post_id),
                ]);
            }
        }, 10, 3);*/

        add_action('rtec_after_form_submission_success', function ($registration_group) {
            if (!is_object($registration_group)) return;

            $main_reg = method_exists($registration_group, 'get_main') ? $registration_group->get_main() : null;
            if (!$main_reg) return;

            try {
                $reflection = new \ReflectionClass($main_reg);

                // Helper to grab protected properties
                $get_protected = function($prop_name) use ($reflection, $main_reg) {
                    $prop = $reflection->getProperty($prop_name);
                    $prop->setAccessible(true);
                    return $prop->getValue($main_reg);
                };

                // 1. Grab the ID and the data arrays
                $registration_id = $get_protected('entry_id');
                $submission      = $get_protected('submission_data'); // Raw data (event_id, email, etc.)
                $entries         = $get_protected('entries_data');    // Formatted data (labels + values)

                // 2. Clean up the payload
                // We remove 'recaptcha' because it's a massive, useless string
                if (isset($submission['recaptcha'])) unset($submission['recaptcha']);
                if (isset($entries['entry_data_cache']['recaptcha'])) unset($entries['entry_data_cache']['recaptcha']);

                // 3. Dispatch
                Sender::dispatch('rtec_registration', [
                    'registration_id' => $registration_id,
                    'event_id'        => $submission['event_id'] ?? 'Unknown',
                    'customer_name'   => ($submission['first'] ?? '') . ' ' . ($submission['last'] ?? ''),
                    'customer_email'  => $submission['email'] ?? '',
                    'full_submission' => $submission,
                    'formatted_data'  => $entries['entry_data_cache'] ?? [],
                ]);

            } catch (\Throwable $e) {
                Logger::write("RTEC Webhook Error: " . $e->getMessage());
            }
        }, 10, 1);

        // Generic attendee fallback
        add_action('save_post', function ($post_id, $post, $update) {
            if ($update || !is_object($post)) {
                return;
            }
            if (str_contains($post->post_type, 'attendee')) {
                Sender::dispatch('generic_attendee', [
                    'post_id'   => $post_id,
                    'post_type' => $post->post_type,
                    'meta'      => get_post_meta($post_id),
                ]);
            }
        }, 10, 3);

        // Contact Form 7
        add_action('wpcf7_mail_sent', function ($contact_form) {
            $submission = \WPCF7_Submission::get_instance();
            if (!$submission) {
                return;
            }
            Sender::dispatch('cf7', $submission->get_posted_data());
        });

        // WPForms
        add_action('wpforms_process_complete', function ($fields, $entry, $form_data) {
            Sender::dispatch('wpforms', [
                'form_id'    => $form_data['id'],
                'form_title' => $form_data['settings']['form_title'],
                'fields'     => $fields,
            ]);
        }, 10, 3);

        // Cognito Forms
        add_action('cognito_forms_after_submission', function ($entry_data) {
            Sender::dispatch('cognito_forms', (array) $entry_data);
        });

        // Gravity Forms
        add_action('gform_after_submission', function ($entry, $form) {
            Sender::dispatch('gravity_forms', [
                'form_id'    => $form['id'],
                'form_title' => $form['title'],
                'entry'      => $entry,
            ]);
        }, 10, 2);

        // WooCommerce
        add_action('woocommerce_thankyou', function ($order_id) {
            if (!$order_id) {
                return;
            }
            $order = wc_get_order($order_id);
            if (!$order) {
                return;
            }
            $items = [];
            foreach ($order->get_items() as $item) {
                $items[] = [
                    'product_id' => $item->get_product_id(),
                    'name'       => $item->get_name(),
                    'qty'        => $item->get_quantity(),
                    'total'      => $item->get_total(),
                ];
            }
            Sender::dispatch('woocommerce_order', [
                'order_id' => $order->get_id(),
                'status'   => $order->get_status(),
                'total'    => $order->get_total(),
                'items'    => $items,
                'customer' => [
                    'name'  => $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
                    'email' => $order->get_billing_email(),
                ],
            ]);
        });
    }
}


// ── Plugin Bootstrap ─────────────────────────────────────────────────────────

final class Plugin
{
    public static function init(): void
    {
        Integrations::register();
        AdminPage::register();

        // WP-Cron handler for retries
        add_action(Sender::RETRY_HOOK, [Sender::class, 'handleRetry'], 10, 3);
    }

    public static function activate(): void
    {
        // Ensure log directory exists with protection from the moment of activation
        $dir = WP_CONTENT_DIR . '/fox-webhooks';
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        // .htaccess protection
        $htaccess = $dir . '/.htaccess';
        if (!file_exists($htaccess)) {
            file_put_contents($htaccess, "Require all denied\n");
        }
        if (!file_exists($dir . '/index.php')) {
            file_put_contents($dir . '/index.php', "<?php // silence\n");
        }
    }

    public static function deactivate(): void
    {
        // Remove any pending retry cron events
        $timestamp = wp_next_scheduled(Sender::RETRY_HOOK);
        while ($timestamp) {
            wp_unschedule_event($timestamp, Sender::RETRY_HOOK, []);
            $timestamp = wp_next_scheduled(Sender::RETRY_HOOK);
        }
    }
}
