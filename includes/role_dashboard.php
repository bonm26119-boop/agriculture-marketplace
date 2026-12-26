<?php
declare(strict_types=1);

$dashboardUser = currentUser();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= authEscape($dashboardTitle) ?> | AgriMarket</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="auth.css">
</head>
<body class="auth-page">
    <header class="auth-header">
        <a class="logo" href="index.html">AgriMarket</a>
    </header>
    <main class="auth-main auth-dashboard">
        <section class="auth-card" aria-labelledby="dashboardTitle">
            <span class="section-label"><?= authEscape(strtoupper($dashboardUser['role'])) ?> ACCOUNT</span>
            <h1 id="dashboardTitle"><?= authEscape($dashboardTitle) ?></h1>
            <p class="auth-intro">Welcome, <?= authEscape($dashboardUser['full_name']) ?>.</p>
            <p><?= authEscape($dashboardMessage) ?></p>
            <div class="auth-dashboard-actions">
                <a href="index.html">Go to AgriMarket</a>
                <form class="auth-logout" method="post" action="logout.php">
                    <input type="hidden" name="csrf_token" value="<?= authEscape(csrfToken()) ?>">
                    <button type="submit">Sign Out</button>
                </form>
            </div>
        </section>
    </main>
</body>
</html>
