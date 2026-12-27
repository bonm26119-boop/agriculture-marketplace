<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/login_rate_limit.php';

$databaseName = getenv('AGRI_TEST_DB_NAME');
if (
    !is_string($databaseName)
    || !preg_match('/^agriculture_marketplace_test_[a-z0-9_]+$/D', $databaseName)
    || $databaseName === 'agriculture_marketplace'
) {
    fwrite(STDERR, "Set AGRI_TEST_DB_NAME to a dedicated agriculture_marketplace_test_* database.\n");
    exit(2);
}

$host = getenv('AGRI_TEST_DB_HOST') ?: '127.0.0.1';
$username = getenv('AGRI_TEST_DB_USER');
$password = getenv('AGRI_TEST_DB_PASSWORD');
if (!is_string($username) || $username === '') {
    fwrite(STDERR, "Set AGRI_TEST_DB_USER for the temporary database.\n");
    exit(2);
}
$password = is_string($password) ? $password : '';

$connect = static function () use ($host, $databaseName, $username, $password): PDO {
    return new PDO(
        "mysql:host={$host};dbname={$databaseName};charset=utf8mb4",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
};

if (($argv[1] ?? '') === '--failure-worker') {
    [, , $login, $remoteAddress, $secretHex, $barrier, $readyFile, $resultFile] = $argv;
    file_put_contents($readyFile, 'ready');
    $deadline = microtime(true) + 15;
    while (!is_file($barrier) && microtime(true) < $deadline) {
        usleep(10000);
    }
    if (!is_file($barrier)) {
        file_put_contents($resultFile, 'timeout');
        exit(3);
    }

    try {
        $result = loginRateLimitAuthenticate(
            $connect(),
            $login,
            'incorrect-password',
            $remoteAddress,
            hex2bin($secretHex)
        );
        file_put_contents(
            $resultFile,
            $result['limited'] ? 'limited' : ($result['user'] === null ? 'failed' : 'success')
        );
    } catch (Throwable $exception) {
        file_put_contents($resultFile, 'error:' . get_class($exception));
        exit(4);
    }
    exit;
}

$pdo = $connect();
$secret = random_bytes(32);
$suffix = bin2hex(random_bytes(6));
$emailPrefix = 'auth-' . $suffix . '-';
$fixtureUserIds = [];
$rateKeys = ['login_ip' => [], 'ip' => []];
$temporaryFiles = [];
$checks = 0;

$assert = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
    $checks++;
    echo "PASS: {$message}\n";
};

$now = time();
$_SESSION['user'] = [
    'id' => 1,
    'full_name' => 'Session Timeout Fixture',
    'email' => 'session@example.test',
    'role' => 'customer',
];
$_SESSION['last_activity'] = $now - 1799;
authEnforceIdleTimeout($now);
$sessionInsideTimeout = isset($_SESSION['user']) && $_SESSION['last_activity'] === $now;
$_SESSION['last_activity'] = $now - 1800;
authEnforceIdleTimeout($now);
$sessionExpired = !isset($_SESSION['user'])
    && isset($_SESSION['auth_flash'])
    && str_contains($_SESSION['auth_flash'], 'expired');

$rememberKeys = static function (string $login, string $remoteAddress) use (&$rateKeys, $secret): array {
    $packed = inet_pton($remoteAddress);
    $normalizedAddress = strtolower((string) inet_ntop($packed));
    $normalizedLogin = strtolower(trim($login));
    $loginHash = hash_hmac(
        'sha256',
        "login_ip\0" . $normalizedLogin . "\0" . $normalizedAddress,
        $secret
    );
    $ipHash = hash_hmac('sha256', "ip\0" . $normalizedAddress, $secret);
    $rateKeys['login_ip'][$loginHash] = true;
    $rateKeys['ip'][$ipHash] = true;
    return [$loginHash, $ipHash];
};

$recordFailure = static function (string $login, string $remoteAddress) use ($pdo, $secret, $rememberKeys): array {
    $rememberKeys($login, $remoteAddress);
    return loginRateLimitAuthenticate(
        $pdo,
        $login,
        'incorrect-password',
        $remoteAddress,
        $secret
    );
};

