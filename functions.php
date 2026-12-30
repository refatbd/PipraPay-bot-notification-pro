<?php
if (!defined('pp_allowed_access')) {
    die('Direct access not allowed');
}

// Hooks
add_action('pp_transaction_ipn', 'telegram_bot_notification_pro_transaction_admin_ipn');
add_action('pp_invoice_ipn', 'telegram_bot_notification_pro_invoice_admin_ipn');

// --- Constants for Update Process ---
define('TGNP_CURRENT_VERSION', '2.2.3');
define('TGNP_GITHUB_REPO', 'refatbd/PipraPay-bot-notification-pro');
define('TGNP_REFAT_SERVER_URL', 'https://wordpress.refat.ovh/api/update.php');
define('TGNP_PLUGIN_SLUG', 'telegram-bot-notification-pro');

// --- Security & Networking Helpers ---

function tgnp_require_admin_request() {
    global $global_user_login, $global_auth_via_cookie;

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo json_encode(['status' => false, 'message' => 'Method not allowed.']);
        exit();
    }

    if (!isset($global_user_login) || $global_user_login !== true || ($global_auth_via_cookie ?? false) !== true) {
        http_response_code(401);
        echo json_encode(['status' => false, 'message' => 'Unauthorized access.']);
        exit();
    }

    if (function_exists('pp_is_2fa_enabled') && pp_is_2fa_enabled() && function_exists('pp_is_2fa_verified') && !pp_is_2fa_verified()) {
        http_response_code(403);
        echo json_encode(['status' => false, 'message' => 'Two-factor authentication required.']);
        exit();
    }

    if (function_exists('pp_verify_csrf_request') && !pp_verify_csrf_request()) {
        http_response_code(403);
        echo json_encode(['status' => false, 'message' => 'Invalid CSRF token.']);
        exit();
    }
}

function tgnp_is_allowed_update_url($url) {
    $url = trim((string)$url);
    if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
        return false;
    }
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return false;
    }
    if (strtolower($parts['scheme'] ?? '') !== 'https') {
        return false;
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        return false;
    }
    if (isset($parts['port']) && (int)$parts['port'] !== 443) {
        return false;
    }
    $host = strtolower($parts['host'] ?? '');
    $path = (string)($parts['path'] ?? '');
    $repo = TGNP_GITHUB_REPO;

    if ($host === 'github.com' && strpos($path, "/{$repo}/releases/download/") === 0) {
        return true;
    }
    if ($host === 'api.github.com' && strpos($path, "/repos/{$repo}/zipball") === 0) {
        return true;
    }
    if ($host === 'codeload.github.com' && strpos($path, "/{$repo}/") === 0) {
        return true;
    }
    if ($host === 'objects.githubusercontent.com') {
        return true;
    }
    if ($host === 'wordpress.refat.ovh') {
        return true;
    }
    return false;
}

/**
 * Resolve host to public-only IPv4/IPv6 addresses (fail-closed against SSRF & DNS rebinding).
 * Returns array of validated IP strings, or [] if unsafe/unresolvable.
 */
function tgnp_resolve_public_ips($host) {
    $host = strtolower(trim((string)$host, '[]'));
    if ($host === '' || $host === 'localhost' || substr($host, -6) === '.local' || substr($host, -10) === '.localhost') {
        return [];
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) ? [$host] : [];
    }
    $ips = [];
    if (function_exists('dns_get_record')) {
        $records_a = @dns_get_record($host, DNS_A);
        if (is_array($records_a)) {
            foreach ($records_a as $rec) {
                if (!empty($rec['ip'])) $ips[] = (string)$rec['ip'];
            }
        }
        $records_aaaa = @dns_get_record($host, DNS_AAAA);
        if (is_array($records_aaaa)) {
            foreach ($records_aaaa as $rec) {
                if (!empty($rec['ipv6'])) $ips[] = (string)$rec['ipv6'];
            }
        }
    }
    if (empty($ips)) {
        $fallback = @gethostbynamel($host);
        if (is_array($fallback)) {
            $ips = $fallback;
        }
    }
    $ips = array_values(array_unique($ips));
    if (empty($ips)) {
        return []; // Fail-closed when DNS cannot be resolved
    }
    foreach ($ips as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return []; // Fail-closed if ANY resolved record is private/reserved
        }
    }
    return $ips;
}

function tgnp_is_safe_remote_endpoint_url($url) {
    $url = trim((string)$url);
    if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
        return false;
    }
    $parts = parse_url($url);
    if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https') {
        return false;
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        return false;
    }
    if (isset($parts['port']) && (int)$parts['port'] !== 443) {
        return false;
    }
    $host = strtolower(trim((string)($parts['host'] ?? ''), '[]'));
    return !empty(tgnp_resolve_public_ips($host));
}

function tgnp_escape_markdown($text) {
    return preg_replace('/([_*`\[\]\\])/', '\\\\$1', (string)$text);
}

function tgnp_check_and_store_nonce($signature) {
    $dir = tgnp_get_backup_dir();
    $file = $dir . 'tgnp-nonces.json';
    $fp = @fopen($file, 'cb+');
    if (!$fp) {
        return true; // Do not hard-block if disk is read-only, timestamp window still applies
    }
    @flock($fp, LOCK_EX);
    $raw = stream_get_contents($fp);
    $cache = json_decode((string)$raw, true);
    if (!is_array($cache)) {
        $cache = [];
    }
    $now = time();
    foreach ($cache as $k => $exp) {
        if ((int)$exp < $now) {
            unset($cache[$k]);
        }
    }
    $hash = hash('sha256', (string)$signature);
    if (isset($cache[$hash])) {
        @flock($fp, LOCK_UN);
        @fclose($fp);
        return false; // Replay detected
    }
    $cache[$hash] = $now + 600;
    if (count($cache) > 2000) {
        $cache = array_slice($cache, -1000, null, true);
    }
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($cache));
    @flock($fp, LOCK_UN);
    @fclose($fp);
    return true;
}

