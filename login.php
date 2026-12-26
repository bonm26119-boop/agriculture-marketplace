<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

$user = currentUser();
$returnToCheckout = ($_GET['return'] ?? null) === 'checkout';
if ($user !== null) {
    if ($returnToCheckout && ($user['role'] ?? '') === 'customer') {
        redirectTo('checkout.php');
    }
    redirectTo(dashboardPathForRole((string) $user['role']));
}

$errors = [];
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        $errors[] = 'Your form session expired. Reload the page and try again.';
    } else {
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');

        if (
            !filter_var($email, FILTER_VALIDATE_EMAIL)
            || strlen($email) > 254
            || $password === ''
            || strlen($password) > 72
        ) {
            $errors[] = 'Email or password is incorrect.';
        } else {
            try {
                $pdo = getDatabaseConnection();
                $statement = $pdo->prepare(
                    'SELECT id, full_name, email, password_hash, role, account_status
                     FROM users
                     WHERE email = :email
                     LIMIT 1'
                );
                $statement->execute(['email' => $email]);
                $account = $statement->fetch();

                if (
                    !$account
                    || !password_verify($password, $account['password_hash'])
                    || $account['account_status'] !== 'active'
                ) {
                    $errors[] = 'Email or password is incorrect.';
                } else {
                    session_regenerate_id(true);
                    unset($_SESSION['csrf_token']);
                    $_SESSION['user'] = [
                        'id' => (int) $account['id'],
                        'full_name' => $account['full_name'],
                        'email' => $account['email'],
                        'role' => $account['role'],
                    ];
                    if ($returnToCheckout && $account['role'] === 'customer') {
                        redirectTo('checkout.php');
                    }
                    redirectTo(dashboardPathForRole((string) $account['role']));
                }
            } catch (Throwable $exception) {
                error_log('Login request failed.');
                http_response_code(500);
                $errors[] = 'Login is temporarily unavailable. Please try again later.';
            }
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET, POST');
    exit('Method not allowed.');
}

$flash = takeAuthFlash();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign In | AgriMarket</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="auth.css">
</head>
<body class="auth-page">
    <header class="auth-header">
        <a class="logo" href="index.php">AgriMarket</a>
    </header>
    <main class="auth-main">
        <section class="auth-card" aria-labelledby="authTitle">
            <span class="section-label">WELCOME BACK</span>
            <h1 id="authTitle">Sign in to AgriMarket</h1>
            <p class="auth-intro">Access your Agriculture Marketplace account.</p>

            <?php if ($flash !== null): ?>
                <p class="auth-message" role="status"><?= authEscape($flash) ?></p>
            <?php endif; ?>
            <?php if ($errors !== []): ?>
                <div class="auth-message error" role="alert">
                    <ul>
                        <?php foreach ($errors as $error): ?>
                            <li><?= authEscape($error) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <form class="auth-form" method="post" action="login.php<?= $returnToCheckout ? '?return=checkout' : '' ?>">
                <input type="hidden" name="csrf_token" value="<?= authEscape(csrfToken()) ?>">
                <label class="auth-field" for="email">
                    Email
                    <input id="email" name="email" type="email" maxlength="254" autocomplete="email"
                           value="<?= authEscape($email) ?>" required>
                </label>
                <label class="auth-field" for="password">
                    Password
                    <input id="password" name="password" type="password" autocomplete="current-password" required>
                </label>
                <button class="auth-submit" type="submit">Sign In</button>
            </form>

            <p class="auth-links">New to AgriMarket? <a href="register.php">Create an account</a></p>
        </section>
    </main>
</body>
</html>
