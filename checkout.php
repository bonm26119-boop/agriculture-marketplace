<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/checkout.php';

$user = currentUser();
if ($user === null) {
    redirectTo('login.php?return=checkout');
}

$customerId = (int) ($user['id'] ?? 0);
if ($customerId < 1) {
    http_response_code(403);
    exit('Access denied.');
}

if (
    !isset($_SESSION['price_quote_secret'])
    || !is_string($_SESSION['price_quote_secret'])
    || !preg_match('/^[a-f0-9]{64}$/D', $_SESSION['price_quote_secret'])
) {
    $_SESSION['price_quote_secret'] = bin2hex(random_bytes(32));
}
$priceQuoteSecret = hex2bin($_SESSION['price_quote_secret']);

if (!isset($_SESSION['checkout_token']) || !is_string($_SESSION['checkout_token'])) {
    $_SESSION['checkout_token'] = bin2hex(random_bytes(32));
}
$checkoutToken = $_SESSION['checkout_token'];

$errors = [];
$addresses = [];
$itemsJson = '';
$pricesJson = '';
$priceChanged = false;
$newTotal = '';
$updatedPrices = [];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit('Invalid form session. Reload checkout and try again.');
    }

    $submittedToken = $_POST['checkout_token'] ?? null;
    if (
        !is_string($submittedToken)
        || !hash_equals($checkoutToken, $submittedToken)
    ) {
        http_response_code(403);
        exit('Your checkout session expired. Reload checkout and try again.');
    }

    try {
        $items = checkoutNormalizeItems($_POST['items_json'] ?? null);
        $itemsJson = json_encode(
            array_map(
                static fn (int $productId, string $quantity): array => [
                    'productId' => $productId,
                    'quantity' => $quantity,
                ],
                array_keys($items),
                array_values($items)
            ),
            JSON_THROW_ON_ERROR
        );
        $pricesJson = is_string($_POST['prices_json'] ?? null) ? $_POST['prices_json'] : '';
        $seenPrices = checkoutNormalizePrices($pricesJson, $items, $priceQuoteSecret);

        $pendingPriceConfirmation = $_SESSION['price_confirmation'] ?? null;
        if (is_array($pendingPriceConfirmation)) {
            $basketHash = hash('sha256', $itemsJson);
            if (
                !isset($pendingPriceConfirmation['basket_hash'], $pendingPriceConfirmation['prices'])
                || !hash_equals((string) $pendingPriceConfirmation['basket_hash'], $basketHash)
            ) {
                throw new InvalidArgumentException('Your cart changed. Review it and start checkout again.');
            }
            if (($_POST['confirm_new_prices'] ?? null) !== '1') {
                throw new InvalidArgumentException('Confirm the updated total before placing your order.');
            }
            foreach ($pendingPriceConfirmation['prices'] as $productId => $price) {
                if (($seenPrices[(int) $productId] ?? null) !== $price) {
                    throw new InvalidArgumentException('Product prices could not be verified. Reload checkout and try again.');
                }
            }
        } elseif (($_POST['confirm_new_prices'] ?? null) === '1') {
            throw new InvalidArgumentException('Reload checkout and confirm the updated total again.');
        }

        $addressValue = is_string($_POST['address_id'] ?? null) ? $_POST['address_id'] : 'new';
        $addressId = $addressValue === 'new'
            ? null
            : filter_var($addressValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($addressValue !== 'new' && $addressId === false) {
            throw new InvalidArgumentException('Choose a valid delivery address.');
        }
        $newAddress = $addressValue === 'new'
            ? [
                'region' => is_string($_POST['region'] ?? null) ? $_POST['region'] : '',
                'city' => is_string($_POST['city'] ?? null) ? $_POST['city'] : '',
                'detailed_address' => is_string($_POST['detailed_address'] ?? null)
                    ? $_POST['detailed_address']
                    : '',
            ]
            : null;

        $pdo = getDatabaseConnection();
        $orderId = checkoutCreateOrder(
            $pdo,
            $customerId,
            $addressId === false ? null : $addressId,
            $newAddress,
            $items,
            $seenPrices,
            $checkoutToken
        );
        unset($_SESSION['checkout_token'], $_SESSION['price_confirmation']);
        redirectTo('order-confirmation.php?order_id=' . $orderId);
    } catch (CheckoutPriceChanged $exception) {
        $priceChanged = true;
        $updatedPrices = $exception->prices;
        $newTotal = $exception->total;
        $signedPrices = [];
        foreach ($updatedPrices as $productId => $price) {
            $signedPrices[(string) $productId] = [
                'price' => $price,
                'signature' => hash_hmac(
                    'sha256',
                    $productId . ':' . $price,
                    $priceQuoteSecret
                ),
            ];
        }
        $pricesJson = json_encode($signedPrices, JSON_THROW_ON_ERROR);
        $_SESSION['price_confirmation'] = [
            'basket_hash' => hash('sha256', $itemsJson),
            'prices' => $updatedPrices,
            'total' => $newTotal,
        ];
    } catch (PDOException $exception) {
        $existingOrder = null;
        if ($exception->getCode() === '23000') {
            try {
                $pdo = getDatabaseConnection();
                $lookup = $pdo->prepare(
                    'SELECT id FROM orders WHERE customer_id = :customer_id AND checkout_token = :checkout_token LIMIT 1'
                );
                $lookup->execute([
                    'customer_id' => $customerId,
                    'checkout_token' => $checkoutToken,
                ]);
                $existingOrder = $lookup->fetchColumn();
            } catch (Throwable $lookupException) {
                error_log('Checkout duplicate order lookup failed.');
            }
        }

        if ($existingOrder !== false && $existingOrder !== null) {
            unset($_SESSION['checkout_token'], $_SESSION['price_confirmation']);
            redirectTo('order-confirmation.php?order_id=' . (int) $existingOrder);
        }

        error_log('Checkout database transaction failed.');
        http_response_code(500);
        $errors[] = 'Your order could not be placed. Please try again.';
    } catch (InvalidArgumentException | CheckoutStockUnavailable | CheckoutAccessDenied $exception) {
        $errors[] = $exception->getMessage();
    } catch (Throwable $exception) {
        error_log('Checkout request failed.');
        http_response_code(500);
        $errors[] = 'Checkout is temporarily unavailable. Please try again.';
    }
} elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Allow: GET, POST');
    exit('Method not allowed.');
}