function tgnp_format_safe_changelog($raw_text) {
    $safe = htmlspecialchars((string)$raw_text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safe = preg_replace('/^### (.*)$/m', '<h5>$1</h5>', $safe);
    $safe = preg_replace('/\*\*(.*?)\*\*/', '<strong>$1</strong>', $safe);
    $safe = preg_replace('/^[-*]\s+(.*)$/m', '<li>$1</li>', $safe);
    $safe = nl2br($safe);
    return str_replace(['<li><br />', '</h5><br />'], ['<li>', '</h5>'], $safe);
}

function tgnp_sign_payload($payload, $secret) {
    if (!is_array($payload)) {
        $payload = [];
    }
    ksort($payload);
    return hash_hmac('sha256', json_encode($payload), (string)$secret);
}

function tgnp_verify_signature($payload, $signature, $secret) {
    if (!is_array($payload) || !is_string($signature) || $signature === '' || !is_string($secret) || strlen($secret) < 32) {
        return false;
    }
    // Mandatory timestamp within +/- 300s to prevent replay attacks
    if (!isset($payload['timestamp']) || !is_numeric($payload['timestamp'])) {
        return false;
    }
    $ts = (int)$payload['timestamp'];
    if ($ts <= 0 || abs(time() - $ts) > 300) {
        return false;
    }
    ksort($payload);
    $calculated = hash_hmac('sha256', json_encode($payload), $secret);
    if (!hash_equals($calculated, $signature)) {
        return false;
    }
    return tgnp_check_and_store_nonce($signature);
}

function tgnp_send_remote_request($url, $action, $data, $secret) {
    $parts = parse_url(trim((string)$url));
    if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || (isset($parts['port']) && (int)$parts['port'] !== 443)) {
        return ['status' => false, 'message' => 'Remote URL blocked: only public HTTPS endpoints are allowed.'];
    }
    $host = strtolower(trim((string)($parts['host'] ?? ''), '[]'));
    $ips = tgnp_resolve_public_ips($host);
    if (empty($ips)) {
        return ['status' => false, 'message' => 'Remote URL blocked: host did not resolve to a public IP address.'];
    }

    $payload = array_merge(['action' => $action, 'timestamp' => time(), 'nonce' => bin2hex(random_bytes(8))], $data);
    $signature = tgnp_sign_payload($payload, $secret);
    
    $post_data = [
        'payload' => json_encode($payload),
        'signature' => $signature,
        'telegram-bot-notification-pro-api' => 'true'
    ];

    $ch = curl_init($url);
    $pinned_ip = $ips[0];
    $resolve_ip = strpos($pinned_ip, ':') !== false ? "[{$pinned_ip}]" : $pinned_ip;
    $curl_opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($post_data),
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_RESOLVE => ["{$host}:443:{$resolve_ip}"],
    ];
    if (defined('CURLPROTO_HTTPS')) {
        $curl_opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        $curl_opts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
    }
    curl_setopt_array($ch, $curl_opts);
    
    $response = curl_exec($ch);
    $http_code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    
    if (curl_errno($ch)) {
        $err = curl_error($ch);
        curl_close($ch);
        return ['status' => false, 'message' => 'Connection error: ' . $err];
    }
    
    curl_close($ch);
    if ($http_code >= 300 && $http_code < 400) {
        return ['status' => false, 'message' => 'Remote Error: Redirects are not allowed for Hub/Node API requests.'];
    }
    
    // Try to decode JSON
    $decoded = json_decode((string)$response, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        if (strpos((string)$response, '<html') !== false || strpos((string)$response, '<script') !== false) {
             return ['status' => false, 'message' => 'Remote Error: Target site redirected to login page. Check URL.'];
        }
        return ['status' => false, 'message' => 'Invalid JSON response from Hub.'];
    }
    
    return $decoded;
}

// --- Telegram API Helpers ---

function tgnp_call_telegram_api($bot_token, $method, $params = []) {
    if (!preg_match('/^[a-zA-Z0-9:_-]+$/', (string)$bot_token) || !preg_match('/^[a-zA-Z]+$/', (string)$method)) {
        return ['ok' => false, 'description' => 'Invalid Telegram API parameters.'];
    }
    $url = "https://api.telegram.org/bot{$bot_token}/{$method}";
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($params),
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 15,
    ]);
    $response = curl_exec($ch);
    curl_close($ch);
    $result = json_decode((string)$response, true);

    return is_array($result) ? $result : ['ok' => false, 'description' => 'Invalid response from Telegram API.'];
}

function tgnp_set_bot_commands($bot_token) {
    $commands = [
        ['command' => '/start', 'description' => 'Get your Chat ID.'],
        ['command' => '/last_transaction', 'description' => 'Details of the most recent transaction.'],
        ['command' => '/sales_today', 'description' => 'Total sales for today.'],
        ['command' => '/sales_yesterday', 'description' => 'Total sales for yesterday.'],
        ['command' => '/sales_this_month', 'description' => 'Total sales for the current month.'],
        ['command' => '/pending_transactions', 'description' => 'Count of pending transactions.'],
        ['command' => '/failed_transactions', 'description' => 'Count of failed transactions.'],
        ['command' => '/completed_transactions', 'description' => 'Count of completed transactions.'],
        ['command' => '/help', 'description' => 'Show all available commands.'],
    ];

    tgnp_call_telegram_api($bot_token, 'setMyCommands', ['commands' => json_encode($commands)]);
}

