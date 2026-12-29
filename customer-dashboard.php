<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/customer_dashboard.php';

$user = requireRole('customer');
$customerId = (int) $user['id'];
$errors = [];
$successMessage = null;
$addressValues = [
    'region' => '',
    'city' => '',
    'detailed_address' => '',
];

try {
    $pdo = getDatabaseConnection();
} catch (Throwable $exception) {
    error_log('Customer dashboard database connection failed.');
    http_response_code(500);
    exit('The customer dashboard is temporarily unavailable. Please try again later.');
}

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($requestMethod !== 'GET' && $requestMethod !== 'POST') {
    http_response_code(405);
    header('Allow: GET, POST');
    exit('Method not allowed.');
}

if ($requestMethod === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        $errors[] = 'Your form session expired. Reload the page and try again.';
    } else {
        $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
        try {
            if ($action === 'save_address') {
                $addressIdValue = is_string($_POST['address_id'] ?? null)
                    ? trim($_POST['address_id'])
                    : '';
                $addressId = null;
                if ($addressIdValue !== '') {
                    $validatedId = filter_var($addressIdValue, FILTER_VALIDATE_INT, [
                        'options' => ['min_range' => 1],
                    ]);
                    if ($validatedId === false) {
                        throw new InvalidArgumentException('Choose a valid saved address.');
                    }
                    $addressId = (int) $validatedId;
                }

                $addressValues = [
                    'region' => is_string($_POST['region'] ?? null) ? $_POST['region'] : '',
                    'city' => is_string($_POST['city'] ?? null) ? $_POST['city'] : '',
                    'detailed_address' => is_string($_POST['detailed_address'] ?? null)
                        ? $_POST['detailed_address']
                        : '',
                ];
                customerSaveAddress($pdo, $customerId, $addressId, $addressValues);
                setAuthFlash($addressId === null ? 'Address added.' : 'Address updated.');
                redirectTo('customer-dashboard.php#addresses');
            }

            if ($action === 'delete_address') {
                $addressId = filter_var($_POST['address_id'] ?? null, FILTER_VALIDATE_INT, [
                    'options' => ['min_range' => 1],
                ]);
                if ($addressId === false) {
                    throw new CustomerAddressNotFound('Address not found.');
                }
                customerDeleteAddress($pdo, $customerId, (int) $addressId);
                setAuthFlash('Address deleted. Past orders are unchanged.');
                redirectTo('customer-dashboard.php#addresses');
            }

            if ($action === 'cancel_order') {
                $orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT, [
                    'options' => ['min_range' => 1],
                ]);
                if ($orderId === false) {
                    throw new CustomerOrderNotFound('Order not found.');
                }
                customerCancelOrder($pdo, $customerId, (int) $orderId);
                setAuthFlash('Order #' . (int) $orderId . ' cancelled.');
                redirectTo('customer-dashboard.php#orders');
            }

            throw new InvalidArgumentException('Choose a valid dashboard action.');
        } catch (CustomerAddressNotFound $exception) {
            http_response_code(404);
            $errors[] = 'That saved address could not be found.';
        } catch (CustomerOrderNotFound $exception) {
            http_response_code(404);
            $errors[] = 'That order could not be found.';
        } catch (CustomerOrderNotCancellable $exception) {
            http_response_code(409);
            $errors[] = 'Only pending orders can be cancelled.';
        } catch (InvalidArgumentException $exception) {
            $errors[] = $exception->getMessage();
        } catch (Throwable $exception) {
            error_log($action === 'cancel_order'
                ? 'Customer order cancellation failed.'
                : 'Customer address change failed.');
            http_response_code(500);
            $errors[] = $action === 'cancel_order'
                ? 'The order could not be cancelled. Please try again later.'
                : 'The address could not be saved. Please try again later.';
        }
    }
}

try {
    $addresses = customerLoadAddresses($pdo, $customerId);
    $orders = customerLoadOrders($pdo, $customerId);
} catch (Throwable $exception) {
    error_log('Customer dashboard data could not be loaded.');
    http_response_code(500);
    exit('Your customer data is temporarily unavailable. Please try again later.');
}

