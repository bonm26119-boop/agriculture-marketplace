<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
$user = requireRole('customer');
$dashboardTitle = 'Customer dashboard';
$dashboardMessage = 'Your customer account is ready. Browse the marketplace to discover local farm products.';
require __DIR__ . '/includes/role_dashboard.php';