function tgnp_save_settings(string $plugin_slug, array $data_to_save) {
    if (function_exists('pp_set_plugin_setting')) {
        return (bool)pp_set_plugin_setting($plugin_slug, $data_to_save);
    }
    return false;
}

function tgnp_get_default_templates() {
    return [
        'completed' => "✅ *New Transaction: Completed*\n\n💰 *Amount:* `{amount} {currency}`\n👤 *From:* {customer_name}\n💳 *Method:* {payment_method}\n📱 *Sender:* `{sender_number}`\n🗓️ *Date:* {date}\n📄 *Payment ID:* `{payment_id}`\n🔗 *Transaction ID:* `{gateway_trx_id}`",
        'pending'   => "⚪️ *New Transaction: Pending*\n\n💰 *Amount:* `{amount} {currency}`\n👤 *From:* {customer_name}\n💳 *Method:* {payment_method}\n📱 *Sender:* `{sender_number}`\n🗓️ *Date:* {date}\n📄 *Payment ID:* `{payment_id}`\n🔗 *Transaction ID:* `{gateway_trx_id}`",
        'failed'    => "❌ *New Transaction: Failed*\n\n💰 *Amount:* `{amount} {currency}`\n👤 *From:* {customer_name}\n💳 *Method:* {payment_method}\n📱 *Sender:* `{sender_number}`\n🗓️ *Date:* {date}\n📄 *Payment ID:* `{payment_id}`\n🔗 *Transaction ID:* `{gateway_trx_id}`",
    ];
}

function tgnp_parse_template(string $template, array $data) {
    foreach ($data as $key => $value) {
        $template = str_replace("{{$key}}", $value, $template);
    }
    return $template;
}

// --- AJAX Handlers ---

