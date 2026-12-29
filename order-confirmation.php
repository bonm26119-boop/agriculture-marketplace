<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

$user = requireRole('customer');
$customerId = (int) ($user['id'] ?? 0);
$orderId = filter_var($_GET['order_id'] ?? null, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);
if ($customerId < 1 || $orderId === false) {
    http_response_code(404);
    exit('Order not found.');
}

try {
    $pdo = getDatabaseConnection();
    $orderStatement = $pdo->prepare(
        'SELECT id, total_amount, order_status, created_at,
                delivery_region, delivery_city, delivery_address
         FROM orders
         WHERE id = :id AND customer_id = :customer_id
         LIMIT 1'
    );
    $orderStatement->execute([
        'id' => $orderId,
        'customer_id' => $customerId,
    ]);
    $order = $orderStatement->fetch();
    if (!$order) {
        http_response_code(404);
        exit('Order not found.');
    }

    $itemsStatement = $pdo->prepare(
        'SELECT oi.quantity, oi.unit_price, oi.subtotal, p.product_name, p.unit
         FROM order_items AS oi
         INNER JOIN products AS p ON p.id = oi.product_id
         WHERE oi.order_id = :order_id
         ORDER BY oi.id'
    );
    $itemsStatement->execute(['order_id' => (int) $orderId]);
    $items = $itemsStatement->fetchAll();
} catch (Throwable $exception) {
    error_log('Order confirmation could not be loaded.');
    http_response_code(500);
    exit('Your order details are temporarily unavailable.');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Order Received | AgriMarket</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="auth.css">
</head>
<body class="auth-page">
    <header class="auth-header">
        <a class="logo" href="index.php">AgriMarket</a>
    </header>
    <main class="auth-main">
        <section class="auth-card" aria-labelledby="orderTitle">
            <span class="section-label">ORDER RECEIVED</span>
            <h1 id="orderTitle">Order details</h1>
            <p class="auth-intro">
                Order #<?= (int) $order['id'] ?> is
                <?= authEscape((string) $order['order_status']) ?>. No payment has been taken.
            </p>
            <p>
                Delivery address:
                <?= authEscape((string) $order['delivery_region']) ?>,
                <?= authEscape((string) $order['delivery_city']) ?> —
                <?= authEscape((string) $order['delivery_address']) ?>
            </p>
            <ul>
                <?php foreach ($items as $item): ?>
                    <li>
                        <?= authEscape((string) $item['product_name']) ?> —
                        <?= authEscape((string) $item['quantity']) ?>
                        <?= authEscape((string) $item['unit']) ?>,
                        ETB <?= authEscape((string) $item['subtotal']) ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <p><strong>Total: ETB <?= authEscape((string) $order['total_amount']) ?></strong></p>
            <p class="auth-dashboard-actions"><a href="index.php">Return to marketplace</a></p>
        </section>
    </main>
    <script>
        localStorage.removeItem("agriCart");
    </script>
</body>
</html>
