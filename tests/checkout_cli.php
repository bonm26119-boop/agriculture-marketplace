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

$runRenderedCheckoutFlow = static function (int $customerId, int $addressId, int $productId) use (
    $databaseName,
    $host,
    $username,
    $password
): array {
    $repo = dirname(__DIR__);
    $tempRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'agri-checkout-flow-' . bin2hex(random_bytes(6));
    $sessionDirectory = $tempRoot . DIRECTORY_SEPARATOR . 'sessions';
    $includesDirectory = $tempRoot . DIRECTORY_SEPARATOR . 'includes';
    $configDirectory = $tempRoot . DIRECTORY_SEPARATOR . 'config';
    foreach ([$sessionDirectory, $includesDirectory, $configDirectory] as $directory) {
        if (!mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Could not create temporary checkout test directories.');
        }
    }

    $copies = [
        $repo . DIRECTORY_SEPARATOR . 'index.php' => $tempRoot . DIRECTORY_SEPARATOR . 'index.php',
        $repo . DIRECTORY_SEPARATOR . 'checkout.php' => $tempRoot . DIRECTORY_SEPARATOR . 'checkout.php',
        $repo . DIRECTORY_SEPARATOR . 'script.js' => $tempRoot . DIRECTORY_SEPARATOR . 'script.js',
        $repo . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php' =>
            $includesDirectory . DIRECTORY_SEPARATOR . 'auth.php',
        $repo . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'checkout.php' =>
            $includesDirectory . DIRECTORY_SEPARATOR . 'checkout.php',
        $repo . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php' =>
            $configDirectory . DIRECTORY_SEPARATOR . 'database.php',
    ];
    foreach ($copies as $source => $destination) {
        if (!copy($source, $destination)) {
            throw new RuntimeException('Could not prepare the isolated storefront test copy.');
        }
    }
    $testAuthPath = $includesDirectory . DIRECTORY_SEPARATOR . 'auth.php';
    $testAuth = (string) file_get_contents($testAuthPath);
    $testAuth = str_replace(
        '    session_start();',
        '    session_save_path(' . var_export($sessionDirectory, true) . ");\n    session_start();",
        $testAuth,
        $sessionPathReplacements
    );
    if ($sessionPathReplacements !== 1 || file_put_contents($testAuthPath, $testAuth) === false) {
        throw new RuntimeException('Could not configure isolated session storage.');
    }

    $testConfigPath = $configDirectory . DIRECTORY_SEPARATOR . 'database.php';
    $testConfig = (string) file_get_contents($testConfigPath);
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
        $testConfig
    );
    if (file_put_contents($testConfigPath, $testConfig) === false) {
        throw new RuntimeException('Could not configure the isolated storefront test copy.');
    }

    $priceSecret = bin2hex(random_bytes(32));
    $csrfToken = bin2hex(random_bytes(32));
    $sessionBootstrap = $tempRoot . DIRECTORY_SEPARATOR . 'test_session_bootstrap.php';
    $bootstrapSource = "<?php\n"
        . "require_once __DIR__ . '/includes/auth.php';\n"
        . '$_SESSION["user"] = ["id" => ' . $customerId . ', "full_name" => "CLI Buyer", "email" => "cli@example.test", "role" => "customer"];' . "\n"
        . '$_SESSION["price_quote_secret"] = ' . var_export($priceSecret, true) . ";\n"
        . '$_SESSION["csrf_token"] = ' . var_export($csrfToken, true) . ";\n"
        . "session_write_close();\n"
        . "echo 'ready';\n";
    if (file_put_contents($sessionBootstrap, $bootstrapSource) === false) {
        throw new RuntimeException('Could not create the isolated test session.');
    }
    $sessionProbe = $tempRoot . DIRECTORY_SEPARATOR . 'test_session_probe.php';
    if (file_put_contents(
        $sessionProbe,
        "<?php\nrequire_once __DIR__ . '/includes/auth.php';\n"
            . "header('Content-Type: application/json; charset=utf-8');\n"
            . "echo json_encode(['id' => session_id(), 'user' => currentUser()]);\n"
    ) === false) {
        throw new RuntimeException('Could not create the isolated session probe.');
    }

    $socket = stream_socket_server('tcp://127.0.0.1:0', $socketError, $socketMessage);
    if (!is_resource($socket)) {
        throw new RuntimeException('Could not reserve a local test server port: ' . $socketMessage);
    }
    $socketAddress = stream_socket_get_name($socket, false);
    fclose($socket);
    $port = (int) substr((string) $socketAddress, strrpos((string) $socketAddress, ':') + 1);
    $baseUrl = 'http://127.0.0.1:' . $port;
    $serverOut = $tempRoot . DIRECTORY_SEPARATOR . 'server.out.log';
    $serverErr = $tempRoot . DIRECTORY_SEPARATOR . 'server.err.log';
    $serverCommand = [
        PHP_BINARY,
        '-S',
        '127.0.0.1:' . $port,
        '-t',
        $tempRoot,
    ];
    $serverProcess = proc_open($serverCommand, [
        0 => ['file', 'NUL', 'r'],
        1 => ['file', $serverOut, 'a'],
        2 => ['file', $serverErr, 'a'],
    ], $serverPipes);
    if (!is_resource($serverProcess)) {
        throw new RuntimeException('Could not start the isolated PHP test server.');
    }

    try {
        $ready = false;
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $connection = @fsockopen('127.0.0.1', $port, $errorCode, $errorMessage, 0.1);
            if (is_resource($connection)) {
                fclose($connection);
                $ready = true;
                break;
            }
            usleep(20000);
        }
        if (!$ready) {
            throw new RuntimeException('The isolated PHP storefront server did not start.');
        }

        $nodeScript = __DIR__ . DIRECTORY_SEPARATOR . 'checkout_flow.js';
        $nodeCommand = 'node ' . escapeshellarg($nodeScript)
            . ' ' . escapeshellarg($baseUrl)
            . ' ' . $productId
            . ' ' . escapeshellarg($tempRoot . DIRECTORY_SEPARATOR . 'script.js');
        $nodeProcess = proc_open($nodeCommand, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $nodePipes);
        if (!is_resource($nodeProcess)) {
            throw new RuntimeException('Could not run the storefront cart-flow test.');
        }
        fclose($nodePipes[0]);
        $nodeOutput = stream_get_contents($nodePipes[1]);
        $nodeError = stream_get_contents($nodePipes[2]);
        fclose($nodePipes[1]);
        fclose($nodePipes[2]);
        if (proc_close($nodeProcess) !== 0) {
            throw new RuntimeException('The rendered storefront/cart flow failed: ' . $nodeError);
        }

        $cartPayload = json_decode((string) $nodeOutput, true, 16, JSON_THROW_ON_ERROR);
        $items = json_decode($cartPayload['itemsJson'], true, 8, JSON_THROW_ON_ERROR);
        $prices = json_decode($cartPayload['pricesJson'], true, 8, JSON_THROW_ON_ERROR);
        if (
            !isset($items[0]['productId'], $items[0]['quantity'])
            || (int) $items[0]['productId'] !== $productId
            || (float) $items[0]['quantity'] !== (float) $cartPayload['stock']
            || !isset($prices[(string) $productId]['signature'])
        ) {
            throw new RuntimeException('The rendered cart payload did not preserve the product quote and decimal quantity.');
        }

        $postBody = http_build_query([
            'csrf_token' => $cartPayload['csrfToken'],
            'checkout_token' => $cartPayload['checkoutToken'],
            'items_json' => $cartPayload['itemsJson'],
            'prices_json' => $cartPayload['pricesJson'],
            'address_id' => (string) $addressId,
        ]);
        $postContext = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\nCookie: {$cartPayload['sessionCookie']}\r\n",
                'content' => $postBody,
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
                'timeout' => 10,
            ],
        ]);
        $postResponse = file_get_contents($baseUrl . '/checkout.php', false, $postContext);
        $responseHeaders = $http_response_header ?? [];
        $statusLine = $responseHeaders[0] ?? '';
        $location = '';
        foreach ($responseHeaders as $header) {
            if (stripos($header, 'Location:') === 0) {
                $location = trim(substr($header, strlen('Location:')));
            }
        }
        if (!str_contains($statusLine, '303') || !preg_match('/^order-confirmation\.php\?order_id=(\d+)$/', $location, $match)) {
            throw new RuntimeException(
                'Rendered checkout POST did not complete successfully. Status: ' . $statusLine
                . '; location: ' . $location
                . '; body: ' . (string) $postResponse
            );
        }

        return [
            'order_id' => (int) $match[1],
            'quantity' => (string) $items[0]['quantity'],
            'signature' => (string) $cartPayload['signature'],
        ];
    } finally {
        $serverStatus = proc_get_status($serverProcess);
        if ($serverStatus['running']) {
            proc_terminate($serverProcess, 9);
            $stopDeadline = microtime(true) + 3;
            do {
                usleep(20000);
                $serverStatus = proc_get_status($serverProcess);
            } while ($serverStatus['running'] && microtime(true) < $stopDeadline);
        }
        proc_close($serverProcess);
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

    $decimalFlowProduct = $createProduct($farmerOne, $categoryId, $emailPrefix . 'decimal-flow', '1.500', '7.25');
    $fixtureProductIds[] = $decimalFlowProduct;
    $flowResult = $runRenderedCheckoutFlow($buyerOne, $addressOne, $decimalFlowProduct);
    $fixtureOrderIds[] = $flowResult['order_id'];
    $assert(
        $flowResult['quantity'] === '1.5' && preg_match('/^[a-f0-9]{64}$/D', $flowResult['signature']) === 1,
        'rendered storefront signs the product price and script.js builds a decimal cart quantity'
    );
    $flowOrderQuery = $pdo->prepare(
        'SELECT o.order_status, o.delivery_region, o.delivery_city, o.delivery_address,
                oi.quantity
         FROM orders o
         JOIN order_items oi ON oi.order_id = o.id
         WHERE o.id = :order_id AND oi.product_id = :product_id'
    );
    $flowOrderQuery->execute([
        'order_id' => $flowResult['order_id'],
        'product_id' => $decimalFlowProduct,
    ]);
    $flowOrder = $flowOrderQuery->fetch();
    $assert(
        $flowOrder['order_status'] === 'pending'
        && $flowOrder['quantity'] === '1.500'
        && $flowOrder['delivery_region'] === 'Test Region'
        && $flowOrder['delivery_city'] === 'Test City'
        && $flowOrder['delivery_address'] === 'CLI fixture address',
        'rendered checkout stores its signed fractional order and selected-address snapshot'
    );
    $flowStockQuery = $pdo->prepare('SELECT quantity_available, status, sold_out_auto FROM products WHERE id = :id');
    $flowStockQuery->execute(['id' => $decimalFlowProduct]);
    $flowProductAfter = $flowStockQuery->fetch();
    $assert(
        $flowProductAfter['quantity_available'] === '0.000'
        && $flowProductAfter['status'] === 'unavailable'
        && (int) $flowProductAfter['sold_out_auto'] === 1,
        'buying all stock deducts fractional stock, marks product unavailable, and sets sold_out_auto'
    );

    $partialStockProduct = $createProduct($farmerOne, $categoryId, $emailPrefix . 'partial-stock', '1.000', '4.00');
    $fixtureProductIds[] = $partialStockProduct;
    $lessThanHalfOrder = checkoutCreateOrder(
        $pdo,
        $buyerOne,
        $addressOne,
        null,
        [$partialStockProduct => '0.25'],
        [$partialStockProduct => '4.00'],
        bin2hex(random_bytes(32))
    );
    $fixtureOrderIds[] = $lessThanHalfOrder;
    $flowStockQuery->execute(['id' => $partialStockProduct]);
    $afterLessThanHalf = $flowStockQuery->fetch();
    $assert(
        $afterLessThanHalf['quantity_available'] === '0.750'
        && $afterLessThanHalf['status'] === 'available'
        && (int) $afterLessThanHalf['sold_out_auto'] === 0,
        'buying less than half of stock leaves product available with sold_out_auto cleared'
    );

    $halfStockProduct = $createProduct($farmerOne, $categoryId, $emailPrefix . 'half-stock', '1.000', '4.00');
    $fixtureProductIds[] = $halfStockProduct;
    $halfOrder = checkoutCreateOrder(
        $pdo,
        $buyerOne,
        $addressOne,
        null,
        [$halfStockProduct => '0.5'],
        [$halfStockProduct => '4.00'],
        bin2hex(random_bytes(32))
    );
    $fixtureOrderIds[] = $halfOrder;
    $flowStockQuery->execute(['id' => $halfStockProduct]);
    $afterHalf = $flowStockQuery->fetch();
    $assert(
        $afterHalf['quantity_available'] === '0.500'
        && $afterHalf['status'] === 'available'
        && (int) $afterHalf['sold_out_auto'] === 0,
        'buying half of stock leaves product available with sold_out_auto cleared'
    );

    $remainingHalfOrder = checkoutCreateOrder(
        $pdo,
        $buyerOne,
        $addressOne,
        null,
        [$halfStockProduct => '0.5'],
        [$halfStockProduct => '4.00'],
        bin2hex(random_bytes(32))
    );
    $fixtureOrderIds[] = $remainingHalfOrder;
    $flowStockQuery->execute(['id' => $halfStockProduct]);
    $afterRemainingHalf = $flowStockQuery->fetch();
    $assert(
        $afterRemainingHalf['quantity_available'] === '0.000'
        && $afterRemainingHalf['status'] === 'unavailable'
        && (int) $afterRemainingHalf['sold_out_auto'] === 1,
        'buying the remaining half marks product unavailable with sold_out_auto set'
    );

    $newAddressProduct = $createProduct($farmerOne, $categoryId, $emailPrefix . 'new-address', '1.000', '1.25');
    $fixtureProductIds[] = $newAddressProduct;
    $newAddressOrder = checkoutCreateOrder(
        $pdo,
        $buyerOne,
        null,
        [
            'region' => 'New Region',
            'city' => 'New City',
            'detailed_address' => 'New checkout delivery address',
        ],
        [$newAddressProduct => '1'],
        [$newAddressProduct => '1.25'],
        bin2hex(random_bytes(32))
    );
    $fixtureOrderIds[] = $newAddressOrder;
    $newAddressSnapshot = $pdo->prepare(
        'SELECT o.delivery_region, o.delivery_city, o.delivery_address,
                a.region, a.city, a.detailed_address
         FROM orders AS o
         INNER JOIN addresses AS a ON a.id = o.address_id
         WHERE o.id = :id AND o.customer_id = :customer_id'
    );
    $newAddressSnapshot->execute([
        'id' => $newAddressOrder,
        'customer_id' => $buyerOne,
    ]);
    $snapshotRow = $newAddressSnapshot->fetch();
    $fixtureAddressIds[] = (int) $pdo->query(
        'SELECT address_id FROM orders WHERE id = ' . (int) $newAddressOrder
    )->fetchColumn();
    $assert(
        $snapshotRow['delivery_region'] === $snapshotRow['region']
        && $snapshotRow['delivery_city'] === $snapshotRow['city']
        && $snapshotRow['delivery_address'] === $snapshotRow['detailed_address'],
        'checkout saves a newly entered address and its order snapshot atomically'
    );

    $multiFarmerProductOne = $createProduct($farmerOne, $categoryId, $emailPrefix . 'multi-one', '5.000', '3.50');
    $multiFarmerProductTwo = $createProduct($farmerTwo, $categoryId, $emailPrefix . 'multi-two', '5.000', '4.25');
    $fixtureProductIds[] = $multiFarmerProductOne;
    $fixtureProductIds[] = $multiFarmerProductTwo;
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