if (isset($_POST['telegram-bot-notification-pro-action'])) {
    header('Content-Type: application/json');
    tgnp_require_admin_request();
    $plugin_slug = 'telegram-bot-notification-pro';
    $action = (string)$_POST['telegram-bot-notification-pro-action'];

    // 1. Save Bot Token
    if ($action === 'save_bot_token') {
        $bot_token = trim((string)($_POST['bot_token'] ?? ''));
        $mode = in_array($_POST['mode'] ?? 'standalone', ['standalone', 'hub', 'node'], true) ? $_POST['mode'] : 'standalone';
        
        if (empty($bot_token) || !preg_match('/^[0-9]+:[a-zA-Z0-9_-]+$/', $bot_token)) {
            echo json_encode(['status' => false, 'message' => 'Invalid or empty Bot Token.']);
            exit();
        }

        $getMe = tgnp_call_telegram_api($bot_token, 'getMe');
        if (!($getMe['ok'] ?? false)) {
            echo json_encode(['status' => false, 'message' => 'Invalid Bot Token.']);
            exit();
        }

        $webhook_status_message = "Webhook not set (Node Mode).";
        $settings = pp_get_plugin_setting($plugin_slug);
        if (!is_array($settings)) $settings = [];
        $webhook_secret = !empty($settings['webhook_secret']) ? (string)$settings['webhook_secret'] : bin2hex(random_bytes(24));
        
        if ($mode !== 'node') {
            $webhook_url = pp_get_site_url() . "/pp-content/plugins/modules/telegram-bot-notification-pro/ipn.php?telegram-bot-notification-pro";
            $setWebhook = tgnp_call_telegram_api($bot_token, 'setWebhook', [
                'url' => $webhook_url,
                'secret_token' => $webhook_secret,
            ]);
            
            if ($setWebhook['ok'] ?? false) {
                $webhook_status_message = "Webhook active (secret verified): " . $webhook_url;
                tgnp_set_bot_commands($bot_token);
            } else {
                $webhook_status_message = "Error setting webhook: " . ($setWebhook['description'] ?? 'Unknown error');
            }
        }
        
        $settings_to_save = array_merge($settings, [
            'bot_token' => $bot_token,
            'bot_username' => $getMe['result']['username'],
            'webhook_status' => $webhook_status_message,
            'webhook_secret' => $webhook_secret,
            'operation_mode' => $mode
        ]);

        if (tgnp_save_settings($plugin_slug, $settings_to_save)) {
            echo json_encode(['status' => true, 'message' => 'Bot Connected! ' . $webhook_status_message]);
        } else {
            echo json_encode(['status' => false, 'message' => 'Could not save settings.']);
        }
        exit();
    }

    // 2. Delete Bot Token
    if ($action === 'delete_bot_token') {
        $settings = pp_get_plugin_setting($plugin_slug);
        $mode = $settings['operation_mode'] ?? 'standalone';
        $bot_token = $settings['bot_token'] ?? '';
        
        if ($mode !== 'node' && !empty($bot_token)) {
             tgnp_call_telegram_api($bot_token, 'deleteWebhook');
        }

        $settings['bot_token'] = '';
        $settings['bot_username'] = '';
        $settings['webhook_status'] = 'Disconnected';
        
        if(tgnp_save_settings($plugin_slug, $settings)) {
            echo json_encode(['status' => true, 'message' => 'Disconnected successfully.']);
        } else {
            echo json_encode(['status' => false, 'message' => 'Failed to disconnect.']);
        }
        exit();
    }
    
    // 3. Save Settings
    if ($action === 'save_settings') {
        $settings = pp_get_plugin_setting($plugin_slug);
        if (!is_array($settings)) $settings = [];

        $chat_ids = [];
        if (isset($_POST['chat_ids']) && is_array($_POST['chat_ids'])) {
            foreach ($_POST['chat_ids'] as $chat_id_data) {
                if (!is_array($chat_id_data)) continue;
                $raw_cid = trim((string)($chat_id_data['id'] ?? ''));
                if ($raw_cid === '') continue;
                if (!preg_match('/^-?\d{5,20}$/', $raw_cid)) {
                    echo json_encode(['status' => false, 'message' => 'Invalid Telegram Chat ID format.']);
                    exit();
                }
                $chat_ids[] = [
                    'id' => $raw_cid,
                    'name' => substr(trim((string)($chat_id_data['name'] ?? '')), 0, 80),
                    'enabled' => isset($chat_id_data['enabled']) ? 'true' : 'false'
                ];
            }
        }
        
        $default_templates = tgnp_get_default_templates();

        $operation_mode = in_array($_POST['operation_mode'] ?? 'standalone', ['standalone', 'hub', 'node'], true) ? $_POST['operation_mode'] : 'standalone';
        $site_name = trim((string)($_POST['site_name'] ?? 'My Store'));
        $site_identifier = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($_POST['site_identifier'] ?? 'store_1'));
        $hub_url = trim((string)($_POST['hub_url'] ?? ''));
        $posted_secret = trim((string)($_POST['api_secret'] ?? ''));
        $api_secret = $posted_secret !== '' ? $posted_secret : (string)($settings['api_secret'] ?? '');

        if (in_array($operation_mode, ['hub', 'node'], true) && strlen($api_secret) < 32) {
            echo json_encode(['status' => false, 'message' => 'API Secret Key must be at least 32 characters for Hub/Node mode.']);
            exit();
        }

        if ($hub_url !== '' && !tgnp_is_safe_remote_endpoint_url($hub_url)) {
            echo json_encode(['status' => false, 'message' => 'Hub URL must be a valid public HTTPS URL.']);
            exit();
        }

        $new_settings = [
            'notifications_enabled' => isset($_POST['notifications_enabled']) ? 'true' : 'false',
            'notify_pending' => isset($_POST['notify_pending']) ? 'true' : 'false',
            'notify_completed' => isset($_POST['notify_completed']) ? 'true' : 'false',
            'notify_failed' => isset($_POST['notify_failed']) ? 'true' : 'false',
            'enable_confirm_button' => isset($_POST['enable_confirm_button']) ? 'true' : 'false',
            'chat_ids_json' => json_encode($chat_ids),
            'template_completed' => !empty($_POST['template_completed']) ? $_POST['template_completed'] : $default_templates['completed'],
            'template_pending'   => !empty($_POST['template_pending']) ? $_POST['template_pending'] : $default_templates['pending'],
            'template_failed'    => !empty($_POST['template_failed']) ? $_POST['template_failed'] : $default_templates['failed'],
            
            'operation_mode' => $operation_mode,
            'site_name' => $site_name,
            'site_identifier' => preg_replace('/[^a-zA-Z0-9_]/', '', $site_identifier),
            'hub_url' => $hub_url,
            'api_secret' => $api_secret
        ];

        if ($operation_mode === 'hub' && isset($_POST['remove_node'])) {
            $node_to_remove = $_POST['remove_node'];
            $nodes = json_decode($settings['connected_nodes_json'] ?? '[]', true);
            $nodes = array_filter($nodes, function($n) use ($node_to_remove) { return $n['site_identifier'] !== $node_to_remove; });
            $new_settings['connected_nodes_json'] = json_encode(array_values($nodes));
        }

        $settings_to_save = array_merge($settings, $new_settings);
        
        if(tgnp_save_settings($plugin_slug, $settings_to_save)) {
             echo json_encode(['status' => true, 'message' => 'Settings saved successfully.']);
        } else {
             echo json_encode(['status' => false, 'message' => 'Failed to save settings.']);
        }
        exit();
    }
    
    // 4. Register Node
    if ($action === 'register_node') {
        $settings = pp_get_plugin_setting($plugin_slug);
        if (!is_array($settings)) $settings = [];

        $hub_url = trim((string)($_POST['hub_url'] ?? ''));
        $posted_secret = trim((string)($_POST['api_secret'] ?? ''));
        $api_secret = $posted_secret !== '' ? $posted_secret : (string)($settings['api_secret'] ?? '');
        $site_identifier = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($_POST['site_identifier'] ?? ''));
        $site_name = trim((string)($_POST['site_name'] ?? ''));
        
        $hub_url_clean = rtrim($hub_url, '/');
        if (!tgnp_is_safe_remote_endpoint_url($hub_url_clean) || strlen($api_secret) < 32 || $site_identifier === '') {
            echo json_encode(['status' => false, 'message' => 'Invalid Hub URL (must be public HTTPS), API secret (min 32 chars), or site identifier.']);
            exit();
        }
        $target = $hub_url_clean . "/pp-content/plugins/modules/telegram-bot-notification-pro/ipn.php?telegram-bot-notification-pro=true";
        
        $payload = [
            'site_url' => pp_get_site_url(),
            'site_name' => $site_name,
            'site_identifier' => $site_identifier
        ];
        
        $response = tgnp_send_remote_request($target, 'register_node', $payload, $api_secret);
        
        if ($response['status'] ?? false) {
            $settings = pp_get_plugin_setting($plugin_slug);
            if (!is_array($settings)) $settings = [];
            
            $settings_to_save = array_merge($settings, [
                'operation_mode' => 'node',
                'hub_url' => $hub_url,
                'api_secret' => $api_secret,
                'site_name' => $site_name,
                'site_identifier' => $site_identifier,
                'hub_connected_status' => 'Connected'
            ]);
            
            tgnp_save_settings($plugin_slug, $settings_to_save);
        }
        
        echo json_encode($response);
        exit();
    }
    
    // 5. Disconnect Hub
    if ($action === 'disconnect_hub') {
        $settings = pp_get_plugin_setting($plugin_slug);
        
        // Reset Hub-related settings
        $settings['hub_url'] = '';
        $settings['api_secret'] = '';
        $settings['hub_connected_status'] = 'Disconnected';
        
        if(tgnp_save_settings($plugin_slug, $settings)) {
             echo json_encode(['status' => true, 'message' => 'Disconnected from Hub locally.']);
        } else {
             echo json_encode(['status' => false, 'message' => 'Failed to disconnect.']);
        }
        exit();
    }

    // 6. Check for Updates
    if ($action === 'check_for_updates') {
        $github_update = tgnp_check_for_github_updates();
        $refat_update = tgnp_check_for_refat_server_updates();
        
        $github_available = $github_update && version_compare($github_update['new_version'], TGNP_CURRENT_VERSION, '>');
        $refat_available = $refat_update && version_compare($refat_update['new_version'], TGNP_CURRENT_VERSION, '>');

        echo json_encode([
            'status' => true,
            'github' => [
                'update_available' => $github_available,
                'data' => $github_update
            ],
            'refat' => [
                'update_available' => $refat_available,
                'data' => $refat_update
            ],
            'message' => (!$github_available && !$refat_available) ? 'You are using the latest version (' . TGNP_CURRENT_VERSION . ').' : 'Update check complete.'
        ]);
        exit();
    }

    // 7. Install Update (server-verified release source only)
    if ($action === 'install_update') {
        $source = strtolower(trim((string)($_POST['source'] ?? '')));
        $release = null;
        if ($source === 'github') {
            $release = tgnp_check_for_github_updates();
        } elseif ($source === 'refat') {
            $release = tgnp_check_for_refat_server_updates();
        } else {
            http_response_code(400);
            echo json_encode(['status' => false, 'message' => 'Invalid update source specified.']);
            exit();
        }

        if (!$release || empty($release['new_version']) || !version_compare((string)$release['new_version'], TGNP_CURRENT_VERSION, '>')) {
            http_response_code(400);
            echo json_encode(['status' => false, 'message' => 'No newer update is currently available from the selected source.']);
            exit();
        }

        $download_url = trim((string)($release['download_url'] ?? ''));
        if (!tgnp_is_allowed_update_url($download_url)) {
            http_response_code(400);
            echo json_encode(['status' => false, 'message' => 'Download URL is not permitted. Only official HTTPS update hosts are allowed.']);
            exit();
        }

        // 1. Create backup
        $backup_path = tgnp_create_backup();
        if ($backup_path === false) {
            echo json_encode(['status' => false, 'message' => 'Failed to create backup. Update aborted. Please check file permissions for the backups directory.']);
            exit();
        }

        // 2. Download, validate, and install update safely
        $install_result = tgnp_install_update_from_zip($download_url);

        if ($install_result === true) {
            @unlink($backup_path);
            echo json_encode(['status' => true, 'message' => 'Update installed successfully.']);
        } else {
            if (is_file($backup_path) && !file_exists(tgnp_get_plugin_dir() . '/functions.php')) {
                tgnp_restore_from_backup($backup_path);
            }
            echo json_encode(['status' => false, 'message' => 'Update failed: ' . $install_result]);
        }
        exit();
    }
}

