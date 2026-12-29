<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/checkout.php';
require_once __DIR__ . '/../includes/customer_dashboard.php';
require_once __DIR__ . '/../includes/farmer_products.php';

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

if (($argv[1] ?? '') === '--worker') {
    [, , $customerId, $orderId, $barrier, $ready, $resultFile] = $argv;
    file_put_contents($ready, 'ready');
    $deadline = microtime(true) + 15;
    while (!is_file($barrier) && microtime(true) < $deadline) {
        usleep(10000);
    }
    if (!is_file($barrier)) {
        file_put_contents($resultFile, 'timeout');
        exit(3);
    }

    try {
        $pdo = $connect();
        customerCancelOrder($pdo, (int) $customerId, (int) $orderId);
        file_put_contents($resultFile, 'success');
    } catch (CustomerOrderNotCancellable $exception) {
        file_put_contents($resultFile, 'not-cancellable');
    } catch (Throwable $exception) {
        file_put_contents($resultFile, 'error:' . get_class($exception) . ':' . $exception->getMessage());
        exit(4);
    }
    exit;
}

$pdo = $connect();
$suffix = bin2hex(random_bytes(6));
$prefix = 'cancel-' . $suffix . '-';
$fixtureUserIds = [];
$fixtureAddressIds = [];
$fixtureProductIds = [];
$fixtureOrderIds = [];
$temporaryFiles = [];
$checks = 0;

$assert = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
    $checks++;
    echo "PASS: {$message}\n";
};

$createUser = static function (string $role, string $status = 'active') use ($pdo, $prefix, &$fixtureUserIds): int {
    $statement = $pdo->prepare(
        'INSERT INTO users (full_name, email, password_hash, role, account_status)
         VALUES (:name, :email, :password_hash, :role, :status)'
    );
    $statement->execute([
        'name' => 'Cancel Fixture ' . ucfirst($role),
        'email' => $prefix . bin2hex(random_bytes(4)) . '@example.test',
        'password_hash' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
        'role' => $role,
        'status' => $status,
    ]);
    $id = (int) $pdo->lastInsertId();
    $fixtureUserIds[] = $id;
    return $id;
};