$successMessage = takeAuthFlash();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customer Dashboard | AgriMarket</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="auth.css">
</head>
<body class="auth-page">
    <header class="auth-header">
        <a class="logo" href="index.php">AgriMarket</a>
    </header>
    <main class="auth-main auth-dashboard">
        <section class="auth-card" aria-labelledby="dashboardTitle">
            <span class="section-label">CUSTOMER ACCOUNT</span>
            <h1 id="dashboardTitle">Customer dashboard</h1>
            <p class="auth-intro">Welcome, <?= authEscape((string) $user['full_name']) ?>.</p>

            <?php if ($successMessage !== null): ?>
                <p class="auth-message" role="status"><?= authEscape($successMessage) ?></p>
            <?php endif; ?>
            <?php if ($errors !== []): ?>
                <div class="auth-message error" role="alert">
                    <ul>
                        <?php foreach ($errors as $error): ?>
                            <li><?= authEscape($error) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <section id="orders" aria-labelledby="ordersTitle">
                <h2 id="ordersTitle">Your orders</h2>
                <?php if ($orders === []): ?>
                    <p>You have not placed any orders yet.</p>
                <?php else: ?>
                    <?php foreach ($orders as $order): ?>
                        <article class="auth-message">
                            <h3>
                                <a href="order-confirmation.php?order_id=<?= (int) $order['id'] ?>">
                                    Order #<?= (int) $order['id'] ?>
                                </a>
                            </h3>
                            <p>
                                <?= authEscape((string) $order['order_status']) ?> ·
                                <?= authEscape((string) $order['created_at']) ?> ·
                                ETB <?= authEscape((string) $order['total_amount']) ?>
                            </p>
                            <p>
                                Delivery:
                                <?= authEscape((string) $order['delivery_region']) ?>,
                                <?= authEscape((string) $order['delivery_city']) ?> —
                                <?= authEscape((string) $order['delivery_address']) ?>
                            </p>
                            <ul>
                                <?php foreach ($order['items'] as $item): ?>
                                    <li>
                                        <?= authEscape((string) $item['product_name']) ?> —
                                        <?= authEscape((string) $item['quantity']) ?>
                                        <?= authEscape((string) $item['unit']) ?>,
                                        ETB <?= authEscape((string) $item['subtotal']) ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                            <?php if ($order['order_status'] === 'pending'): ?>
                                <form
                                    method="post"
                                    action="customer-dashboard.php#orders"
                                    onsubmit="return confirm('Cancel this order? Stock will be returned.');"
                                >
                                    <input type="hidden" name="csrf_token" value="<?= authEscape(csrfToken()) ?>">
                                    <input type="hidden" name="action" value="cancel_order">
                                    <input type="hidden" name="order_id" value="<?= (int) $order['id'] ?>">
                                    <button class="auth-submit" type="submit">Cancel order</button>
                                </form>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                <?php endif; ?>
            </section>

            <section id="addresses" aria-labelledby="addressesTitle">
                <h2 id="addressesTitle">Saved addresses</h2>
                <?php if ($addresses === []): ?>
                    <p>No saved addresses yet. Add one below or enter an address during checkout.</p>
                <?php endif; ?>

                <?php foreach ($addresses as $address): ?>
                    <article class="auth-message">
                        <form class="auth-form" method="post" action="customer-dashboard.php#addresses">
                            <input type="hidden" name="csrf_token" value="<?= authEscape(csrfToken()) ?>">
                            <input type="hidden" name="action" value="save_address">
                            <input type="hidden" name="address_id" value="<?= (int) $address['id'] ?>">
                            <label class="auth-field">
                                Region
                                <input name="region" maxlength="100" required
                                       value="<?= authEscape((string) $address['region']) ?>">
                            </label>
                            <label class="auth-field">
                                City
                                <input name="city" maxlength="100" required
                                       value="<?= authEscape((string) $address['city']) ?>">
                            </label>
                            <label class="auth-field">
                                Detailed address
                                <input name="detailed_address" maxlength="500" required
                                       value="<?= authEscape((string) $address['detailed_address']) ?>">
                            </label>
                            <button class="auth-submit" type="submit">Save address</button>
                        </form>
                        <form method="post" action="customer-dashboard.php#addresses">
                            <input type="hidden" name="csrf_token" value="<?= authEscape(csrfToken()) ?>">
                            <input type="hidden" name="action" value="delete_address">
                            <input type="hidden" name="address_id" value="<?= (int) $address['id'] ?>">
                            <button class="auth-submit" type="submit">Delete address</button>
                        </form>
                    </article>
                <?php endforeach; ?>

                <h3>Add an address</h3>
                <form class="auth-form" method="post" action="customer-dashboard.php#addresses">
                    <input type="hidden" name="csrf_token" value="<?= authEscape(csrfToken()) ?>">
                    <input type="hidden" name="action" value="save_address">
                    <label class="auth-field">
                        Region
                        <input name="region" maxlength="100" required
                               value="<?= authEscape($addressValues['region']) ?>">
                    </label>
                    <label class="auth-field">
                        City
                        <input name="city" maxlength="100" required
                               value="<?= authEscape($addressValues['city']) ?>">
                    </label>
                    <label class="auth-field">
                        Detailed address
                        <input name="detailed_address" maxlength="500" required
                               value="<?= authEscape($addressValues['detailed_address']) ?>">
                    </label>
                    <button class="auth-submit" type="submit">Add address</button>
                </form>
            </section>

            <div class="auth-dashboard-actions">
                <a href="index.php">Go to AgriMarket</a>
                <form class="auth-logout" method="post" action="logout.php">
                    <input type="hidden" name="csrf_token" value="<?= authEscape(csrfToken()) ?>">
                    <button type="submit">Sign Out</button>
                </form>
            </div>
        </section>
    </main>
</body>
</html>
