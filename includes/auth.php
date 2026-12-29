<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.use_trans_sid', '0');

if (session_status() !== PHP_SESSION_ACTIVE) {
    $https = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && $_SERVER['HTTPS'] !== 'off';
    session_name('agri_marketplace_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

authEnforceIdleTimeout(time());

function authEnforceIdleTimeout(int $now): void
{
    if (!isset($_SESSION['user']) || !is_array($_SESSION['user'])) {
        return;
    }

    $lastActivity = $_SESSION['last_activity'] ?? null;
    if (!is_int($lastActivity) || $lastActivity > $now) {
        $_SESSION['last_activity'] = $now;
        return;
    }

    if (($now - $lastActivity) < 1800) {
        $_SESSION['last_activity'] = $now;
        return;
    }

    authInvalidateSession('Your session expired due to inactivity. Please sign in again.');
}

function authInvalidateSession(?string $message = null): void
{
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    if ($message !== null) {
        $_SESSION['auth_flash'] = $message;
    }
}

function authEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrfToken(): string
{
    if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function verifyCsrfToken($submittedToken): bool
{
    return is_string($submittedToken)
        && isset($_SESSION['csrf_token'])
        && is_string($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $submittedToken);
}

function currentUser(): ?array
{
    return isset($_SESSION['user']) && is_array($_SESSION['user'])
        ? $_SESSION['user']
        : null;
}

function authFetchActiveUser(PDO $pdo, int $userId): ?array
{
    if ($userId < 1) {
        return null;
    }

    $statement = $pdo->prepare(
        'SELECT id, full_name, email, role, account_status
         FROM users
         WHERE id = :id
         LIMIT 1'
    );
    $statement->execute(['id' => $userId]);
    $user = $statement->fetch();
    if (
        !$user
        || $user['account_status'] !== 'active'
        || !in_array($user['role'], ['customer', 'farmer', 'admin'], true)
    ) {
        return null;
    }

    return [
        'id' => (int) $user['id'],
        'full_name' => (string) $user['full_name'],
        'email' => (string) $user['email'],
        'role' => (string) $user['role'],
    ];
}

function refreshAuthenticatedUser(): ?array
{
    $sessionUser = currentUser();
    if ($sessionUser === null) {
        return null;
    }

    $userId = filter_var($sessionUser['id'] ?? null, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);
    if ($userId === false) {
        authInvalidateSession('Please sign in again.');
        return null;
    }

    try {
        $user = authFetchActiveUser(getDatabaseConnection(), (int) $userId);
    } catch (RuntimeException $exception) {
        error_log('Account authorization recheck failed.');
        http_response_code(503);
        exit('Account authorization is temporarily unavailable. Please try again later.');
    }

    if ($user === null) {
        authInvalidateSession('Your account could not be verified. Please sign in again.');
        return null;
    }

    $_SESSION['user'] = $user;
    $_SESSION['last_activity'] = time();
    return $user;
}

function dashboardPathForRole(string $role): string
{
    $paths = [
        'customer' => 'customer-dashboard.php',
        'farmer' => 'farmer-dashboard.php',
        'admin' => 'admin-dashboard.php',
    ];

    if (!isset($paths[$role])) {
        throw new RuntimeException('Invalid account role.');
    }

    return $paths[$role];
}

function redirectTo(string $path): void
{
    header('Location: ' . $path, true, 303);
    exit;
}

function requireRole(string $requiredRole, string $loginPath = 'login.php'): array
{
    $user = refreshAuthenticatedUser();

    if ($user === null) {
        redirectTo($loginPath);
    }

    if (($user['role'] ?? '') !== $requiredRole) {
        http_response_code(403);
        exit('Access denied.');
    }

    return $user;
}

function setAuthFlash(string $message): void
{
    $_SESSION['auth_flash'] = $message;
}

function takeAuthFlash(): ?string
{
    if (!isset($_SESSION['auth_flash']) || !is_string($_SESSION['auth_flash'])) {
        return null;
    }

    $message = $_SESSION['auth_flash'];
    unset($_SESSION['auth_flash']);
    return $message;
}
