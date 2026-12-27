<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/customer_dashboard.php';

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
$pdo = new PDO(
    "mysql:host={$host};dbname={$databaseName};charset=utf8mb4",
    $username,
    $password,
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]
);

$suffix = bin2hex(random_bytes(6));
$fixtureUserIds = [];
$fixtureAddressIds = [];
$fixtureProductIds = [];
$fixtureOrderIds = [];
$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
    $checks++;
    echo "PASS: {$message}\n";
};
$createCustomer = static function (string $suffix) use ($pdo, &$fixtureUserIds): int {
    $statement = $pdo->prepare(
        'INSERT INTO users (full_name, email, password_hash, role, account_status)
         VALUES (:name, :email, :password_hash, \'customer\', \'active\')'
    );
    $statement->execute([
        'name' => 'Dashboard Fixture',
        'email' => 'dashboard-' . $suffix . '@example.test',
        'password_hash' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
    ]);
    $id = (int) $pdo->lastInsertId();
    $fixtureUserIds[] = $id;
    return $id;
};
$createAddress = static function (int $userId, string $region, string $city, string $details) use (
    $pdo,
    &$fixtureAddressIds
): int {
    $statement = $pdo->prepare(
        'INSERT INTO addresses (user_id, region, city, detailed_address)
         VALUES (:user_id, :region, :city, :details)'
    );
    $statement->execute([
        'user_id' => $userId,
        'region' => $region,
        'city' => $city,
        'details' => $details,
    ]);
    $id = (int) $pdo->lastInsertId();
    $fixtureAddressIds[] = $id;
    return $id;
};

try {
    $_SESSION['csrf_token'] = str_repeat('a', 64);
    $assert(
        verifyCsrfToken(str_repeat('a', 64)) && !verifyCsrfToken(str_repeat('b', 64)),
        'address forms rely on the shared CSRF verifier to reject forged mutations'
    );

    $customerOne = $createCustomer($suffix . '-one');
    $customerTwo = $createCustomer($suffix . '-two');
    $farmer = $pdo->prepare(
        'INSERT INTO users (full_name, email, password_hash, role, account_status)
         VALUES (\'Dashboard Farmer\', :email, :password_hash, \'farmer\', \'active\')'
    );
    $farmer->execute([
        'email' => 'dashboard-farmer-' . $suffix . '@example.test',
        'password_hash' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
    ]);
    $farmerId = (int) $pdo->lastInsertId();
    $fixtureUserIds[] = $farmerId;

    $categoryId = (int) $pdo->query(
        'SELECT id FROM categories WHERE category_name = \'Vegetables\' LIMIT 1'
    )->fetchColumn();
    if ($categoryId < 1) {
        throw new RuntimeException('The test database must contain seeded categories.');
    }

    $product = $pdo->prepare(
        'INSERT INTO products
            (farmer_id, category_id, product_name, price, quantity_available, unit, status)
         VALUES (:farmer_id, :category_id, :name, 2.50, 5.000, \'kg\', \'available\')'
    );
    $product->execute([
        'farmer_id' => $farmerId,
        'category_id' => $categoryId,
        'name' => '<img src=x onerror=alert(1)>',
    ]);
    $productId = (int) $pdo->lastInsertId();
    $fixtureProductIds[] = $productId;

    $addressOne = $createAddress($customerOne, 'Original Region', 'Original City', 'Original delivery location');
    $addressTwo = $createAddress($customerTwo, 'Other Region', 'Other City', 'Other customer location');
    $snapshot = [
        'delivery_region' => 'Original Region',
        'delivery_city' => 'Original City',
        'delivery_address' => 'Original delivery location',
    ];
    $orderStatement = $pdo->prepare(
        'INSERT INTO orders
            (customer_id, address_id, delivery_region, delivery_city, delivery_address,
             total_amount, order_status)
         VALUES (:customer_id, :address_id, :region, :city, :details, 2.50, \'pending\')'
    );
    $orderStatement->execute([
        'customer_id' => $customerOne,
        'address_id' => $addressOne,
        'region' => $snapshot['delivery_region'],
        'city' => $snapshot['delivery_city'],
        'details' => $snapshot['delivery_address'],
    ]);
    $orderOne = (int) $pdo->lastInsertId();
    $fixtureOrderIds[] = $orderOne;

    $orderStatement->execute([
        'customer_id' => $customerTwo,
        'address_id' => $addressTwo,
        'region' => 'Other Region',
        'city' => 'Other City',
        'details' => 'Other customer location',
    ]);
    $fixtureOrderIds[] = (int) $pdo->lastInsertId();

    $item = $pdo->prepare(
        'INSERT INTO order_items (order_id, product_id, quantity, unit_price, subtotal)
         VALUES (:order_id, :product_id, 1.000, 2.50, 2.50)'
    );
    $item->execute(['order_id' => $orderOne, 'product_id' => $productId]);

    $ownAddresses = customerLoadAddresses($pdo, $customerOne);
    $assert(
        count($ownAddresses) === 1 && (int) $ownAddresses[0]['id'] === $addressOne,
        'address listing contains only the signed-in customer’s address'
    );
    $ownOrders = customerLoadOrders($pdo, $customerOne);
    $assert(
        count($ownOrders) === 1
        && (int) $ownOrders[0]['id'] === $orderOne
        && count($ownOrders[0]['items']) === 1,
        'order history and line items are scoped to the signed-in customer'
    );
    $assert(
        authEscape('<img src=x onerror=alert(1)>') === '&lt;img src=x onerror=alert(1)&gt;',
        'HTML output helper encodes untrusted product markup'
    );

    $ownershipRejected = false;
    try {
        customerSaveAddress($pdo, $customerOne, $addressTwo, [
            'region' => 'Changed',
            'city' => 'Changed',
            'detailed_address' => 'Changed',
        ]);
    } catch (CustomerAddressNotFound $exception) {
        $ownershipRejected = true;
    }
    $assert($ownershipRejected, 'address updates reject another customer’s address ID');

    $deleteOwnershipRejected = false;
    try {
        customerDeleteAddress($pdo, $customerOne, $addressTwo);
    } catch (CustomerAddressNotFound $exception) {
        $deleteOwnershipRejected = true;
    }
    $assert($deleteOwnershipRejected, 'address deletion rejects another customer’s address ID');

    customerSaveAddress($pdo, $customerOne, $addressOne, [
        'region' => 'Edited Region',
        'city' => 'Edited City',
        'detailed_address' => 'Edited saved address',
    ]);
    $orderAddress = $pdo->prepare(
        'SELECT address_id, delivery_region, delivery_city, delivery_address
         FROM orders
         WHERE id = :id AND customer_id = :customer_id'
    );
    $orderAddress->execute([
        'id' => $orderOne,
        'customer_id' => $customerOne,
    ]);
    $orderAfterEdit = $orderAddress->fetch();
    $assert(
        (int) $orderAfterEdit['address_id'] === $addressOne
        && $orderAfterEdit['delivery_region'] === $snapshot['delivery_region']
        && $orderAfterEdit['delivery_city'] === $snapshot['delivery_city']
        && $orderAfterEdit['delivery_address'] === $snapshot['delivery_address'],
        'editing a saved address leaves its historical order snapshot unchanged'
    );

    customerDeleteAddress($pdo, $customerOne, $addressOne);
    $orderAddress->execute([
        'id' => $orderOne,
        'customer_id' => $customerOne,
    ]);
    $orderAfterDelete = $orderAddress->fetch();
    $assert(
        $orderAfterDelete['address_id'] === null
        && $orderAfterDelete['delivery_region'] === $snapshot['delivery_region']
        && $orderAfterDelete['delivery_city'] === $snapshot['delivery_city']
        && $orderAfterDelete['delivery_address'] === $snapshot['delivery_address'],
        'deleting a saved address detaches its reference but preserves the order snapshot'
    );
} finally {
    if ($fixtureOrderIds !== []) {
        $orderIds = implode(',', array_map('intval', $fixtureOrderIds));
        $pdo->exec('DELETE FROM order_items WHERE order_id IN (' . $orderIds . ')');
        $pdo->exec('DELETE FROM orders WHERE id IN (' . $orderIds . ')');
    }
    if ($fixtureProductIds !== []) {
        $pdo->exec('DELETE FROM products WHERE id IN (' . implode(',', array_map('intval', $fixtureProductIds)) . ')');
    }
    foreach ($fixtureAddressIds as $addressId) {
        $deleteAddress = $pdo->prepare('DELETE FROM addresses WHERE id = :id');
        $deleteAddress->execute(['id' => $addressId]);
    }
    foreach ($fixtureUserIds as $userId) {
        $deleteUser = $pdo->prepare('DELETE FROM users WHERE id = :id');
        $deleteUser->execute(['id' => $userId]);
    }
}

echo "Completed {$checks} customer dashboard checks.\n";
