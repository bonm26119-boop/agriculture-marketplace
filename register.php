<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

$user = refreshAuthenticatedUser();
if ($user !== null) {
    redirectTo(dashboardPathForRole((string) $user['role']));
}

$errors = [];
$fullName = '';
$email = '';
$phone = '';
$role = 'customer';
$farmName = '';
$location = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        $errors[] = 'Your form session expired. Reload the page and try again.';
    } else {
        $fullName = trim((string) ($_POST['full_name'] ?? ''));
        $fullName = preg_replace('/[\x00-\x1F\x7F]/u', '', $fullName) ?? '';
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $role = (string) ($_POST['role'] ?? '');
        $farmName = trim((string) ($_POST['farm_name'] ?? ''));
        $location = trim((string) ($_POST['location'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $passwordConfirmation = (string) ($_POST['password_confirmation'] ?? '');
        $nameLength = mb_strlen($fullName, 'UTF-8');
        $farmNameLength = mb_strlen($farmName, 'UTF-8');
        $locationLength = mb_strlen($location, 'UTF-8');

        if ($fullName === '' || $nameLength > 150) {
            $errors[] = 'Enter a name up to 150 characters long.';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
            $errors[] = 'Enter a valid email address.';
        }
        $phoneDigits = preg_match_all('/[0-9]/', $phone);
        if (
            $phone === ''
            || strlen($phone) > 30
            || !preg_match('/^[+0-9().\-\s]+$/', $phone)
            || $phoneDigits === false
            || $phoneDigits < 7
        ) {
            $errors[] = 'Enter a valid phone number.';
        }
        if (!in_array($role, ['customer', 'farmer'], true)) {
            $errors[] = 'Choose a customer or farmer account.';
        }
        if ($role === 'farmer') {
            if ($farmName === '' || $farmNameLength > 150) {
                $errors[] = 'Enter a farm name up to 150 characters long.';
            }
            if ($location === '' || $locationLength > 255) {
                $errors[] = 'Enter a farm location up to 255 characters long.';
            }
        }
        if (strlen($password) < 12 || strlen($password) > 72) {
            $errors[] = 'Choose a password between 12 and 72 bytes long.';
        }
        if (!hash_equals($password, $passwordConfirmation)) {
            $errors[] = 'Password confirmation does not match.';
        }

        if ($errors === []) {
            $pdo = null;
            try {
                $pdo = getDatabaseConnection();
                $pdo->beginTransaction();

                $statement = $pdo->prepare(
                    'INSERT INTO users (full_name, email, password_hash, phone, role)
                     VALUES (:full_name, :email, :password_hash, :phone, :role)'
                );
                $statement->execute([
                    'full_name' => $fullName,
                    'email' => $email,
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    'phone' => $phone,
                    'role' => $role,
                ]);
                $userId = (int) $pdo->lastInsertId();

                if ($role === 'farmer') {
                    $profile = $pdo->prepare(
                        'INSERT INTO farmer_profiles (user_id, farm_name, location)
                         VALUES (:user_id, :farm_name, :location)'
                    );
                    $profile->execute([
                        'user_id' => $userId,
                        'farm_name' => $farmName,
                        'location' => $location,
                    ]);
                }

                $pdo->commit();
                setAuthFlash('Registration successful. Sign in with your new account.');
                redirectTo('login.php');
            } catch (PDOException $exception) {
                if ($pdo instanceof PDO && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $driverCode = (int) ($exception->errorInfo[1] ?? 0);
                if ($exception->getCode() === '23000' && $driverCode === 1062) {
                    $errors[] = 'An account with that email already exists.';
                } else {
                    error_log('Registration database request failed.');
                    http_response_code(500);
                    $errors[] = 'Registration is temporarily unavailable. Please try again later.';
                }
            } catch (Throwable $exception) {
                if ($pdo instanceof PDO && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Registration request failed.');
                http_response_code(500);
                $errors[] = 'Registration is temporarily unavailable. Please try again later.';
            }
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET, POST');
    exit('Method not allowed.');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Account | AgriMarket</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="auth.css">
</head>
<body class="auth-page">
    <header class="auth-header">
        <a class="logo" href="index.php">AgriMarket</a>
    </header>
    <main class="auth-main">
        <section class="auth-card" aria-labelledby="authTitle">
            <span class="section-label">JOIN THE MARKETPLACE</span>
            <h1 id="authTitle">Create your account</h1>
            <p class="auth-intro">Register as a customer or an agricultural producer.</p>

            <?php if ($errors !== []): ?>
                <div class="auth-message error" role="alert">
                    <ul>
                        <?php foreach ($errors as $error): ?>
                            <li><?= authEscape($error) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <form class="auth-form" id="registrationForm" method="post" action="register.php">
                <input type="hidden" name="csrf_token" value="<?= authEscape(csrfToken()) ?>">
                <label class="auth-field" for="fullName">
                    Full name
                    <input id="fullName" name="full_name" type="text" maxlength="150"
                           autocomplete="name" value="<?= authEscape($fullName) ?>" required>
                </label>
                <label class="auth-field" for="email">
                    Email
                    <input id="email" name="email" type="email" maxlength="254"
                           autocomplete="email" value="<?= authEscape($email) ?>" required>
                </label>
                <label class="auth-field" for="phone">
                    Phone
                    <input id="phone" name="phone" type="tel" maxlength="30"
                           autocomplete="tel" value="<?= authEscape($phone) ?>" required>
                </label>
                <label class="auth-field" for="role">
                    Account type
                    <select id="role" name="role" required>
                        <option value="customer" <?= $role === 'customer' ? 'selected' : '' ?>>Customer</option>
                        <option value="farmer" <?= $role === 'farmer' ? 'selected' : '' ?>>Farmer</option>
                    </select>
                </label>
                <div id="farmerFields" hidden>
                    <label class="auth-field" for="farmName">
                        Farm name
                        <input id="farmName" name="farm_name" type="text" maxlength="150"
                               value="<?= authEscape($farmName) ?>" disabled>
                    </label>
                    <label class="auth-field" for="location">
                        Farm location
                        <input id="location" name="location" type="text" maxlength="255"
                               value="<?= authEscape($location) ?>" disabled>
                    </label>
                </div>
                <label class="auth-field" for="password">
                    Password
                    <span class="auth-help">Use 12–72 characters/bytes; choose a unique passphrase.</span>
                    <input id="password" name="password" type="password" minlength="12"
                           maxlength="72" autocomplete="new-password" required>
                </label>
                <label class="auth-field" for="passwordConfirmation">
                    Confirm password
                    <input id="passwordConfirmation" name="password_confirmation" type="password"
                           minlength="12" maxlength="72" autocomplete="new-password" required>
                </label>
                <button class="auth-submit" type="submit">Create Account</button>
            </form>

            <p class="auth-links">Already registered? <a href="login.php">Sign in</a></p>
        </section>
    </main>
    <script>
        const roleSelect = document.getElementById('role');
        const farmerFields = document.getElementById('farmerFields');
        const farmNameInput = document.getElementById('farmName');
        const locationInput = document.getElementById('location');

        function updateFarmerFields() {
            const isFarmer = roleSelect.value === 'farmer';
            farmerFields.hidden = !isFarmer;
            farmNameInput.disabled = !isFarmer;
            locationInput.disabled = !isFarmer;
            farmNameInput.required = isFarmer;
            locationInput.required = isFarmer;
        }

        roleSelect.addEventListener('change', updateFarmerFields);
        updateFarmerFields();
    </script>
</body>
</html>
