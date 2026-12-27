<?php
declare(strict_types=1);

final class CheckoutPriceChanged extends RuntimeException
{
    public array $prices;
    public string $total;

    public function __construct(array $prices, string $total)
    {
        $this->prices = $prices;
        $this->total = $total;
        parent::__construct('Product prices changed.');
    }
}

final class CheckoutStockUnavailable extends RuntimeException
{
}

final class CheckoutAccessDenied extends RuntimeException
{
}

function checkoutNormalizeItems($submittedItems): array
{
    if (!is_string($submittedItems) || strlen($submittedItems) > 20000) {
        throw new InvalidArgumentException('Your cart could not be processed. Review it and try again.');
    }

    try {
        $decoded = json_decode($submittedItems, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new InvalidArgumentException('Your cart could not be processed. Review it and try again.');
    }

    if (!is_array($decoded) || $decoded === [] || count($decoded) > 50) {
        throw new InvalidArgumentException('Your cart is empty or contains too many products.');
    }

    $items = [];
    foreach ($decoded as $item) {
        if (!is_array($item)) {
            throw new InvalidArgumentException('Your cart could not be processed. Review it and try again.');
        }

        $productId = filter_var($item['productId'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        $quantity = $item['quantity'] ?? null;
        if (
            $productId === false
            || (!is_string($quantity) && !is_int($quantity))
            || !preg_match('/^\d{1,9}(?:\.\d{1,3})?$/D', (string) $quantity)
            || (float) $quantity <= 0
        ) {
            throw new InvalidArgumentException('Your cart contains an invalid product or quantity.');
        }

        $productId = (int) $productId;
        if (isset($items[$productId])) {
            throw new InvalidArgumentException('Your cart contains a duplicate product.');
        }
        $quantityParts = explode('.', (string) $quantity, 2);
        $items[$productId] = $quantityParts[0];
        if (isset($quantityParts[1])) {
            $fraction = rtrim($quantityParts[1], '0');
            if ($fraction !== '') {
                $items[$productId] .= '.' . $fraction;
            }
        }
    }

    ksort($items, SORT_NUMERIC);
    return $items;
}

function checkoutNormalizePrices($submittedPrices, array $items, string $priceQuoteSecret): array
{
    if (!is_string($submittedPrices) || strlen($submittedPrices) > 10000) {
        return array_fill_keys(array_keys($items), null);
    }

    try {
        $decoded = json_decode($submittedPrices, true, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        $decoded = [];
    }

    if (!is_array($decoded)) {
        $decoded = [];
    }

    $prices = [];
    foreach ($items as $productId => $_quantity) {
        $entry = $decoded[(string) $productId] ?? null;
        $submittedPrice = is_array($entry) ? ($entry['price'] ?? null) : null;
        $signature = is_array($entry) ? ($entry['signature'] ?? null) : null;
        if (
            !is_string($submittedPrice)
            || !preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D', $submittedPrice)
            || !is_string($signature)
            || !preg_match('/^[a-f0-9]{64}$/D', $signature)
        ) {
            $prices[$productId] = null;
            continue;
        }
        $canonical = checkoutCanonicalPrice($submittedPrice);
        $expectedSignature = hash_hmac('sha256', $productId . ':' . $canonical, $priceQuoteSecret);
        $prices[$productId] = hash_equals($expectedSignature, $signature) ? $canonical : null;
    }

    return $prices;
}

function checkoutCanonicalPrice(string $price): string
{
    [$whole, $fraction] = array_pad(explode('.', $price, 2), 2, '');
    $whole = ltrim($whole, '0');
    $whole = $whole === '' ? '0' : $whole;
    return $whole . '.' . str_pad($fraction, 2, '0');
}

function checkoutCreateOrder(
    PDO $pdo,
    int $customerId,
    ?int $addressId,
    ?array $newAddress,
    array $items,
    array $seenPrices,
    string $checkoutToken
): int {
    if (!preg_match('/^[a-f0-9]{64}$/D', $checkoutToken)) {
        throw new InvalidArgumentException('Your checkout session expired. Reload checkout and try again.');
    }

    $pdo->beginTransaction();
    try {
        $customerStatement = $pdo->prepare(
            'SELECT role, account_status FROM users WHERE id = :id FOR UPDATE'
        );
        $customerStatement->execute(['id' => $customerId]);
        $customer = $customerStatement->fetch();
        if (
            !$customer
            || $customer['role'] !== 'customer'
            || $customer['account_status'] !== 'active'
        ) {
            throw new CheckoutAccessDenied('An active customer account is required to place an order.');
        }

        $existingOrder = $pdo->prepare(
            'SELECT id FROM orders WHERE customer_id = :customer_id AND checkout_token = :checkout_token LIMIT 1'
        );
        $existingOrder->execute([
            'customer_id' => $customerId,
            'checkout_token' => $checkoutToken,
        ]);
        $existingId = $existingOrder->fetchColumn();
        if ($existingId !== false) {
            $pdo->rollBack();
            return (int) $existingId;
        }

        if ($addressId !== null) {
            $addressStatement = $pdo->prepare(
                'SELECT id, region, city, detailed_address
                 FROM addresses
                 WHERE id = :id AND user_id = :user_id
                 FOR UPDATE'
            );
            $addressStatement->execute([
                'id' => $addressId,
                'user_id' => $customerId,
            ]);
            $deliveryAddress = $addressStatement->fetch();
            if (!$deliveryAddress) {
                throw new InvalidArgumentException('Choose a delivery address linked to your account.');
            }
            $deliveryRegion = (string) $deliveryAddress['region'];
            $deliveryCity = (string) $deliveryAddress['city'];
            $deliveryDetails = (string) $deliveryAddress['detailed_address'];
        } else {
            if (
                $newAddress === null
                || trim((string) ($newAddress['region'] ?? '')) === ''
                || trim((string) ($newAddress['city'] ?? '')) === ''
                || trim((string) ($newAddress['detailed_address'] ?? '')) === ''
                || mb_strlen((string) $newAddress['region'], 'UTF-8') > 100
                || mb_strlen((string) $newAddress['city'], 'UTF-8') > 100
                || mb_strlen((string) $newAddress['detailed_address'], 'UTF-8') > 500
            ) {
                throw new InvalidArgumentException('Enter a valid delivery address.');
            }
            $deliveryRegion = trim((string) $newAddress['region']);
            $deliveryCity = trim((string) $newAddress['city']);
            $deliveryDetails = trim((string) $newAddress['detailed_address']);
            $addressInsert = $pdo->prepare(
                'INSERT INTO addresses (user_id, region, city, detailed_address)
                 VALUES (:user_id, :region, :city, :detailed_address)'
            );
            $addressInsert->execute([
                'user_id' => $customerId,
                'region' => $deliveryRegion,
                'city' => $deliveryCity,
                'detailed_address' => $deliveryDetails,
            ]);
            $addressId = (int) $pdo->lastInsertId();
        }

        $orderInsert = $pdo->prepare(
            'INSERT INTO orders
                (customer_id, address_id, delivery_region, delivery_city, delivery_address,
                 total_amount, order_status, checkout_token)
             VALUES
                (:customer_id, :address_id, :delivery_region, :delivery_city, :delivery_address,
                 0, \'pending\', :checkout_token)'
        );
        $orderInsert->execute([
            'customer_id' => $customerId,
            'address_id' => $addressId,
            'delivery_region' => $deliveryRegion,
            'delivery_city' => $deliveryCity,
            'delivery_address' => $deliveryDetails,
            'checkout_token' => $checkoutToken,
        ]);
        $orderId = (int) $pdo->lastInsertId();

        $placeholders = implode(',', array_fill(0, count($items), '?'));
        $productStatement = $pdo->prepare(
            'SELECT p.id, p.price, p.quantity_available, p.status,
                    u.role AS farmer_role, u.account_status AS farmer_status
             FROM products AS p
             INNER JOIN users AS u ON u.id = p.farmer_id
             WHERE p.id IN (' . $placeholders . ')
             ORDER BY p.id
             FOR UPDATE'
        );
        $productStatement->execute(array_keys($items));
        $products = [];
        foreach ($productStatement->fetchAll() as $product) {
            $products[(int) $product['id']] = $product;
        }
        if (count($products) !== count($items)) {
            throw new CheckoutStockUnavailable('A product in your cart is no longer available.');
        }

        $currentPrices = [];
        $priceChanged = false;
        foreach ($items as $productId => $_quantity) {
            $product = $products[$productId];
            if (
                $product['status'] !== 'available'
                || $product['farmer_role'] !== 'farmer'
                || $product['farmer_status'] !== 'active'
            ) {
                throw new CheckoutStockUnavailable('A product in your cart is no longer available.');
            }
            $currentPrice = checkoutCanonicalPrice((string) $product['price']);
            $currentPrices[$productId] = $currentPrice;
            if (($seenPrices[$productId] ?? null) !== $currentPrice) {
                $priceChanged = true;
            }
        }

        if ($priceChanged) {
            $totalQueryParts = [];
            $totalParameters = [];
            foreach ($items as $productId => $quantity) {
                $totalQueryParts[] = 'ROUND(CAST(? AS DECIMAL(12,2)) * CAST(? AS DECIMAL(12,3)), 2)';
                $totalParameters[] = $currentPrices[$productId];
                $totalParameters[] = $quantity;
            }
            $totalStatement = $pdo->prepare(
                'SELECT CAST(SUM(' . implode(' + ', $totalQueryParts) . ') AS DECIMAL(14,2))'
            );
            $totalStatement->execute($totalParameters);
            $newTotal = (string) $totalStatement->fetchColumn();
            throw new CheckoutPriceChanged($currentPrices, $newTotal);
        }

        $itemInsert = $pdo->prepare(
            'INSERT INTO order_items (order_id, product_id, quantity, unit_price, subtotal)
             VALUES (:order_id, :product_id, :quantity, :unit_price,
                     ROUND(CAST(:unit_price_calc AS DECIMAL(12,2)) * CAST(:quantity_calc AS DECIMAL(12,3)), 2))'
        );
        $stockUpdate = $pdo->prepare(
            'UPDATE products
             SET quantity_available = quantity_available - CAST(:quantity AS DECIMAL(12,3)),
                 status = IF(quantity_available - CAST(:quantity_for_status AS DECIMAL(12,3)) = 0,
                             \'unavailable\', status)
             WHERE id = :id
               AND status = \'available\'
               AND quantity_available >= CAST(:quantity_for_check AS DECIMAL(12,3))'
        );
        foreach ($items as $productId => $quantity) {
            $price = (string) $products[$productId]['price'];
            $itemInsert->execute([
                'order_id' => $orderId,
                'product_id' => $productId,
                'quantity' => $quantity,
                'unit_price' => $price,
                'unit_price_calc' => $price,
                'quantity_calc' => $quantity,
            ]);
            $stockUpdate->execute([
                'quantity' => $quantity,
                'quantity_for_status' => $quantity,
                'id' => $productId,
                'quantity_for_check' => $quantity,
            ]);
            if ($stockUpdate->rowCount() !== 1) {
                throw new CheckoutStockUnavailable('There is not enough stock to complete this order.');
            }
        }

        $orderTotal = $pdo->prepare(
            'UPDATE orders
             SET total_amount = (
                 SELECT CAST(SUM(subtotal) AS DECIMAL(14,2))
                 FROM order_items
                 WHERE order_id = :order_id
             )
             WHERE id = :id'
        );
        $orderTotal->execute([
            'order_id' => $orderId,
            'id' => $orderId,
        ]);

        $pdo->commit();
        return $orderId;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
