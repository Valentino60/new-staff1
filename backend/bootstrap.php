<?php
declare(strict_types=1);

const APP_ROOT = __DIR__ . '/..';
const STORAGE_DIR = __DIR__ . '/storage';

function uploads_dir(): string
{
    $directory = getenv('UPLOADS_DIR') ?: STORAGE_DIR . '/uploads';
    if (!str_starts_with($directory, '/')) {
        $directory = APP_ROOT . '/' . ltrim($directory, './');
    }
    return $directory;
}
function send_email(string $to, string $subject, string $message, ?string $replyTo = null): bool
{
    $from = getenv('MAIL_FROM') ?: '';
    if ($from === '') {
        return false;
    }

    $apiKey = getenv('RESEND_API_KEY') ?: '';
    if ($apiKey !== '') {
        $payload = [
            'from' => $from,
            'to' => [$to],
            'subject' => str_replace(["\r", "\n"], ' ', $subject),
            'text' => $message,
        ];
        if ($replyTo !== null) {
            $payload['reply_to'] = $replyTo;
        }
        $curl = curl_init('https://api.resend.com/emails');
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $apiKey,
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
        ]);
        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($response === false) {
            error_log('Email provider request failed: ' . curl_error($curl));
        }
        curl_close($curl);
        if ($response === false || $status < 200 || $status >= 300) {
            error_log('Email provider returned HTTP ' . $status . '.');
            return false;
        }
        return true;
    }

    $headers = "From: $from\r\n";
    if ($replyTo !== null) {
        $headers .= "Reply-To: $replyTo\r\n";
    }
    return mail($to, str_replace(["\r", "\n"], ' ', $subject), $message, $headers);
}

function db(): PDO
{
    static $pdo;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $path = getenv('DATABASE_PATH') ?: STORAGE_DIR . '/iceberry.sqlite';
    if (!str_starts_with($path, '/')) {
        $path = APP_ROOT . '/' . ltrim($path, './');
    }
    $directory = dirname($path);
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Could not create database directory.');
    }
    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    return $pdo;
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('iceberry_session');
    $forwardedProto = strtolower(trim(explode(',', $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')[0]));
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || $forwardedProto === 'https';
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
    if (isset($_SESSION['last_activity']) && time() - (int) $_SESSION['last_activity'] > 3600) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['last_activity'] = time();
}

function json_response(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function request_data(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || strlen($raw) > 1_000_000) {
        json_response(['error' => 'Request body is too large.'], 413);
    }
    if (str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
        try {
            $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            json_response(['error' => 'Invalid JSON body.'], 400);
        }
        if (!is_array($data)) {
            json_response(['error' => 'Expected a JSON object.'], 400);
        }
        return $data;
    }
    return $_POST;
}

function require_csrf(): void
{
    $expected = $_SESSION['csrf'] ?? '';
    $given = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($expected) || $expected === '' || !is_string($given) || !hash_equals($expected, $given)) {
        json_response(['error' => 'Session security token expired. Refresh and try again.'], 403);
    }
}

function current_user(): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    $statement = db()->prepare(
        'SELECT u.id, u.email, u.full_name, u.phone, u.active, r.name AS role
         FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?'
    );
    $statement->execute([(int) $_SESSION['user_id']]);
    $user = $statement->fetch();
    if (!$user || (int) $user['active'] !== 1) {
        $_SESSION = [];
        session_regenerate_id(true);
        return null;
    }
    return $user;
}

function require_user(): array
{
    $user = current_user();
    if (!$user) {
        json_response(['error' => 'Sign in is required.'], 401);
    }
    return $user;
}

function require_role(array $allowed): array
{
    $user = require_user();
    if (!in_array($user['role'], $allowed, true)) {
        json_response(['error' => 'You do not have permission to perform this action.'], 403);
    }
    return $user;
}

function require_permission(array $user, string $permission): void
{
    if ($user['role'] === 'admin') {
        return;
    }
    $statement = db()->prepare(
        'SELECT 1 FROM role_permissions rp
         JOIN permissions p ON p.id=rp.permission_id
         JOIN users u ON u.role_id=rp.role_id
         WHERE u.id=? AND p.name=?'
    );
    $statement->execute([(int) $user['id'], $permission]);
    if (!$statement->fetchColumn()) {
        json_response(['error' => 'You do not have permission to perform this action.'], 403);
    }
}

function clean_text(mixed $value, int $max, string $label, bool $required = true): string
{
    if (!is_string($value) && !is_numeric($value)) {
        json_response(['error' => "$label is required."], 422);
    }
    $text = trim((string) $value);
    if (($required && $text === '') || mb_strlen($text) > $max) {
        json_response(['error' => "$label is required and must be at most $max characters."], 422);
    }
    return $text;
}

function valid_email(mixed $value): string
{
    $email = filter_var($value, FILTER_VALIDATE_EMAIL);
    if (!$email || strlen($email) > 254) {
        json_response(['error' => 'Enter a valid email address.'], 422);
    }
    return strtolower($email);
}

function audit(array $user, string $action, string $entity, ?int $entityId, array $details = []): void
{
    $statement = db()->prepare(
        'INSERT INTO audit_logs(actor_id, action, entity, entity_id, details) VALUES(?,?,?,?,?)'
    );
    $statement->execute([
        (int) $user['id'],
        $action,
        $entity,
        $entityId,
        json_encode($details, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
    ]);
}

function notify(int $userId, string $title, string $message): void
{
    $statement = db()->prepare('INSERT INTO notifications(user_id,title,message) VALUES(?,?,?)');
    $statement->execute([$userId, $title, $message]);
}

function customer_id_for(int $userId): int
{
    $statement = db()->prepare('SELECT id FROM customers WHERE user_id = ?');
    $statement->execute([$userId]);
    $customerId = $statement->fetchColumn();
    if (!$customerId) {
        json_response(['error' => 'Customer profile is not available.'], 403);
    }
    return (int) $customerId;
}