// --- Notification Logic ---

function send_telegram_bot_notification_pro($message, $reply_markup = null) {
    $plugin_slug = 'telegram-bot-notification-pro';
    $settings = pp_get_plugin_setting($plugin_slug);
    
    if (($settings['notifications_enabled'] ?? 'false') !== 'true' || empty($settings['bot_token'])) {
        return;
    }
    
    $chat_ids = isset($settings['chat_ids_json']) ? json_decode($settings['chat_ids_json'], true) : [];
    
    // Append Site Name (escaped for Markdown)
    $site_name = tgnp_escape_markdown($settings['site_name'] ?? 'PipraPay');
    $message .= "\n\n----------\n🔗 *From:* " . $site_name;

    foreach ($chat_ids as $chat) {
        if (($chat['enabled'] ?? 'false') === 'true') {
            $params = [
                'chat_id' => $chat['id'],
                'text' => $message,
                'parse_mode' => 'Markdown'
            ];
            if ($reply_markup) {
                $params['reply_markup'] = json_encode($reply_markup);
            }
            
            tgnp_call_telegram_api($settings['bot_token'], 'sendMessage', $params);
        }
    }
}

function telegram_bot_notification_pro_transaction_admin_ipn($transaction_id) {
    $plugin_slug = 'telegram-bot-notification-pro';
    $settings = pp_get_plugin_setting($plugin_slug);
    
    $transaction = pp_get_transation($transaction_id);
    if (!isset($transaction['response'][0])) return;
    $t = $transaction['response'][0];

    $status = ucfirst($t['transaction_status']);
    $status_lower = strtolower($status);
    
    if(($settings['notifications_enabled'] ?? 'false') !== 'true') return;

    $notify_enabled_key = 'notify_' . $status_lower;
    if(($settings[$notify_enabled_key] ?? 'false') !== 'true') return;

    $metadata = isset($t['transaction_metadata']) ? json_decode($t['transaction_metadata'], true) : [];
    if (!is_array($metadata)) $metadata = [];

    $payment_method = !empty($t['payment_method']) && $t['payment_method'] !== '--' ? $t['payment_method'] : ($metadata['payment_method'] ?? 'N/A');
    $sender_number = !empty($t['payment_sender_number']) && $t['payment_sender_number'] !== '--' ? $t['payment_sender_number'] : ($metadata['sender_number'] ?? $metadata['phone'] ?? 'N/A');
    $payment_id = $t['pp_id'] ?? 'N/A';
    $transaction_id_from_gateway = $t['payment_verify_id'] ?? 'N/A'; 
    $created_at = $t['created_at'] ? date("d M Y, h:i A", strtotime($t['created_at'])) : 'N/A';

    $template_key = "template_{$status_lower}";
    $default_templates = tgnp_get_default_templates();
    $message_template = !empty($settings[$template_key]) ? $settings[$template_key] : $default_templates[$status_lower];

    $placeholders = [
        'amount'          => tgnp_escape_markdown($t['transaction_amount']),
        'currency'        => tgnp_escape_markdown($t['transaction_currency']),
        'customer_name'   => tgnp_escape_markdown($t['c_name']),
        'payment_method'  => tgnp_escape_markdown($payment_method),
        'sender_number'   => tgnp_escape_markdown($sender_number),
        'date'            => tgnp_escape_markdown($created_at),
        'payment_id'      => tgnp_escape_markdown($payment_id),
        'gateway_trx_id'  => tgnp_escape_markdown($transaction_id_from_gateway),
        'status'          => tgnp_escape_markdown($status),
    ];

    $message = tgnp_parse_template($message_template, $placeholders);
    
    $reply_markup = null;
    if ($status_lower === 'pending' && ($settings['enable_confirm_button'] ?? 'false') === 'true') {
        $mode = $settings['operation_mode'] ?? 'standalone';
        $site_identifier = $settings['site_identifier'] ?? 'default';
        
        $callback_data = "cp|{$site_identifier}|{$transaction_id}";
        if ($mode === 'standalone') {
             $callback_data = "cp|local|{$transaction_id}";
        }
        
        if (strlen($callback_data) <= 64) {
            $reply_markup = [
                'inline_keyboard' => [[['text' => 'Confirm Pending Transaction', 'callback_data' => $callback_data]]]
            ];
        }
    }
    
    send_telegram_bot_notification_pro($message, $reply_markup);
}

