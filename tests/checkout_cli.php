<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/checkout.php';
require_once __DIR__ . '/../includes/farmer_products.php';
require_once __DIR__ . '/../includes/auth.php';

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
    [, , $customerId, $addressId, $productId, $token, $barrier, $ready, $resultFile] = $argv;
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
        $id = checkoutCreateOrder(
            $pdo,
            (int) $customerId,
            (int) $addressId,
            null,
            [(int) $productId => '1'],
            [(int) $productId => '1.00'],
            $token
        );
        file_put_contents($resultFile, 'success:' . $id);
    } catch (CheckoutStockUnavailable $exception) {
        file_put_contents($resultFile, 'stock-unavailable');
    } catch (Throwable $exception) {
        file_put_contents($resultFile, 'error:' . get_class($exception));
        exit(4);
    }
    exit;
}

$pdo = $connect();
$suffix = bin2hex(random_bytes(6));
$emailPrefix = 'step3-' . $suffix . '-';
$fixtureUserIds = [];
$fixtureProductIds = [];
$fixtureOrderIds = [];
$fixtureAddressIds = [];
$temporaryFiles = [];
$checks = 0;

$assert = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
    $checks++;
    echo "PASS: {$message}\n";
};

$createUser = static function (string $email, string $role, string $status) use ($pdo): int {
    $statement = $pdo->prepare(
        'INSERT INTO users (full_name, email, password_hash, role, account_status)
         VALUES (:name, :email, :password_hash, :role, :status)'
    );
    $statement->execute([
        'name' => 'Step 3 Fixture',
        'email' => $email,
        'password_hash' => password_hash(bin2hex(random_bytes(12)), PASSWORD_DEFAULT),
        'role' => $role,
        'status' => $status,
    ]);
    return (int) $pdo->lastInsertId();
};

