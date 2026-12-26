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

function requireRole(string $requiredRole): array
{
    $user = currentUser();

    if ($user === null) {
        redirectTo('login.php');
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