function telegram_bot_notification_pro_invoice_admin_ipn($invoice_id) {
    // Invoice logic
}

// --- UPDATE FUNCTIONS ---

/**
 * Get the path to the plugin directory.
 */
function tgnp_get_plugin_dir() {
    return __DIR__;
}

/**
 * Get the path to the backups directory.
 */
function tgnp_get_backup_dir() {
    // Go up 3 levels from /pp-content/plugins/modules/telegram-bot-notification-pro/
    $backup_root = dirname(__DIR__, 3) . '/backups/';
    $backup_dir = $backup_root . 'tgnp/';
    if (!is_dir($backup_dir)) {
        @mkdir($backup_dir, 0700, true);
    }
    foreach ([$backup_root, $backup_dir] as $dir) {
        $htaccess = $dir . '.htaccess';
        if (!file_exists($htaccess)) {
            @file_put_contents($htaccess, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\nOptions -Indexes\n");
        }
        $index = $dir . 'index.html';
        if (!file_exists($index)) {
            @file_put_contents($index, '');
        }
    }
    return $backup_dir;
}

function tgnp_safe_extract_zip($zip_path, $dest_dir, $max_files = 1000, $max_total_bytes = 52428800) {
    if (!class_exists('ZipArchive')) {
        return 'ZipArchive class is not available.';
    }
    $zip = new ZipArchive();
    if ($zip->open($zip_path) !== true) {
        return 'Failed to open ZIP archive.';
    }
    if ($zip->numFiles > $max_files) {
        $zip->close();
        return 'ZIP archive contains too many entries.';
    }
    if (!is_dir($dest_dir) && !@mkdir($dest_dir, 0755, true)) {
        $zip->close();
        return 'Failed to create extraction directory.';
    }
    $dest_real = realpath($dest_dir);
    if ($dest_real === false) {
        $zip->close();
        return 'Invalid extraction directory.';
    }
    $dest_prefix = rtrim($dest_real, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    $total_bytes = 0;
    $entries = [];

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        if (!$stat) {
            $zip->close();
            return 'Corrupt ZIP entry metadata.';
        }
        $name = str_replace('\\', '/', (string)$stat['name']);
        if ($name === '' || strpos($name, "\0") !== false) {
            $zip->close();
            return 'Invalid ZIP entry name.';
        }
        if ($name[0] === '/' || preg_match('/^[a-zA-Z]:/', $name)) {
            $zip->close();
            return 'Absolute path detected in ZIP archive.';
        }
        $is_dir = substr($name, -1) === '/';
        $parts = explode('/', trim($name, '/'));
        foreach ($parts as $part) {
            if ($part === '..') {
                $zip->close();
                return 'Path traversal detected in ZIP archive.';
            }
        }
        $external_attr = 0;
        $opsys = 0;
        if ($zip->getExternalAttributesIndex($i, $opsys, $external_attr) && $opsys === ZipArchive::OPSYS_UNIX) {
            $mode = ($external_attr >> 16) & 0170000;
            if ($mode === 0120000 || $mode === 0060000 || $mode === 0020000 || $mode === 0010000 || $mode === 0140000) {
                $zip->close();
                return 'Unsupported symlink or special file detected in ZIP archive.';
            }
        }
        $entry_size = (int)($stat['size'] ?? 0);
        if ($entry_size < 0 || ($total_bytes + $entry_size) > $max_total_bytes) {
            $zip->close();
            return 'ZIP archive exceeds maximum allowed uncompressed size.';
        }
        $total_bytes += $entry_size;
        $entries[] = ['index' => $i, 'name' => ltrim(implode('/', array_filter($parts, fn($p) => $p !== '' && $p !== '.')), '/'), 'is_dir' => $is_dir];
    }

    foreach ($entries as $entry) {
        if ($entry['name'] === '') {
            continue;
        }
        $target = $dest_prefix . str_replace('/', DIRECTORY_SEPARATOR, $entry['name']);
        if ($entry['is_dir']) {
            if (!is_dir($target) && !@mkdir($target, 0755, true)) {
                $zip->close();
                return 'Failed to create directory from ZIP archive.';
            }
            continue;
        }
        $parent = dirname($target);
        if (!is_dir($parent) && !@mkdir($parent, 0755, true)) {
            $zip->close();
            return 'Failed to create parent directory from ZIP archive.';
        }
        $parent_real = realpath($parent);
        if ($parent_real === false || strpos(rtrim($parent_real, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR, $dest_prefix) !== 0) {
            $zip->close();
            return 'Extraction path escaped target directory.';
        }
        $stream = $zip->getStream($zip->getNameIndex($entry['index']));
        if ($stream === false) {
            $zip->close();
            return 'Failed to read ZIP entry stream.';
        }
        $out = @fopen($target, 'wb');
        if ($out === false) {
            fclose($stream);
            $zip->close();
            return 'Failed to write extracted file.';
        }
        while (!feof($stream)) {
            $chunk = fread($stream, 8192);
            if ($chunk === false || fwrite($out, $chunk) === false) {
                fclose($stream);
                fclose($out);
                $zip->close();
                return 'Failed while extracting ZIP entry.';
            }
        }
        fclose($stream);
        fclose($out);
    }

    $zip->close();
    return true;
}

function tgnp_copy_directory($src, $dst) {
    if (!is_dir($src)) {
        return false;
    }
    if (!is_dir($dst) && !@mkdir($dst, 0755, true)) {
        return false;
    }
    foreach (scandir($src) as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $from = $src . DIRECTORY_SEPARATOR . $item;
        $to = $dst . DIRECTORY_SEPARATOR . $item;
        if (is_link($from)) {
            continue;
        }
        if (is_dir($from)) {
            if (!tgnp_copy_directory($from, $to)) {
                return false;
            }
        } else {
            if (!@copy($from, $to)) {
                return false;
            }
        }
    }
    return true;
}

/**
 * Deletes a directory and all its contents.
 */
function tgnp_delete_directory($dir) {
    if (!file_exists($dir)) { return true; }
    if (!is_dir($dir)) { return unlink($dir); }
    foreach (scandir($dir) as $item) {
        if ($item == '.' || $item == '..') { continue; }
        if (!tgnp_delete_directory($dir . DIRECTORY_SEPARATOR . $item)) { return false; }
    }
    return rmdir($dir);
}

/**
 * Create a zip backup of the current plugin directory.
 */
function tgnp_create_backup() {
    if (!class_exists('ZipArchive')) {
        return false;
    }
    
    $plugin_dir = tgnp_get_plugin_dir();
    $backup_dir = tgnp_get_backup_dir();
    
    if (!is_writable($backup_dir)) {
        error_log("TGNP Backup Error: Directory not writable: " . $backup_dir);
        return false;
    }

    $backup_file = $backup_dir . TGNP_PLUGIN_SLUG . '-backup-' . time() . '-' . bin2hex(random_bytes(6)) . '.zip';
    
    $zip = new ZipArchive();
    if ($zip->open($backup_file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== TRUE) {
        return false;
    }

    $plugin_dir_real = realpath($plugin_dir);
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($plugin_dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );

    foreach ($files as $name => $file) {
        if ($file->isLink() || $file->isDir()) {
            continue;
        }
        $filePath = $file->getRealPath();
        if ($filePath !== false && $plugin_dir_real !== false) {
            $relativePath = substr($filePath, strlen($plugin_dir_real) + 1);
            $zip->addFile($filePath, $relativePath);
        }
    }

    $zip->close();
    return $backup_file;
}

/**
 * Restore the plugin from a backup zip (validated path & ZipSlip safe).
 */
function tgnp_restore_from_backup($backup_path) {
    if (!class_exists('ZipArchive') || !is_file($backup_path)) {
        return false;
    }

    $backup_real = realpath($backup_path);
    $backup_dir_real = realpath(tgnp_get_backup_dir());
    if ($backup_real === false || $backup_dir_real === false || strpos($backup_real, rtrim($backup_dir_real, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) !== 0) {
        return false;
    }

    $plugin_dir = tgnp_get_plugin_dir();
    $staging_dir = tgnp_get_backup_dir() . 'tgnp-restore-' . bin2hex(random_bytes(4)) . '/';
    if (tgnp_safe_extract_zip($backup_real, $staging_dir) !== true) {
        tgnp_delete_directory($staging_dir);
        return false;
    }

    tgnp_delete_directory($plugin_dir);
    @mkdir($plugin_dir, 0755, true);
    $ok = tgnp_copy_directory($staging_dir, $plugin_dir);
    tgnp_delete_directory($staging_dir);
    return $ok;
}

/**
 * Download, validate, and install the update from an allowlisted HTTPS zip URL.
 */
function tgnp_install_update_from_zip($download_url) {
    if (!class_exists('ZipArchive')) {
        return "ZipArchive class is not available.";
    }
    if (!tgnp_is_allowed_update_url($download_url)) {
        return "Download URL is not from a trusted HTTPS update host.";
    }

    $plugin_dir = tgnp_get_plugin_dir();
    $backup_dir = tgnp_get_backup_dir();
    $token = bin2hex(random_bytes(6));
    $temp_zip = $backup_dir . 'tgnp-update-' . $token . '.zip';
    $temp_extract_dir = $backup_dir . 'tgnp-extract-' . $token . '/';
    $max_download_bytes = 25 * 1024 * 1024;

    $ch = curl_init();
    $curl_opts = [
        CURLOPT_URL => $download_url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_USERAGENT => 'PipraPay Plugin Update Checker',
        CURLOPT_NOPROGRESS => false,
        CURLOPT_PROGRESSFUNCTION => function($resource, $download_size, $downloaded) use ($max_download_bytes) {
            return ($download_size > $max_download_bytes || $downloaded > $max_download_bytes) ? 1 : 0;
        },
    ];
    if (defined('CURLPROTO_HTTPS')) {
        $curl_opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        $curl_opts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
    }
    curl_setopt_array($ch, $curl_opts);
    $zip_data = curl_exec($ch);
    $http_code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $effective_url = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    $curl_error = curl_error($ch);
    curl_close($ch);

    if ($zip_data === false || $http_code !== 200) {
        return "Failed to download update file (HTTP code: {$http_code}" . ($curl_error ? ", {$curl_error}" : "") . ").";
    }
    if (!tgnp_is_allowed_update_url($effective_url)) {
        return "Update redirect target is not a trusted HTTPS host.";
    }
    if (strlen($zip_data) === 0 || strlen($zip_data) > $max_download_bytes) {
        return "Downloaded update file size is invalid.";
    }

    if (@file_put_contents($temp_zip, $zip_data) === false) {
        return "Failed to save temporary update file.";
    }

    $extract_result = tgnp_safe_extract_zip($temp_zip, $temp_extract_dir);
    @unlink($temp_zip);
    if ($extract_result !== true) {
        tgnp_delete_directory($temp_extract_dir);
        return $extract_result;
    }

    $source_dir = $temp_extract_dir;
    $root_items = array_values(array_filter(scandir($temp_extract_dir) ?: [], fn($i) => $i !== '.' && $i !== '..'));
    if (count($root_items) === 1 && is_dir($temp_extract_dir . $root_items[0])) {
        $source_dir = $temp_extract_dir . $root_items[0];
    }

    if (!is_file($source_dir . '/functions.php') || !is_file($source_dir . '/meta.json')) {
        tgnp_delete_directory($temp_extract_dir);
        return "Update archive does not appear to be a valid plugin package (missing functions.php or meta.json).";
    }

    tgnp_delete_directory($plugin_dir);
    @mkdir($plugin_dir, 0755, true);
    $copied = tgnp_copy_directory($source_dir, $plugin_dir);
    tgnp_delete_directory($temp_extract_dir);

    if (!$copied) {
        return "Failed to copy validated update files into plugin directory.";
    }
    return true;
}

function tgnp_check_for_github_updates() {
    $api_url = "https://api.github.com/repos/" . TGNP_GITHUB_REPO . "/releases/latest";

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $api_url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_USERAGENT => 'PipraPay Plugin Update Checker'
    ]);
    $response = curl_exec($ch);
    curl_close($ch);

    if ($response) {
        $release_data = json_decode($response, true);
        if (isset($release_data['tag_name'])) {
            $latest_version = ltrim($release_data['tag_name'], 'v');
            $download_url = '';
            
            if (!empty($release_data['assets'])) {
                foreach ($release_data['assets'] as $asset) {
                    if (strpos($asset['name'], '.zip') !== false) {
                        $download_url = $asset['browser_download_url'];
                        break;
                    }
                }
            }
            // Fallback if no zip asset
            if (empty($download_url) && isset($release_data['zipball_url'])) {
                 $download_url = $release_data['zipball_url'];
            }
            if (!tgnp_is_allowed_update_url($download_url)) {
                $download_url = '';
            }

            $html_changelog = tgnp_format_safe_changelog($release_data['body'] ?? '');

            return [
                'new_version' => $latest_version,
                'download_url' => $download_url,
                'changelog' => $html_changelog
            ];
        }
    }
    return null;
}

function tgnp_check_for_refat_server_updates() {
    $api_url = TGNP_REFAT_SERVER_URL;
    $payload = [
        'action'  => 'update_check',
        'request' => json_encode([
            'slug'    => TGNP_PLUGIN_SLUG,
            'version' => TGNP_CURRENT_VERSION
        ])
    ];

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $api_url);
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($payload));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    $result = curl_exec($ch);
    curl_close($ch);

    if ($result === false) {
        return null;
    }

    $response = json_decode($result);

    if ($response && isset($response->success) && $response->success && isset($response->data)) {
        $data = $response->data;
        $changelog = '';

        if (isset($data->sections) && isset($data->sections->changelog)) {
            $changelog = tgnp_format_safe_changelog(strip_tags((string)$data->sections->changelog));
        }
        $download_url = isset($data->package) && tgnp_is_allowed_update_url($data->package) ? (string)$data->package : '';

        return [
            'new_version' => (string)($data->new_version ?? ''),
            'download_url' => $download_url,
            'changelog' => $changelog
        ];
    }
    
    return null;
}
?>