$createAddress = static function (int $userId) use ($pdo, &$fixtureAddressIds): int {
    $statement = $pdo->prepare(
        'INSERT INTO addresses (user_id, region, city, detailed_address)
         VALUES (:user_id, \'Test Region\', \'Test City\', \'Cancel fixture address\')'
    );
    $statement->execute(['user_id' => $userId]);
    $id = (int) $pdo->lastInsertId();
    $fixtureAddressIds[] = $id;
    return $id;
};

$createProduct = static function (
    int $farmerId,
    int $categoryId,
    string $name,
    string $stock,
    string $price = '5.00',
    string $status = 'available',
    int $soldOutAuto = 0
) use ($pdo, &$fixtureProductIds): int {
    $statement = $pdo->prepare(
        'INSERT INTO products
            (farmer_id, category_id, product_name, price, quantity_available, unit, status, sold_out_auto)
         VALUES (:farmer_id, :category_id, :name, :price, :stock, \'kg\', :status, :sold_out_auto)'
    );
    $statement->execute([
        'farmer_id' => $farmerId,
        'category_id' => $categoryId,
        'name' => $name,
        'price' => $price,
        'stock' => $stock,
        'status' => $status,
        'sold_out_auto' => $soldOutAuto,
    ]);
    $id = (int) $pdo->lastInsertId();
    $fixtureProductIds[] = $id;
    return $id;
};

$fetchProduct = static function (int $productId) use ($pdo): array {
    $statement = $pdo->prepare(
        'SELECT quantity_available, status, sold_out_auto FROM products WHERE id = :id'
    );
    $statement->execute(['id' => $productId]);
    return $statement->fetch();
};

$fetchOrder = static function (int $orderId) use ($pdo): array {
    $statement = $pdo->prepare('SELECT order_status FROM orders WHERE id = :id');
    $statement->execute(['id' => $orderId]);
    return $statement->fetch();
};

$runDashboardHttpChecks = static function (
    int $customerOne,
    int $pendingOrderId,
    int $confirmedOrderId,
    int $otherCustomerOrderId
) use ($databaseName, $host, $username, $password, $assert): void {
    $repo = dirname(__DIR__);
    $tempRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'agri-cancel-http-' . bin2hex(random_bytes(6));
    $sessionDir = $tempRoot . DIRECTORY_SEPARATOR . 'sessions';
    $includesDir = $tempRoot . DIRECTORY_SEPARATOR . 'includes';
    $configDir = $tempRoot . DIRECTORY_SEPARATOR . 'config';
    foreach ([$sessionDir, $includesDir, $configDir] as $dir) {
        if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create temporary dashboard HTTP test directories.');
        }
    }

    $copies = [
        $repo . DIRECTORY_SEPARATOR . 'customer-dashboard.php' => $tempRoot . DIRECTORY_SEPARATOR . 'customer-dashboard.php',
        $repo . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php' => $includesDir . DIRECTORY_SEPARATOR . 'auth.php',
        $repo . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'customer_dashboard.php' => $includesDir . DIRECTORY_SEPARATOR . 'customer_dashboard.php',
        $repo . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php' => $configDir . DIRECTORY_SEPARATOR . 'database.php',
    ];
    foreach ($copies as $src => $dst) {
        if (!copy($src, $dst)) {
            throw new RuntimeException('Could not prepare isolated dashboard test copy.');
        }
    }

    $testAuthPath = $includesDir . DIRECTORY_SEPARATOR . 'auth.php';
    $testAuth = str_replace(
        '    session_start();',
        '    session_save_path(' . var_export($sessionDir, true) . ");\n    session_start();",
        (string) file_get_contents($testAuthPath),
        $count
    );
    if ($count !== 1 || file_put_contents($testAuthPath, $testAuth) === false) {
        throw new RuntimeException('Could not configure isolated session path.');
    }

    $testConfigPath = $configDir . DIRECTORY_SEPARATOR . 'database.php';
    $testConfig = str_replace(
        [
            '$host = \'localhost\';',
            '$database = \'agriculture_marketplace\';',
            '$username = \'root\';',
            '$password = \'\';',
        ],
        [
            '$host = ' . var_export($host, true) . ';',
            '$database = ' . var_export($databaseName, true) . ';',
            '$username = ' . var_export($username, true) . ';',
            '$password = ' . var_export($password, true) . ';',
        ],
        (string) file_get_contents($testConfigPath)
    );
    if (file_put_contents($testConfigPath, $testConfig) === false) {
        throw new RuntimeException('Could not configure isolated database settings.');
    }

    $csrfToken = bin2hex(random_bytes(32));
    $bootstrap = $tempRoot . DIRECTORY_SEPARATOR . 'bootstrap.php';
    file_put_contents(
        $bootstrap,
        "<?php\nrequire_once __DIR__ . '/includes/auth.php';\n"
            . '$_SESSION["user"] = ["id" => ' . $customerOne . ', "full_name" => "HTTP Buyer", "email" => "http@example.test", "role" => "customer"];' . "\n"
            . '$_SESSION["csrf_token"] = ' . var_export($csrfToken, true) . ";\n"
            . "session_write_close();\n"
            . "echo session_name() . '=' . session_id();\n"
    );

    $socket = stream_socket_server('tcp://127.0.0.1:0', $errNo, $errStr);
    if (!is_resource($socket)) {
        throw new RuntimeException('Could not bind local test port: ' . $errStr);
    }
    $addr = stream_socket_get_name($socket, false);
    fclose($socket);
    $port = (int) substr((string) $addr, strrpos((string) $addr, ':') + 1);
    $baseUrl = 'http://127.0.0.1:' . $port;

    $server = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $tempRoot],
        [
            0 => ['file', 'NUL', 'r'],
            1 => ['file', $tempRoot . DIRECTORY_SEPARATOR . 'server.out.log', 'a'],
            2 => ['file', $tempRoot . DIRECTORY_SEPARATOR . 'server.err.log', 'a'],
        ],
        $pipes
    );
    if (!is_resource($server)) {
        throw new RuntimeException('Could not start isolated PHP server.');
    }

    try {
        $ready = false;
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $conn = @fsockopen('127.0.0.1', $port, $eNo, $eStr, 0.1);
            if (is_resource($conn)) {
                fclose($conn);
                $ready = true;
                break;
            }
            usleep(20000);
        }
        if (!$ready) {
            throw new RuntimeException('Isolated PHP server did not start.');
        }

        $cookie = trim((string) file_get_contents($baseUrl . '/bootstrap.php'));
        $request = static function (string $method, ?array $data = null) use ($baseUrl, $cookie): array {
            $headers = "Cookie: {$cookie}\r\n";
            $content = '';
            if ($method === 'POST') {
                $headers .= "Content-Type: application/x-www-form-urlencoded\r\n";
                $content = http_build_query($data ?? []);
            }
            $ctx = stream_context_create([
                'http' => [
                    'method' => $method,
                    'header' => $headers,
                    'content' => $content,
                    'ignore_errors' => true,
                    'follow_location' => 0,
                    'max_redirects' => 0,
                    'timeout' => 10,
                ],
            ]);
            $body = (string) file_get_contents($baseUrl . '/customer-dashboard.php', false, $ctx);
            $status = $http_response_header[0] ?? '';
            $location = '';
            foreach ($http_response_header ?? [] as $header) {
                if (stripos($header, 'Location:') === 0) {
                    $location = trim(substr($header, strlen('Location:')));
                }
            }
            return ['status' => $status, 'location' => $location, 'body' => $body];
        };

        $get = $request('GET');
        $assert(str_contains($get['status'], '200'), 'dashboard GET loads for signed-in customer');
        $hasPendingForm = preg_match(
            '/name="action"\s+value="cancel_order".*?name="order_id"\s+value="' . $pendingOrderId . '"/s',
            $get['body']
        ) === 1;
        $hasConfirmedForm = preg_match(
            '/name="action"\s+value="cancel_order".*?name="order_id"\s+value="' . $confirmedOrderId . '"/s',
            $get['body']
        ) === 1;
        $assert($hasPendingForm && !$hasConfirmedForm, 'cancel button renders only for pending orders');

        $badCsrf = $request('POST', [
            'csrf_token' => str_repeat('0', 64),
            'action' => 'cancel_order',
            'order_id' => (string) $pendingOrderId,
        ]);
        $assert(str_contains($badCsrf['status'], '403'), 'cancel POST rejects invalid CSRF token with 403');

        $otherOrder = $request('POST', [
            'csrf_token' => $csrfToken,
            'action' => 'cancel_order',
            'order_id' => (string) $otherCustomerOrderId,
        ]);
        $assert(str_contains($otherOrder['status'], '404'), 'cancel POST rejects another customer order with 404');

        $confirmedOrder = $request('POST', [
            'csrf_token' => $csrfToken,
            'action' => 'cancel_order',
            'order_id' => (string) $confirmedOrderId,
        ]);
        $assert(str_contains($confirmedOrder['status'], '409'), 'cancel POST rejects confirmed order with 409');

        $okCancel = $request('POST', [
            'csrf_token' => $csrfToken,
            'action' => 'cancel_order',
            'order_id' => (string) $pendingOrderId,
        ]);
        $assert(
            str_contains($okCancel['status'], '303') && $okCancel['location'] === 'customer-dashboard.php#orders',
            'cancel POST succeeds with 303 redirect to #orders'
        );

        $repeatCancel = $request('POST', [
            'csrf_token' => $csrfToken,
            'action' => 'cancel_order',
            'order_id' => (string) $pendingOrderId,
        ]);
        $assert(str_contains($repeatCancel['status'], '409'), 'repeat cancel POST on cancelled order returns 409');
    } finally {
        $status = proc_get_status($server);
        if ($status['running']) {
            proc_terminate($server, 9);
            $stopDeadline = microtime(true) + 3;
            do {
                usleep(20000);
                $status = proc_get_status($server);
            } while ($status['running'] && microtime(true) < $stopDeadline);
        }
        proc_close($server);
        $removeTree = static function (string $path) use (&$removeTree): void {
            if (!is_dir($path)) {
                if (is_file($path)) {
                    unlink($path);
                }
                return;
            }
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $removeTree($path . DIRECTORY_SEPARATOR . $entry);
                }
            }
            rmdir($path);
        };
        $removeTree($tempRoot);
    }
};