$createAddress = static function (int $userId) use ($pdo): int {
    $statement = $pdo->prepare(
        'INSERT INTO addresses (user_id, region, city, detailed_address)
         VALUES (:user_id, \'Test Region\', \'Test City\', \'CLI fixture address\')'
    );
    $statement->execute(['user_id' => $userId]);
    return (int) $pdo->lastInsertId();
};

$createProduct = static function (int $farmerId, int $categoryId, string $name, string $stock, string $price) use ($pdo): int {
    $statement = $pdo->prepare(
        'INSERT INTO products
            (farmer_id, category_id, product_name, price, quantity_available, unit, status)
         VALUES (:farmer_id, :category_id, :name, :price, :stock, \'unit\', \'available\')'
    );
    $statement->execute([
        'farmer_id' => $farmerId,
        'category_id' => $categoryId,
        'name' => $name,
        'price' => $price,
        'stock' => $stock,
    ]);
    return (int) $pdo->lastInsertId();
};

try {
    $_SESSION['csrf_token'] = str_repeat('a', 64);
    $assert(verifyCsrfToken(str_repeat('a', 64)), 'accepts a matching CSRF token');
    $assert(!verifyCsrfToken(str_repeat('b', 64)), 'rejects a mismatched CSRF token');

    $quoteSecret = str_repeat('c', 32);
    $quote = [
        '1' => [
            'price' => '3.50',
            'signature' => hash_hmac('sha256', '1:3.50', $quoteSecret),
        ],
    ];
    $normalizedQuote = checkoutNormalizePrices(
        json_encode($quote, JSON_THROW_ON_ERROR),
        [1 => '1'],
        $quoteSecret
    );
    $assert($normalizedQuote[1] === '3.50', 'accepts an authentic price quote');
    $quote['1']['price'] = '1.00';
    $tamperedQuote = checkoutNormalizePrices(
        json_encode($quote, JSON_THROW_ON_ERROR),
        [1 => '1'],
        $quoteSecret
    );
    $assert($tamperedQuote[1] === null, 'rejects a modified client price quote for confirmation');

    $categoryQuery = $pdo->query('SELECT id FROM categories WHERE category_name = \'Vegetables\' LIMIT 1');
    $categoryId = (int) $categoryQuery->fetchColumn();
    if ($categoryId < 1) {
        throw new RuntimeException('The test database must contain seeded categories.');
    }

    $buyerOne = $createUser($emailPrefix . 'buyer-one@example.test', 'customer', 'active');
    $buyerTwo = $createUser($emailPrefix . 'buyer-two@example.test', 'customer', 'active');
    $suspendedBuyer = $createUser($emailPrefix . 'suspended@example.test', 'customer', 'suspended');
    $farmerOne = $createUser($emailPrefix . 'farmer-one@example.test', 'farmer', 'active');
    $farmerTwo = $createUser($emailPrefix . 'farmer-two@example.test', 'farmer', 'active');
    $fixtureUserIds = [$buyerOne, $buyerTwo, $suspendedBuyer, $farmerOne, $farmerTwo];
    $addressOne = $createAddress($buyerOne);
    $addressTwo = $createAddress($buyerTwo);
    $fixtureAddressIds = [$addressOne, $addressTwo];

    $multiFarmerProductOne = $createProduct($farmerOne, $categoryId, $emailPrefix . 'multi-one', '5.000', '3.50');
    $multiFarmerProductTwo = $createProduct($farmerTwo, $categoryId, $emailPrefix . 'multi-two', '5.000', '4.25');
    $fixtureProductIds = [$multiFarmerProductOne, $multiFarmerProductTwo];
    $token = bin2hex(random_bytes(32));
    $orderId = checkoutCreateOrder(
        $pdo,
        $buyerOne,
        $addressOne,
        null,
        [$multiFarmerProductOne => '2', $multiFarmerProductTwo => '1'],
        [$multiFarmerProductOne => '3.50', $multiFarmerProductTwo => '4.25'],
        $token
    );
    $fixtureOrderIds[] = $orderId;
    $orderCheck = $pdo->prepare('SELECT total_amount, order_status FROM orders WHERE id = :id');
    $orderCheck->execute(['id' => $orderId]);
    $orderRow = $orderCheck->fetch();
    $assert($orderRow['order_status'] === 'pending' && $orderRow['total_amount'] === '11.25', 'creates one pending multi-farmer order with server-calculated total');

    $itemCount = $pdo->prepare('SELECT COUNT(*) FROM order_items WHERE order_id = :id');
    $itemCount->execute(['id' => $orderId]);
    $assert((int) $itemCount->fetchColumn() === 2, 'stores both farmer products in the same order');

    $retryId = checkoutCreateOrder(
        $pdo,
        $buyerOne,
        $addressOne,
        null,
        [$multiFarmerProductOne => '2', $multiFarmerProductTwo => '1'],
        [$multiFarmerProductOne => '3.50', $multiFarmerProductTwo => '4.25'],
        $token
    );
    $assert($retryId === $orderId, 'same customer and token returns the existing order');

    $otherCustomerOrderId = checkoutCreateOrder(
        $pdo,
        $buyerTwo,
        $addressTwo,
        null,
        [$multiFarmerProductOne => '1'],
        [$multiFarmerProductOne => '3.50'],
        $token
    );
    $fixtureOrderIds[] = $otherCustomerOrderId;
    $assert($otherCustomerOrderId !== $orderId, 'same token is scoped independently to a different customer');

    $priceProduct = $createProduct($farmerOne, $categoryId, $emailPrefix . 'price-change', '4.000', '5.00');
    $fixtureProductIds[] = $priceProduct;
    $pdo->exec('UPDATE products SET price = 6.00 WHERE id = ' . $priceProduct);
    $beforePriceOrderCount = (int) $pdo->query(
        'SELECT COUNT(*) FROM orders WHERE customer_id = ' . $buyerOne
    )->fetchColumn();
    try {
        checkoutCreateOrder(
            $pdo,
            $buyerOne,
            $addressOne,
            null,
            [$priceProduct => '1'],
            [$priceProduct => '5.00'],
            bin2hex(random_bytes(32))
        );
        $assert(false, 'price change requires customer confirmation');
    } catch (CheckoutPriceChanged $exception) {
        $assert($exception->total === '6.00', 'price change returns the new server-calculated total');
    }
    $afterPriceOrderCount = (int) $pdo->query(
        'SELECT COUNT(*) FROM orders WHERE customer_id = ' . $buyerOne
    )->fetchColumn();
    $stockQuery = $pdo->prepare('SELECT quantity_available FROM products WHERE id = :id');
    $stockQuery->execute(['id' => $priceProduct]);
    $assert($beforePriceOrderCount === $afterPriceOrderCount && $stockQuery->fetchColumn() === '4.000', 'price-change rejection rolls back order and stock');

    $shortStockProduct = $createProduct($farmerOne, $categoryId, $emailPrefix . 'short-stock', '1.000', '2.00');
    $fixtureProductIds[] = $shortStockProduct;
    $beforeShortStockOrders = (int) $pdo->query(
        'SELECT COUNT(*) FROM orders WHERE customer_id = ' . $buyerOne
    )->fetchColumn();
    try {
        checkoutCreateOrder(
            $pdo,
            $buyerOne,
            $addressOne,
            null,
            [$shortStockProduct => '2'],
            [$shortStockProduct => '2.00'],
            bin2hex(random_bytes(32))
        );
        $assert(false, 'insufficient stock rejects the order');
    } catch (CheckoutStockUnavailable $exception) {
        $afterShortStockOrders = (int) $pdo->query(
            'SELECT COUNT(*) FROM orders WHERE customer_id = ' . $buyerOne
        )->fetchColumn();
        $shortStockQuery = $pdo->prepare('SELECT quantity_available FROM products WHERE id = :id');
        $shortStockQuery->execute(['id' => $shortStockProduct]);
        $assert(
            $beforeShortStockOrders === $afterShortStockOrders
            && $shortStockQuery->fetchColumn() === '1.000',
            'insufficient stock rolls back placeholder order and inventory'
        );
    }

    try {
        checkoutCreateOrder(
            $pdo,
            $suspendedBuyer,
            $addressOne,
            null,
            [$priceProduct => '1'],
            [$priceProduct => '6.00'],
            bin2hex(random_bytes(32))
        );
        $assert(false, 'suspended customers are denied');
    } catch (CheckoutAccessDenied $exception) {
        $assert(true, 'suspended customers are denied before order creation');
    }

    $orderedDeleteResult = farmerDeleteOrUnlistProduct($pdo, $farmerOne, $multiFarmerProductOne);
    $statusQuery = $pdo->prepare('SELECT status, quantity_available FROM products WHERE id = :id');
    $statusQuery->execute(['id' => $multiFarmerProductOne]);
    $unlisted = $statusQuery->fetch();
    $historicalItems = $pdo->prepare('SELECT COUNT(*) FROM order_items WHERE product_id = :id');
    $historicalItems->execute(['id' => $multiFarmerProductOne]);
    $assert(
        $orderedDeleteResult !== null
        && !$orderedDeleteResult['removed']
        && $unlisted['status'] === 'unavailable'
        && $unlisted['quantity_available'] === '0.000'
        && (int) $historicalItems->fetchColumn() > 0,
        'ordered product becomes unavailable while order history remains'
    );

    $unreferencedProduct = $createProduct($farmerOne, $categoryId, $emailPrefix . 'delete-me', '2.000', '1.00');
    $fixtureProductIds[] = $unreferencedProduct;
    $removed = farmerDeleteOrUnlistProduct($pdo, $farmerOne, $unreferencedProduct);
    $assert($removed !== null && $removed['removed'], 'unreferenced product can still be deleted');

    $lastItemProduct = $createProduct($farmerOne, $categoryId, $emailPrefix . 'last-item', '1.000', '1.00');
    $fixtureProductIds[] = $lastItemProduct;
    $barrier = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'agri-step3-' . $suffix . '.go';
    $workerFiles = [];
    $processes = [];
    foreach ([[$buyerOne, $addressOne], [$buyerTwo, $addressTwo]] as $index => $buyer) {
        $readyFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'agri-step3-' . $suffix . '-' . $index . '.ready';
        $resultFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'agri-step3-' . $suffix . '-' . $index . '.result';
        $workerFiles[] = [$readyFile, $resultFile];
        $temporaryFiles[] = $readyFile;
        $temporaryFiles[] = $resultFile;
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__)
            . ' --worker ' . (int) $buyer[0]
            . ' ' . (int) $buyer[1]
            . ' ' . $lastItemProduct
            . ' ' . bin2hex(random_bytes(32))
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
    $deadline = microtime(true) + 15;
    while ((!is_file($workerFiles[0][0]) || !is_file($workerFiles[1][0])) && microtime(true) < $deadline) {
        usleep(10000);
    }
    if (!is_file($workerFiles[0][0]) || !is_file($workerFiles[1][0])) {
        throw new RuntimeException('Concurrent checkout workers did not reach the barrier.');
    }
    file_put_contents($barrier, 'go');
    foreach ($processes as $process) {
        proc_close($process);
    }
    $workerResults = array_map(
        static fn (array $files): string => is_file($files[1]) ? (string) file_get_contents($files[1]) : 'missing',
        $workerFiles
    );
    sort($workerResults);
    $assert(
        count(array_filter($workerResults, static fn (string $value): bool => str_starts_with($value, 'success:'))) === 1
        && count(array_filter($workerResults, static fn (string $value): bool => $value === 'stock-unavailable')) === 1,
        'two concurrent buyers competing for the last unit produce exactly one successful checkout'
    );
    $lastStock = $pdo->prepare('SELECT quantity_available FROM products WHERE id = :id');
    $lastStock->execute(['id' => $lastItemProduct]);
    $lastOrderCount = $pdo->prepare(
        'SELECT COUNT(*) FROM order_items WHERE product_id = :product_id'
    );
    $lastOrderCount->execute(['product_id' => $lastItemProduct]);
    $assert(
        $lastStock->fetchColumn() === '0.000' && (int) $lastOrderCount->fetchColumn() === 1,
        'concurrent last-item checkout never oversells or creates duplicate line items'
    );
} finally {
    if ($fixtureUserIds !== []) {
        $userIds = implode(',', array_map('intval', $fixtureUserIds));
        $pdo->exec(
            'DELETE oi FROM order_items AS oi
             INNER JOIN orders AS o ON o.id = oi.order_id
             WHERE o.customer_id IN (' . $userIds . ')'
        );
        $pdo->exec('DELETE FROM orders WHERE customer_id IN (' . $userIds . ')');
    }
    if ($fixtureProductIds !== []) {
        $pdo->exec('DELETE FROM products WHERE id IN (' . implode(',', array_map('intval', $fixtureProductIds)) . ')');
    }
    foreach ($fixtureAddressIds as $fixtureAddressId) {
        $deleteAddress = $pdo->prepare('DELETE FROM addresses WHERE id = :id');
        $deleteAddress->execute(['id' => $fixtureAddressId]);
    }
    foreach ($fixtureUserIds as $fixtureUserId) {
        $deleteUser = $pdo->prepare('DELETE FROM users WHERE id = :id');
        $deleteUser->execute(['id' => $fixtureUserId]);
    }
    foreach ($temporaryFiles as $temporaryFile) {
        if (is_file($temporaryFile)) {
            unlink($temporaryFile);
        }
    }
}

echo "Completed {$checks} checkout checks.\n";
