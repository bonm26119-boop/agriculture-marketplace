<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
$user = requireRole('admin');
$dashboardTitle = 'Administrator dashboard';
$dashboardMessage = 'You are signed in with administrator privileges.';
require __DIR__ . '/includes/role_dashboard.php';