try {
    $pdo = getDatabaseConnection();
    $customerCheck = $pdo->prepare(
        'SELECT role, account_status FROM users WHERE id = :id LIMIT 1'
    );
    $customerCheck->execute(['id' => $customerId]);
    $customer = $customerCheck->fetch();
    if (!$customer || $customer['role'] !== 'customer' || $customer['account_status'] !== 'active') {
        http_response_code(403);
        exit('An active customer account is required to place an order.');
    }

    $addressStatement = $pdo->prepare(
        'SELECT id, region, city, detailed_address
         FROM addresses WHERE user_id = :user_id ORDER BY id DESC'
    );
    $addressStatement->execute(['user_id' => $customerId]);
    $addresses = $addressStatement->fetchAll();
} catch (Throwable $exception) {
    error_log('Checkout page could not load account data.');
    http_response_code(500);
    exit('Checkout is temporarily unavailable. Please try again later.');
}

if ($itemsJson === '') {
    $itemsJson = '[]';
}
if ($pricesJson === '') {
    $pricesJson = '{}';
}
if (!$priceChanged && is_array($_SESSION['price_confirmation'] ?? null)) {
    $pendingConfirmation = $_SESSION['price_confirmation'];
    if (isset($pendingConfirmation['prices'], $pendingConfirmation['total'])) {
        $priceChanged = true;
        $updatedPrices = $pendingConfirmation['prices'];
        $newTotal = (string) $pendingConfirmation['total'];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Checkout | AgriMarket</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="auth.css">
</head>
<body class="auth-page">
    <header class="auth-header">
        <a class="logo" href="index.php">AgriMarket</a>
    </header>
    <main class="auth-main">
        <section class="auth-card" aria-labelledby="checkoutTitle">
            <span class="section-label">SECURE CHECKOUT</span>
            <h1 id="checkoutTitle">Delivery details</h1>
            <p class="auth-intro">Review your cart and choose where your order should be delivered.</p>

            <?php if ($errors !== []): ?>
                <div class="auth-message error" role="alert">
                    <ul>
                        <?php foreach ($errors as $error): ?>
                            <li><?= authEscape($error) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($priceChanged): ?>
                <div class="auth-message" role="status">
                    <strong>A product price changed.</strong>
                    <p>Your updated total is ETB <?= authEscape($newTotal) ?>. Confirm it to place the order.</p>
                </div>
            <?php endif; ?>

            <form class="auth-form" method="post" action="checkout.php" id="checkoutForm">
                <input type="hidden" name="csrf_token" value="<?= authEscape(csrfToken()) ?>">
                <input type="hidden" name="checkout_token" value="<?= authEscape($checkoutToken) ?>">
                <input type="hidden" name="items_json" id="checkoutItems" value="<?= authEscape($itemsJson) ?>">
                <input type="hidden" name="prices_json" id="checkoutPrices" value="<?= authEscape($pricesJson) ?>">

                <label class="auth-field" for="addressId">
                    Delivery address
                    <select id="addressId" name="address_id">
                        <?php foreach ($addresses as $address): ?>
                            <option value="<?= (int) $address['id'] ?>">
                                <?= authEscape((string) $address['city'] . ', ' . $address['region'] . ' — ' . $address['detailed_address']) ?>
                            </option>
                        <?php endforeach; ?>
                        <option value="new" <?= $addresses === [] ? 'selected' : '' ?>>Add a new address</option>
                    </select>
                </label>

                <div id="newAddressFields" <?= $addresses === [] ? '' : 'hidden' ?>>
                    <label class="auth-field" for="region">
                        Region
                        <input id="region" name="region" type="text" maxlength="100" <?= $addresses === [] ? 'required' : 'disabled' ?>>
                    </label>
                    <label class="auth-field" for="city">
                        City
                        <input id="city" name="city" type="text" maxlength="100" <?= $addresses === [] ? 'required' : 'disabled' ?>>
                    </label>
                    <label class="auth-field" for="detailedAddress">
                        Detailed address
                        <textarea id="detailedAddress" name="detailed_address" maxlength="500" rows="3" <?= $addresses === [] ? 'required' : 'disabled' ?>></textarea>
                    </label>
                </div>

                <?php if ($priceChanged): ?>
                    <label class="auth-field">
                        <span><input type="checkbox" name="confirm_new_prices" value="1" required> I confirm the updated prices and total.</span>
                    </label>
                <?php endif; ?>

                <button class="auth-submit" type="submit">
                    <?= $priceChanged ? 'Confirm and place pending order' : 'Place pending order' ?>
                </button>
                <a class="auth-links" href="index.php#products">Return to marketplace</a>
            </form>
        </section>
    </main>
    <script>
        const addressSelect = document.getElementById("addressId");
        const newAddressFields = document.getElementById("newAddressFields");
        const newAddressInputs = newAddressFields.querySelectorAll("input, textarea");
        const checkoutForm = document.getElementById("checkoutForm");
        const checkoutItems = document.getElementById("checkoutItems");
        const checkoutPrices = document.getElementById("checkoutPrices");
        const priceConfirmation = <?= $priceChanged ? 'true' : 'false' ?>;

        function updateAddressFields() {
            const isNewAddress = addressSelect.value === "new";
            newAddressFields.hidden = !isNewAddress;
            newAddressInputs.forEach(input => {
                input.disabled = !isNewAddress;
                input.required = isNewAddress;
            });
        }

        addressSelect.addEventListener("change", updateAddressFields);
        updateAddressFields();
        checkoutForm.addEventListener("submit", event => {
            let savedCart;
            try {
                savedCart = JSON.parse(localStorage.getItem("agriCart") || "[]");
            } catch (error) {
                savedCart = null;
            }
            if (!Array.isArray(savedCart) || savedCart.length === 0) {
                event.preventDefault();
                alert("Your cart is empty. Return to the marketplace and add products.");
                return;
            }

            const items = [];
            const prices = {};
            for (const item of savedCart) {
                const quantity = String(item && item.quantity);
                if (
                    !item
                    || !Number.isInteger(Number(item.productId))
                    || Number(item.productId) < 1
                    || !/^\d{1,9}(?:\.\d{1,3})?$/.test(quantity)
                    || !Number.isFinite(Number(quantity))
                    || Number(quantity) <= 0
                    || typeof item.price !== "string"
                    || typeof item.priceSignature !== "string"
                ) {
                    event.preventDefault();
                    alert("Your cart contains an item that cannot be checked out. Return to the marketplace.");
                    return;
                }
                items.push({ productId: Number(item.productId), quantity });
                prices[String(item.productId)] = {
                    price: item.price,
                    signature: item.priceSignature
                };
            }
            if (priceConfirmation) {
                const submittedItems = JSON.parse(checkoutItems.value);
                const normalize = values => values
                    .map(item => [Number(item.productId), String(item.quantity)])
                    .sort((left, right) => left[0] - right[0]);
                if (JSON.stringify(normalize(items)) !== JSON.stringify(normalize(submittedItems))) {
                    event.preventDefault();
                    alert("Your cart changed. Return to the marketplace and start checkout again.");
                }
                return;
            }
            checkoutItems.value = JSON.stringify(items);
            checkoutPrices.value = JSON.stringify(prices);
        });
    </script>
</body>
</html>
