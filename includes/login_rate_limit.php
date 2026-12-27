<?php
declare(strict_types=1);

function loginRateLimitSecret(?string $configPath = null): string
{
    $configPath ??= __DIR__ . '/../config/security.php';
    if (!is_file($configPath)) {
        error_log(
            'Login rate limiting is unavailable: config/security.php is missing. '
            . 'Copy config/security.example.php and configure a 64-character hexadecimal key.'
        );
        throw new RuntimeException('Login rate limiting is not configured.');
    }

    $config = require $configPath;
    $key = is_array($config) ? ($config['login_rate_limit_key'] ?? null) : null;
    if (!is_string($key) || !preg_match('/^[a-f0-9]{64}$/D', $key)) {
        error_log(
            'Login rate limiting is unavailable: config/security.php must contain '
            . 'a 64-character hexadecimal login_rate_limit_key.'
        );
        throw new RuntimeException('Login rate limiting is not configured.');
    }

    return hex2bin($key);
}

function loginRateLimitAuthenticate(
    PDO $pdo,
    string $login,
    string $password,
    string $remoteAddress,
    string $secret
): array {
    if (strlen($secret) !== 32) {
        throw new InvalidArgumentException('Login rate-limit key must contain 32 bytes.');
    }

    $packedAddress = @inet_pton($remoteAddress);
    if (!is_string($packedAddress)) {
        throw new InvalidArgumentException('A valid remote client address is required for login.');
    }

    $normalizedAddress = strtolower((string) inet_ntop($packedAddress));
    $normalizedLogin = strtolower(trim($login));
    $loginHash = hash_hmac(
        'sha256',
        "login_ip\0" . $normalizedLogin . "\0" . $normalizedAddress,
        $secret
    );
    $ipHash = hash_hmac('sha256', "ip\0" . $normalizedAddress, $secret);

    $pdo->exec(
        'DELETE FROM login_rate_limit_attempts
         WHERE attempted_at < UTC_TIMESTAMP(6) - INTERVAL 15 MINUTE'
    );
    $pdo->exec(
        'DELETE FROM login_rate_limit_locks
         WHERE last_used_at < UTC_TIMESTAMP(6) - INTERVAL 1 DAY'
    );

    $pdo->beginTransaction();
    try {
        $lockBuckets = $pdo->prepare(
            'INSERT INTO login_rate_limit_locks (scope, subject_hash, last_used_at)
             VALUES (\'login_ip\', :login_hash, UTC_TIMESTAMP(6)),
                    (\'ip\', :ip_hash, UTC_TIMESTAMP(6))
             ON DUPLICATE KEY UPDATE last_used_at = UTC_TIMESTAMP(6)'
        );
        $lockBuckets->execute([
            'login_hash' => $loginHash,
            'ip_hash' => $ipHash,
        ]);

        $lockedBuckets = $pdo->prepare(
            'SELECT scope, subject_hash
             FROM login_rate_limit_locks
             WHERE (scope = \'login_ip\' AND subject_hash = :login_hash)
                OR (scope = \'ip\' AND subject_hash = :ip_hash)
             ORDER BY scope, subject_hash
             FOR UPDATE'
        );
        $lockedBuckets->execute([
            'login_hash' => $loginHash,
            'ip_hash' => $ipHash,
        ]);
        if (count($lockedBuckets->fetchAll()) !== 2) {
            throw new RuntimeException('Login rate-limit lock buckets could not be acquired.');
        }

        $countAttempts = $pdo->prepare(
            'SELECT COUNT(*)
             FROM login_rate_limit_attempts
             WHERE scope = :scope
               AND subject_hash = :subject_hash
               AND attempted_at >= UTC_TIMESTAMP(6) - INTERVAL 15 MINUTE'
        );
        $countAttempts->execute([
            'scope' => 'login_ip',
            'subject_hash' => $loginHash,
        ]);
        $loginFailures = (int) $countAttempts->fetchColumn();
        $countAttempts->execute([
            'scope' => 'ip',
            'subject_hash' => $ipHash,
        ]);
        $ipFailures = (int) $countAttempts->fetchColumn();
        if ($loginFailures >= 5 || $ipFailures >= 50) {
            $pdo->commit();
            return ['limited' => true, 'user' => null];
        }

        $accountStatement = $pdo->prepare(
            'SELECT id, full_name, email, password_hash, role, account_status
             FROM users
             WHERE email = :email
             LIMIT 1'
        );
        $accountStatement->execute(['email' => $normalizedLogin]);
        $account = $accountStatement->fetch();
        $dummyPasswordHash = '$2y$10$QjECDdMo9opweQiyToY/JOo9dpIW6idmNpcJI.eZhC/GImhbzJIkC';
        $passwordHash = is_array($account)
            ? (string) $account['password_hash']
            : $dummyPasswordHash;
        $passwordMatches = password_verify($password, $passwordHash);
        $authenticated = is_array($account)
            && $passwordMatches
            && $password !== ''
            && strlen($password) <= 72
            && $account['account_status'] === 'active';

        if ($authenticated) {
            $resetLoginFailures = $pdo->prepare(
                'DELETE FROM login_rate_limit_attempts
                 WHERE scope = \'login_ip\' AND subject_hash = :login_hash'
            );
            $resetLoginFailures->execute(['login_hash' => $loginHash]);
            $pdo->commit();

            return [
                'limited' => false,
                'user' => [
                    'id' => (int) $account['id'],
                    'full_name' => (string) $account['full_name'],
                    'email' => (string) $account['email'],
                    'role' => (string) $account['role'],
                ],
            ];
        }

        $recordFailures = $pdo->prepare(
            'INSERT INTO login_rate_limit_attempts (scope, subject_hash, attempted_at)
             VALUES (\'login_ip\', :login_hash, UTC_TIMESTAMP(6)),
                    (\'ip\', :ip_hash, UTC_TIMESTAMP(6))'
        );
        $recordFailures->execute([
            'login_hash' => $loginHash,
            'ip_hash' => $ipHash,
        ]);
        $pdo->commit();

        return ['limited' => false, 'user' => null];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
