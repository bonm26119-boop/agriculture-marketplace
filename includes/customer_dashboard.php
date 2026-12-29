<?php
declare(strict_types=1);

final class CustomerAddressNotFound extends RuntimeException
{
}

final class CustomerOrderNotFound extends RuntimeException
{
}

final class CustomerOrderNotCancellable extends RuntimeException
{
}

function customerNormalizeAddress(array $input): array
{
    $fields = [
        'region' => 100,
        'city' => 100,
        'detailed_address' => 500,
    ];
    $address = [];
    foreach ($fields as $field => $maximumLength) {
        $value = is_string($input[$field] ?? null) ? trim($input[$field]) : '';
        if ($value === '' || mb_strlen($value, 'UTF-8') > $maximumLength) {
            throw new InvalidArgumentException('Enter a complete address within the allowed field lengths.');
        }
        $address[$field] = $value;
    }

    return $address;
}

function customerSaveAddress(PDO $pdo, int $customerId, ?int $addressId, array $input): int
{
    if ($customerId < 1) {
        throw new InvalidArgumentException('A signed-in customer account is required.');
    }
    $address = customerNormalizeAddress($input);

    $pdo->beginTransaction();
    try {
        if ($addressId === null) {
            $statement = $pdo->prepare(
                'INSERT INTO addresses (user_id, region, city, detailed_address)
                 VALUES (:user_id, :region, :city, :detailed_address)'
            );
            $statement->execute([
                'user_id' => $customerId,
                'region' => $address['region'],
                'city' => $address['city'],
                'detailed_address' => $address['detailed_address'],
            ]);
            $savedAddressId = (int) $pdo->lastInsertId();
        } else {
            $ownership = $pdo->prepare(
                'SELECT id FROM addresses WHERE id = :id AND user_id = :user_id FOR UPDATE'
            );
            $ownership->execute([
                'id' => $addressId,
                'user_id' => $customerId,
            ]);
            if (!$ownership->fetchColumn()) {
                throw new CustomerAddressNotFound('Address not found.');
            }

            $statement = $pdo->prepare(
                'UPDATE addresses
                 SET region = :region, city = :city, detailed_address = :detailed_address
                 WHERE id = :id AND user_id = :user_id'
            );
            $statement->execute([
                'region' => $address['region'],
                'city' => $address['city'],
                'detailed_address' => $address['detailed_address'],
                'id' => $addressId,
                'user_id' => $customerId,
            ]);
            $savedAddressId = $addressId;
        }

        $pdo->commit();
        return $savedAddressId;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function customerDeleteAddress(PDO $pdo, int $customerId, int $addressId): void
{
    if ($customerId < 1 || $addressId < 1) {
        throw new InvalidArgumentException('A valid customer and address are required.');
    }

    $pdo->beginTransaction();
    try {
        $ownership = $pdo->prepare(
            'SELECT id FROM addresses WHERE id = :id AND user_id = :user_id FOR UPDATE'
        );
        $ownership->execute([
            'id' => $addressId,
            'user_id' => $customerId,
        ]);
        if (!$ownership->fetchColumn()) {
            throw new CustomerAddressNotFound('Address not found.');
        }

        $delete = $pdo->prepare(
            'DELETE FROM addresses WHERE id = :id AND user_id = :user_id'
        );
        $delete->execute([
            'id' => $addressId,
            'user_id' => $customerId,
        ]);
        if ($delete->rowCount() !== 1) {
            throw new CustomerAddressNotFound('Address not found.');
        }

        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function customerLoadAddresses(PDO $pdo, int $customerId): array
{
    $statement = $pdo->prepare(
        'SELECT id, region, city, detailed_address
         FROM addresses
         WHERE user_id = :user_id
         ORDER BY id DESC'
    );
    $statement->execute(['user_id' => $customerId]);
    return $statement->fetchAll();
}

function customerLoadOrders(PDO $pdo, int $customerId): array
{
    $statement = $pdo->prepare(
        'SELECT id, total_amount, order_status, created_at,
                delivery_region, delivery_city, delivery_address
         FROM orders
         WHERE customer_id = :customer_id
         ORDER BY created_at DESC, id DESC'
    );
    $statement->execute(['customer_id' => $customerId]);
    $orders = $statement->fetchAll();
    if ($orders === []) {
        return [];
    }

    $itemsStatement = $pdo->prepare(
        'SELECT o.id AS order_id, oi.quantity, oi.unit_price, oi.subtotal,
                p.product_name, p.unit
         FROM orders AS o
         INNER JOIN order_items AS oi ON oi.order_id = o.id
         INNER JOIN products AS p ON p.id = oi.product_id
         WHERE o.customer_id = :customer_id
         ORDER BY o.id DESC, oi.id'
    );
    $itemsStatement->execute(['customer_id' => $customerId]);
    $itemsByOrder = [];
    foreach ($itemsStatement->fetchAll() as $item) {
        $itemsByOrder[(int) $item['order_id']][] = $item;
    }

    foreach ($orders as &$order) {
        $order['items'] = $itemsByOrder[(int) $order['id']] ?? [];
    }
    unset($order);

    return $orders;
}

function customerCancelOrder(PDO $pdo, int $customerId, int $orderId): void
{
    if ($customerId < 1 || $orderId < 1) {
        throw new InvalidArgumentException('A valid customer and order are required.');
    }

    $pdo->beginTransaction();
    try {
        // Lock the order row first so concurrent cancellations serialize before touching products.
        $orderStatement = $pdo->prepare(
            'SELECT id, order_status
             FROM orders
             WHERE id = :id AND customer_id = :customer_id
             FOR UPDATE'
        );
        $orderStatement->execute([
            'id' => $orderId,
            'customer_id' => $customerId,
        ]);
        $order = $orderStatement->fetch();
        if (!$order) {
            throw new CustomerOrderNotFound('Order not found.');
        }

        if ($order['order_status'] !== 'pending') {
            throw new CustomerOrderNotCancellable('Only pending orders can be cancelled.');
        }

        $itemsStatement = $pdo->prepare(
            'SELECT product_id, SUM(quantity) AS quantity
             FROM order_items
             WHERE order_id = :order_id
             GROUP BY product_id
             ORDER BY product_id ASC'
        );
        $itemsStatement->execute(['order_id' => $orderId]);
        $itemsByProduct = [];
        foreach ($itemsStatement->fetchAll() as $item) {
            $itemsByProduct[(int) $item['product_id']] = (string) $item['quantity'];
        }
        ksort($itemsByProduct, SORT_NUMERIC);

        if ($itemsByProduct !== []) {
            $productIds = array_keys($itemsByProduct);
            $productPlaceholders = implode(',', array_fill(0, count($productIds), '?'));
            // Lock only product rows in strictly ascending ID order (no join to users under FOR UPDATE).
            $productStatement = $pdo->prepare(
                'SELECT id, farmer_id, quantity_available, status, sold_out_auto
                 FROM products
                 WHERE id IN (' . $productPlaceholders . ')
                 ORDER BY id ASC
                 FOR UPDATE'
            );
            $productStatement->execute($productIds);
            $products = [];
            $farmerIds = [];
            foreach ($productStatement->fetchAll() as $product) {
                $productId = (int) $product['id'];
                $products[$productId] = $product;
                $farmerIds[(int) $product['farmer_id']] = (int) $product['farmer_id'];
            }
            if (count($products) !== count($itemsByProduct)) {
                throw new RuntimeException('Order items reference a missing product.');
            }

            $activeFarmers = [];
            if ($farmerIds !== []) {
                $farmerIdList = array_values($farmerIds);
                sort($farmerIdList, SORT_NUMERIC);
                $farmerPlaceholders = implode(',', array_fill(0, count($farmerIdList), '?'));
                $farmerStatement = $pdo->prepare(
                    'SELECT id, role, account_status
                     FROM users
                     WHERE id IN (' . $farmerPlaceholders . ')'
                );
                $farmerStatement->execute($farmerIdList);
                foreach ($farmerStatement->fetchAll() as $farmer) {
                    if ($farmer['role'] === 'farmer' && $farmer['account_status'] === 'active') {
                        $activeFarmers[(int) $farmer['id']] = true;
                    }
                }
            }

            $restoreKeepStatus = $pdo->prepare(
                'UPDATE products
                 SET quantity_available = quantity_available + CAST(:quantity AS DECIMAL(12,3))
                 WHERE id = :id'
            );
            $restoreClearAuto = $pdo->prepare(
                'UPDATE products
                 SET quantity_available = quantity_available + CAST(:quantity AS DECIMAL(12,3)),
                     sold_out_auto = 0
                 WHERE id = :id'
            );
            $restoreReactivate = $pdo->prepare(
                'UPDATE products
                 SET quantity_available = quantity_available + CAST(:quantity AS DECIMAL(12,3)),
                     status = \'available\',
                     sold_out_auto = 0
                 WHERE id = :id
                   AND status = \'unavailable\'
                   AND sold_out_auto = 1'
            );

            foreach ($itemsByProduct as $productId => $quantity) {
                $product = $products[$productId];
                $wasSoldOutAuto = (int) $product['sold_out_auto'] === 1;
                $farmerIsActive = isset($activeFarmers[(int) $product['farmer_id']]);
                $restoredIsPositive = preg_match('/[1-9]/', (string) $product['quantity_available']) === 1
                    || preg_match('/[1-9]/', $quantity) === 1;

                if (
                    $product['status'] === 'unavailable'
                    && $wasSoldOutAuto
                    && $farmerIsActive
                    && $restoredIsPositive
                ) {
                    $restoreReactivate->execute([
                        'quantity' => $quantity,
                        'id' => $productId,
                    ]);
                    if ($restoreReactivate->rowCount() !== 1) {
                        throw new RuntimeException('Product stock could not be restored.');
                    }
                } elseif ($wasSoldOutAuto && !$farmerIsActive) {
                    $restoreClearAuto->execute([
                        'quantity' => $quantity,
                        'id' => $productId,
                    ]);
                    if ($restoreClearAuto->rowCount() !== 1) {
                        throw new RuntimeException('Product stock could not be restored.');
                    }
                } else {
                    $restoreKeepStatus->execute([
                        'quantity' => $quantity,
                        'id' => $productId,
                    ]);
                    if ($restoreKeepStatus->rowCount() !== 1) {
                        throw new RuntimeException('Product stock could not be restored.');
                    }
                }
            }
        }

        $cancelStatement = $pdo->prepare(
            'UPDATE orders
             SET order_status = \'cancelled\'
             WHERE id = :id
               AND customer_id = :customer_id
               AND order_status = \'pending\''
        );
        $cancelStatement->execute([
            'id' => $orderId,
            'customer_id' => $customerId,
        ]);
        if ($cancelStatement->rowCount() !== 1) {
            throw new CustomerOrderNotCancellable('Only pending orders can be cancelled.');
        }

        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