try {
    $categoryId = (int) $pdo->query(
        'SELECT id FROM categories WHERE category_name = \'Vegetables\' LIMIT 1'
    )->fetchColumn();
    if ($categoryId < 1) {
        throw new RuntimeException('The test database must contain seeded categories.');
    }

    $customerOne = $createUser('customer');
    $customerTwo = $createUser('customer');
    $farmerOne = $createUser('farmer');
    $farmerTwo = $createUser('farmer');
    $addressOne = $createAddress($customerOne);
    $addressTwo = $createAddress($customerTwo);

    // 1. Multi-farmer pending order: one sold out by checkout (auto-reactivate), one still available.
    $soldOutProduct = $createProduct($farmerOne, $categoryId, $prefix . 'sold-out', '2.500', '4.00');
    $partialProduct = $createProduct($farmerTwo, $categoryId, $prefix . 'partial', '5.000', '6.00');
    $multiOrderId = checkoutCreateOrder(
        $pdo,
        $customerOne,
        $addressOne,
        null,
        [$soldOutProduct => '2.5', $partialProduct => '1.25'],
        [$soldOutProduct => '4.00', $partialProduct => '6.00'],
        bin2hex(random_bytes(32))
    );
    $fixtureOrderIds[] = $multiOrderId;

    $soldOutBeforeCancel = $fetchProduct($soldOutProduct);
    $partialBeforeCancel = $fetchProduct($partialProduct);
    $assert(
        $soldOutBeforeCancel['quantity_available'] === '0.000'
        && $soldOutBeforeCancel['status'] === 'unavailable'
        && (int) $soldOutBeforeCancel['sold_out_auto'] === 1,
        'checkout sets sold_out_auto = 1 and status = unavailable when selling out'
    );
    $assert(
        $partialBeforeCancel['quantity_available'] === '3.750'
        && $partialBeforeCancel['status'] === 'available'
        && (int) $partialBeforeCancel['sold_out_auto'] === 0,
        'checkout leaves partial product available with sold_out_auto = 0'
    );

    customerCancelOrder($pdo, $customerOne, $multiOrderId);
    $soldOutAfterCancel = $fetchProduct($soldOutProduct);
    $partialAfterCancel = $fetchProduct($partialProduct);
    $itemCountAfter = $pdo->prepare('SELECT COUNT(*) FROM order_items WHERE order_id = :id');
    $itemCountAfter->execute(['id' => $multiOrderId]);
    $assert(
        $fetchOrder($multiOrderId)['order_status'] === 'cancelled'
        && (int) $itemCountAfter->fetchColumn() === 2,
        'cancelling own pending order marks it cancelled and preserves order_items'
    );
    $assert(
        $soldOutAfterCancel['quantity_available'] === '2.500'
        && $soldOutAfterCancel['status'] === 'available'
        && (int) $soldOutAfterCancel['sold_out_auto'] === 0,
        'cancelling restores sold-out product stock and reactivates when sold_out_auto = 1'
    );
    $assert(
        $partialAfterCancel['quantity_available'] === '5.000'
        && $partialAfterCancel['status'] === 'available'
        && (int) $partialAfterCancel['sold_out_auto'] === 0,
        'cancelling restores partial decimal stock across farmers'
    );

    // 2. Ownership check: customerTwo cannot cancel customerOne's pending order.
    $otherProduct = $createProduct($farmerOne, $categoryId, $prefix . 'other', '3.000', '5.00');
    $otherOrderId = checkoutCreateOrder(
        $pdo,
        $customerTwo,
        $addressTwo,
        null,
        [$otherProduct => '1'],
        [$otherProduct => '5.00'],
        bin2hex(random_bytes(32))
    );
    $fixtureOrderIds[] = $otherOrderId;
    $wrongOwnerRejected = false;
    try {
        customerCancelOrder($pdo, $customerOne, $otherOrderId);
    } catch (CustomerOrderNotFound $exception) {
        $wrongOwnerRejected = true;
    }
    $assert(
        $wrongOwnerRejected
        && $fetchOrder($otherOrderId)['order_status'] === 'pending'
        && $fetchProduct($otherProduct)['quantity_available'] === '2.000',
        'cannot cancel another customer order and stock stays untouched'
    );

    // 3. Non-pending statuses cannot be cancelled by a customer.
    foreach (['confirmed', 'processing', 'shipped', 'delivered', 'cancelled'] as $nonPendingStatus) {
        $statusProduct = $createProduct($farmerOne, $categoryId, $prefix . $nonPendingStatus, '4.000', '2.00');
        $statusOrderId = checkoutCreateOrder(
            $pdo,
            $customerOne,
            $addressOne,
            null,
            [$statusProduct => '1'],
            [$statusProduct => '2.00'],
            bin2hex(random_bytes(32))
        );
        $fixtureOrderIds[] = $statusOrderId;
        $pdo->prepare('UPDATE orders SET order_status = :status WHERE id = :id')
            ->execute(['status' => $nonPendingStatus, 'id' => $statusOrderId]);

        $rejected = false;
        try {
            customerCancelOrder($pdo, $customerOne, $statusOrderId);
        } catch (CustomerOrderNotCancellable $exception) {
            $rejected = true;
        }
        $assert(
            $rejected
            && $fetchOrder($statusOrderId)['order_status'] === $nonPendingStatus
            && $fetchProduct($statusProduct)['quantity_available'] === '3.000',
            "cannot cancel {$nonPendingStatus} order and stock is not changed"
        );
    }

    // 4. Sold out by checkout, then farmer EDITS product -> do NOT reactivate on cancel.
    $editedProduct = $createProduct($farmerOne, $categoryId, $prefix . 'edited', '1.000', '5.00');
    $editedOrderId = checkoutCreateOrder(
        $pdo,
        $customerOne,
        $addressOne,
        null,
        [$editedProduct => '1'],
        [$editedProduct => '5.00'],
        bin2hex(random_bytes(32))
    );
    $fixtureOrderIds[] = $editedOrderId;
    // Mirror the exact farmer-dashboard.php edit UPDATE (including sold_out_auto = 0).
    $farmerEdit = $pdo->prepare(
        'UPDATE products
         SET price = 5.50, sold_out_auto = 0
         WHERE id = :id AND farmer_id = :farmer_id'
    );
    $farmerEdit->execute(['id' => $editedProduct, 'farmer_id' => $farmerOne]);
    customerCancelOrder($pdo, $customerOne, $editedOrderId);
    $editedAfter = $fetchProduct($editedProduct);
    $assert(
        $editedAfter['quantity_available'] === '1.000'
        && $editedAfter['status'] === 'unavailable'
        && (int) $editedAfter['sold_out_auto'] === 0,
        'edited sold-out product restores stock without reactivating'
    );

    // 5. Sold out by checkout, then farmer UNLISTS product -> do NOT reactivate on cancel.
    $unlistedProduct = $createProduct($farmerOne, $categoryId, $prefix . 'unlisted', '1.500', '5.00');
    $unlistedOrderId = checkoutCreateOrder(
        $pdo,
        $customerOne,
        $addressOne,
        null,
        [$unlistedProduct => '1.5'],
        [$unlistedProduct => '5.00'],
        bin2hex(random_bytes(32))
    );
    $fixtureOrderIds[] = $unlistedOrderId;
    $unlistResult = farmerDeleteOrUnlistProduct($pdo, $farmerOne, $unlistedProduct);
    $assert(
        $unlistResult !== null && !$unlistResult['removed'] && (int) $fetchProduct($unlistedProduct)['sold_out_auto'] === 0,
        'farmer unlisting clears sold_out_auto'
    );
    customerCancelOrder($pdo, $customerOne, $unlistedOrderId);
    $unlistedAfter = $fetchProduct($unlistedProduct);
    $assert(
        $unlistedAfter['quantity_available'] === '1.500'
        && $unlistedAfter['status'] === 'unavailable'
        && (int) $unlistedAfter['sold_out_auto'] === 0,
        'unlisted sold-out product restores stock without reactivating'
    );

    // 6. Draft / rejected products and suspended farmer's sold-out product are NOT reactivated.
    foreach (['draft', 'rejected'] as $disabledStatus) {
        $disabledProduct = $createProduct($farmerOne, $categoryId, $prefix . $disabledStatus, '0.000', '3.00', $disabledStatus, 0);
        $disabledOrderStmt = $pdo->prepare(
            'INSERT INTO orders
                (customer_id, address_id, delivery_region, delivery_city, delivery_address, total_amount, order_status)
             VALUES (:cid, :aid, \'Test Region\', \'Test City\', \'Addr\', 3.00, \'pending\')'
        );
        $disabledOrderStmt->execute(['cid' => $customerOne, 'aid' => $addressOne]);
        $disabledOrderId = (int) $pdo->lastInsertId();
        $fixtureOrderIds[] = $disabledOrderId;
        $pdo->prepare(
            'INSERT INTO order_items (order_id, product_id, quantity, unit_price, subtotal)
             VALUES (:oid, :pid, 1.000, 3.00, 3.00)'
        )->execute(['oid' => $disabledOrderId, 'pid' => $disabledProduct]);

        customerCancelOrder($pdo, $customerOne, $disabledOrderId);
        $disabledAfter = $fetchProduct($disabledProduct);
        $assert(
            $disabledAfter['quantity_available'] === '1.000'
            && $disabledAfter['status'] === $disabledStatus,
            "{$disabledStatus} product restores stock without reactivating"
        );
    }

    $suspendedFarmer = $createUser('farmer', 'active');
    $suspendedFarmerProduct = $createProduct($suspendedFarmer, $categoryId, $prefix . 'susp-farmer', '2.000', '4.00');
    $suspendedFarmerOrderId = checkoutCreateOrder(
        $pdo,
        $customerOne,
        $addressOne,
        null,
        [$suspendedFarmerProduct => '2'],
        [$suspendedFarmerProduct => '4.00'],
        bin2hex(random_bytes(32))
    );
    $fixtureOrderIds[] = $suspendedFarmerOrderId;
    $pdo->prepare('UPDATE users SET account_status = \'suspended\' WHERE id = :id')
        ->execute(['id' => $suspendedFarmer]);
    customerCancelOrder($pdo, $customerOne, $suspendedFarmerOrderId);
    $suspendedFarmerAfter = $fetchProduct($suspendedFarmerProduct);
    $assert(
        $suspendedFarmerAfter['quantity_available'] === '2.000'
        && $suspendedFarmerAfter['status'] === 'unavailable'
        && (int) $suspendedFarmerAfter['sold_out_auto'] === 0,
        'suspended farmer sold-out product restores stock without reactivating and clears sold_out_auto'
    );

    // 7. Concurrent double-cancel of the same pending order restores stock exactly once.
    $raceProduct = $createProduct($farmerOne, $categoryId, $prefix . 'race', '3.000', '5.00');
    $raceOrderId = checkoutCreateOrder(
        $pdo,
        $customerOne,
        $addressOne,
        null,
        [$raceProduct => '2.5'],
        [$raceProduct => '5.00'],
        bin2hex(random_bytes(32))
    );
    $fixtureOrderIds[] = $raceOrderId;
    $barrier = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'agri-cancel-race-' . $suffix . '.go';
    $temporaryFiles[] = $barrier;
    $workerFiles = [];
    $processes = [];
    for ($i = 0; $i < 2; $i++) {
        $readyFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'agri-cancel-race-' . $suffix . '-' . $i . '.ready';
        $resultFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'agri-cancel-race-' . $suffix . '-' . $i . '.result';
        $temporaryFiles[] = $readyFile;
        $temporaryFiles[] = $resultFile;
        $workerFiles[] = [$readyFile, $resultFile];
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__)
            . ' --worker ' . $customerOne
            . ' ' . $raceOrderId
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
    $deadline = microtime(true) + 15;
    while ((!is_file($workerFiles[0][0]) || !is_file($workerFiles[1][0])) && microtime(true) < $deadline) {
        usleep(10000);
    }
    if (!is_file($workerFiles[0][0]) || !is_file($workerFiles[1][0])) {
        throw new RuntimeException('Concurrent cancellation workers did not reach the barrier.');
    }
    file_put_contents($barrier, 'go');
    foreach ($processes as $process) {
        proc_close($process);
    }
    $results = array_map(
        static fn (array $files): string => is_file($files[1]) ? (string) file_get_contents($files[1]) : 'missing',
        $workerFiles
    );
    sort($results);
    $assert(
        $results === ['not-cancellable', 'success'],
        'two concurrent cancellations yield exactly one success and one not-cancellable'
    );
    $raceAfter = $fetchProduct($raceProduct);
    $assert(
        $fetchOrder($raceOrderId)['order_status'] === 'cancelled'
        && $raceAfter['quantity_available'] === '3.000',
        'concurrent cancellation restores stock exactly once'
    );

    // 8. Rendered dashboard HTTP checks (button visibility, CSRF 403, ownership 404, confirmed 409, PRG 303, repeat 409).
    $httpProduct = $createProduct($farmerOne, $categoryId, $prefix . 'http', '2.000', '3.00');
    $httpPendingOrder = checkoutCreateOrder(
        $pdo,
        $customerOne,
        $addressOne,
        null,
        [$httpProduct => '1'],
        [$httpProduct => '3.00'],
        bin2hex(random_bytes(32))
    );
    $fixtureOrderIds[] = $httpPendingOrder;
    $httpConfirmedOrder = checkoutCreateOrder(
        $pdo,
        $customerOne,
        $addressOne,
        null,
        [$httpProduct => '0.5'],
        [$httpProduct => '3.00'],
        bin2hex(random_bytes(32))
    );
    $fixtureOrderIds[] = $httpConfirmedOrder;
    $pdo->prepare('UPDATE orders SET order_status = \'confirmed\' WHERE id = :id')
        ->execute(['id' => $httpConfirmedOrder]);

    $runDashboardHttpChecks($customerOne, $httpPendingOrder, $httpConfirmedOrder, $otherOrderId);
    $assert(
        $fetchOrder($httpPendingOrder)['order_status'] === 'cancelled'
        && $fetchProduct($httpProduct)['quantity_available'] === '1.500',
        'HTTP cancellation transitions order and restores stock once'
    );
} finally {
    if ($fixtureOrderIds !== []) {
        $ids = implode(',', array_map('intval', $fixtureOrderIds));
        $pdo->exec('DELETE FROM order_items WHERE order_id IN (' . $ids . ')');
        $pdo->exec('DELETE FROM orders WHERE id IN (' . $ids . ')');
    }
    if ($fixtureProductIds !== []) {
        $pdo->exec('DELETE FROM products WHERE id IN (' . implode(',', array_map('intval', $fixtureProductIds)) . ')');
    }
    foreach ($fixtureAddressIds as $addressId) {
        $pdo->prepare('DELETE FROM addresses WHERE id = :id')->execute(['id' => $addressId]);
    }
    foreach ($fixtureUserIds as $userId) {
        $pdo->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $userId]);
    }
    foreach ($temporaryFiles as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
}

echo "Completed {$checks} order cancellation checks.\n";