try {
    $customer = $pdo->prepare(
        'INSERT INTO users (full_name, email, password_hash, role, account_status)
         VALUES (:name, :email, :password_hash, \'customer\', \'active\')'
    );
    $customer->execute([
        'name' => 'Auth Security Fixture',
        'email' => $emailPrefix . 'active@example.test',
        'password_hash' => password_hash('correct-test-password', PASSWORD_DEFAULT),
    ]);
    $activeCustomerId = (int) $pdo->lastInsertId();
    $fixtureUserIds[] = $activeCustomerId;

    $freshUser = authFetchActiveUser($pdo, $activeCustomerId);
    $assert(
        $freshUser !== null && $freshUser['role'] === 'customer' && $freshUser['full_name'] === 'Auth Security Fixture',
        'authorization reads the current role and user fields from the database'
    );
    $pdo->prepare('UPDATE users SET role = \'farmer\' WHERE id = :id')->execute(['id' => $activeCustomerId]);
    $assert(
        authFetchActiveUser($pdo, $activeCustomerId)['role'] === 'farmer',
        'a role change after login is reflected by the authorization lookup'
    );
    $pdo->prepare('UPDATE users SET account_status = \'suspended\' WHERE id = :id')->execute(['id' => $activeCustomerId]);
    $assert(
        authFetchActiveUser($pdo, $activeCustomerId) === null,
        'suspended accounts are not returned as authorized users'
    );
    $pdo->prepare(
        'UPDATE users SET role = \'customer\', account_status = \'active\' WHERE id = :id'
    )->execute(['id' => $activeCustomerId]);

    $assert($sessionInsideTimeout, 'activity just inside the idle timeout keeps the session active');
    $assert($sessionExpired, 'idle sessions expire at 30 minutes and receive a sign-in notice');

    $testConfigPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'agri-auth-security-' . $suffix . '.php';
    $temporaryFiles[] = $testConfigPath;
    file_put_contents(
        $testConfigPath,
        "<?php\nreturn ['login_rate_limit_key' => '" . str_repeat('ab', 32) . "'];\n"
    );
    $configuredSecret = loginRateLimitSecret($testConfigPath);
    $assert(strlen($configuredSecret) === 32, 'a valid configured rate-limit key loads as 32 bytes');

    $missingConfigPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'agri-auth-missing-' . $suffix . '.php';
    $logPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'agri-auth-security-' . $suffix . '.log';
    $temporaryFiles[] = $logPath;
    ini_set('error_log', $logPath);
    $missingKeyRejected = false;
    try {
        loginRateLimitSecret($missingConfigPath);
    } catch (RuntimeException $exception) {
        $missingKeyRejected = $exception->getMessage() === 'Login rate limiting is not configured.';
    }
    ini_restore('error_log');
    $missingKeyLog = is_file($logPath) ? (string) file_get_contents($logPath) : '';
    $assert(
        $missingKeyRejected && str_contains($missingKeyLog, 'config/security.php is missing'),
        'a missing rate-limit key fails closed and writes a clear server log'
    );

    $pairLogin = $emailPrefix . 'pair@example.test';
    $pairIp = '198.51.100.21';
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $result = $recordFailure($pairLogin, $pairIp);
        $assert(!$result['limited'] && $result['user'] === null, 'the first five login/IP failures are counted');
    }
    $sixthAttempt = $recordFailure($pairLogin, $pairIp);
    $assert($sixthAttempt['limited'], 'a sixth failure in the same login/IP window is rate limited');
    $otherIpAttempt = $recordFailure($pairLogin, '198.51.100.22');
    $assert(!$otherIpAttempt['limited'], 'a login from a different IP has an independent pair limit');

    $resetLogin = $emailPrefix . 'active@example.test';
    $resetIp = '198.51.100.23';
    $recordFailure($resetLogin, $resetIp);
    $recordFailure($resetLogin, $resetIp);
    $recordFailure($emailPrefix . 'other@example.test', $resetIp);
    $rememberKeys($resetLogin, $resetIp);
    $successfulLogin = loginRateLimitAuthenticate(
        $pdo,
        $resetLogin,
        'correct-test-password',
        $resetIp,
        $secret
    );
    [$resetLoginHash, $resetIpHash] = $rememberKeys($resetLogin, $resetIp);
    $pairCount = $pdo->prepare(
        'SELECT COUNT(*) FROM login_rate_limit_attempts
         WHERE scope = \'login_ip\' AND subject_hash = :hash'
    );
    $pairCount->execute(['hash' => $resetLoginHash]);
    $ipCount = $pdo->prepare(
        'SELECT COUNT(*) FROM login_rate_limit_attempts
         WHERE scope = \'ip\' AND subject_hash = :hash'
    );
    $ipCount->execute(['hash' => $resetIpHash]);
    $assert(
        $successfulLogin['user']['id'] === $activeCustomerId
        && (int) $pairCount->fetchColumn() === 0
        && (int) $ipCount->fetchColumn() === 3,
        'successful login resets only its login/IP counter, not the shared IP counter'
    );

    $sharedIp = '198.51.100.24';
    $ipLimitAllowed = true;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $result = $recordFailure($emailPrefix . 'ip-' . $attempt . '@example.test', $sharedIp);
        $ipLimitAllowed = $ipLimitAllowed && !$result['limited'];
    }
    $assert($ipLimitAllowed, 'the IP-wide limit allows its first 50 failures');
    $ipLimitAttempt = $recordFailure($emailPrefix . 'ip-over-limit@example.test', $sharedIp);
    $assert($ipLimitAttempt['limited'], 'a 51st failure from one IP is rate limited');

    $concurrentLogin = $emailPrefix . 'parallel@example.test';
    $concurrentIp = '198.51.100.25';
    for ($attempt = 0; $attempt < 4; $attempt++) {
        $recordFailure($concurrentLogin, $concurrentIp);
    }
    $barrier = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'agri-auth-' . $suffix . '.go';
    $workers = [];
    $processes = [];
    for ($worker = 0; $worker < 2; $worker++) {
        $readyFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'agri-auth-' . $suffix . '-' . $worker . '.ready';
        $resultFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'agri-auth-' . $suffix . '-' . $worker . '.result';
        $temporaryFiles[] = $readyFile;
        $temporaryFiles[] = $resultFile;
        $workers[] = [$readyFile, $resultFile];
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__)
            . ' --failure-worker ' . escapeshellarg($concurrentLogin)
            . ' ' . escapeshellarg($concurrentIp)
            . ' ' . bin2hex($secret)
            . ' ' . escapeshellarg($barrier)
            . ' ' . escapeshellarg($readyFile)
            . ' ' . escapeshellarg($resultFile);
        $pipes = [];
        $processes[] = proc_open($command, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
    }
    $temporaryFiles[] = $barrier;
    $readyDeadline = microtime(true) + 15;
    while (
        (!is_file($workers[0][0]) || !is_file($workers[1][0]))
        && microtime(true) < $readyDeadline
    ) {
        usleep(10000);
    }
    if (!is_file($workers[0][0]) || !is_file($workers[1][0])) {
        throw new RuntimeException('Concurrent login workers did not reach the barrier.');
    }
    file_put_contents($barrier, 'go');
    foreach ($processes as $process) {
        if (!is_resource($process) || proc_close($process) !== 0) {
            throw new RuntimeException('A concurrent login worker failed.');
        }
    }
    $workerResults = array_map(
        static fn (array $worker): string => is_file($worker[1])
            ? (string) file_get_contents($worker[1])
            : 'missing',
        $workers
    );
    sort($workerResults);
    $assert(
        $workerResults === ['failed', 'limited'],
        'parallel failures serialize so only one request can consume the fifth attempt'
    );

    $staleLogin = $emailPrefix . 'stale@example.test';
    $staleIp = '198.51.100.26';
    [$staleLoginHash, $staleIpHash] = $rememberKeys($staleLogin, $staleIp);
    $pdo->prepare(
        'INSERT INTO login_rate_limit_attempts (scope, subject_hash, attempted_at)
         VALUES (\'login_ip\', :login_hash, UTC_TIMESTAMP(6) - INTERVAL 1 DAY),
                (\'ip\', :ip_hash, UTC_TIMESTAMP(6) - INTERVAL 1 DAY)'
    )->execute([
        'login_hash' => $staleLoginHash,
        'ip_hash' => $staleIpHash,
    ]);
    $pdo->prepare(
        'INSERT INTO login_rate_limit_locks (scope, subject_hash, last_used_at)
         VALUES (\'login_ip\', :login_hash, UTC_TIMESTAMP(6) - INTERVAL 2 DAY),
                (\'ip\', :ip_hash, UTC_TIMESTAMP(6) - INTERVAL 2 DAY)'
    )->execute([
        'login_hash' => $staleLoginHash,
        'ip_hash' => $staleIpHash,
    ]);
    $recordFailure($emailPrefix . 'cleanup-trigger@example.test', '198.51.100.27');
    $staleCount = $pdo->prepare(
        'SELECT
            (SELECT COUNT(*) FROM login_rate_limit_attempts
             WHERE subject_hash IN (:attempt_login_hash, :attempt_ip_hash))
            + (SELECT COUNT(*) FROM login_rate_limit_locks
               WHERE subject_hash IN (:lock_login_hash, :lock_ip_hash))'
    );
    $staleCount->execute([
        'attempt_login_hash' => $staleLoginHash,
        'attempt_ip_hash' => $staleIpHash,
        'lock_login_hash' => $staleLoginHash,
        'lock_ip_hash' => $staleIpHash,
    ]);
    $assert((int) $staleCount->fetchColumn() === 0, 'old login attempts and unused lock keys are deleted');
} finally {
    foreach ($rateKeys as $scope => $hashes) {
        foreach (array_keys($hashes) as $hash) {
            $deleteAttempts = $pdo->prepare(
                'DELETE FROM login_rate_limit_attempts WHERE scope = :scope AND subject_hash = :hash'
            );
            $deleteAttempts->execute(['scope' => $scope, 'hash' => $hash]);
            $deleteLock = $pdo->prepare(
                'DELETE FROM login_rate_limit_locks WHERE scope = :scope AND subject_hash = :hash'
            );
            $deleteLock->execute(['scope' => $scope, 'hash' => $hash]);
        }
    }
    foreach ($fixtureUserIds as $userId) {
        $deleteUser = $pdo->prepare('DELETE FROM users WHERE id = :id');
        $deleteUser->execute(['id' => $userId]);
    }
    foreach ($temporaryFiles as $temporaryFile) {
        if (is_file($temporaryFile)) {
            unlink($temporaryFile);
        }
    }
}

echo "Completed {$checks} authorization and login-rate-limit checks.\n";
