<?php
declare(strict_types=1);

final class CustomerAddressNotFound extends RuntimeException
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
