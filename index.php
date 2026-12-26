<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

$escape = static fn (string $value): string =>
    htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$safeImage = static function (?string $image) use ($escape): string {
    $fallback = 'assets/images/product-fallback.svg';
    if ($image === null) {
        return $fallback;
    }

    if (!preg_match(
        '#^(?:assets/images/[A-Za-z0-9_-]+(?:\.[A-Za-z0-9]+)?|uploads/products/[a-f0-9]{32}\.(?:jpg|png|webp))$#D',
        $image
    )) {
        return $fallback;
    }

    $fullPath = __DIR__ . DIRECTORY_SEPARATOR
        . str_replace('/', DIRECTORY_SEPARATOR, $image);
    return is_file($fullPath) ? $image : $fallback;
};

$categorySlug = static function (string $name): string {
    $slug = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', $name) ?? ''));
    return trim($slug, '-');
};

if (
    !isset($_SESSION['price_quote_secret'])
    || !is_string($_SESSION['price_quote_secret'])
    || !preg_match('/^[a-f0-9]{64}$/D', $_SESSION['price_quote_secret'])
) {
    $_SESSION['price_quote_secret'] = bin2hex(random_bytes(32));
}
$priceQuoteSecret = hex2bin($_SESSION['price_quote_secret']);
$canonicalPrice = static function (string $price): string {
    [$whole, $fraction] = array_pad(explode('.', $price, 2), 2, '');
    $whole = ltrim($whole, '0');
    return ($whole === '' ? '0' : $whole) . '.' . str_pad($fraction, 2, '0');
};

$products = [];
$categories = [];
$databaseUnavailable = false;

try {
    $pdo = getDatabaseConnection();
    $categoryStatement = $pdo->query(
        'SELECT DISTINCT c.id, c.category_name
         FROM categories AS c
         INNER JOIN products AS p ON p.category_id = c.id
         INNER JOIN users AS u ON u.id = p.farmer_id
         WHERE p.status = \'available\'
           AND p.quantity_available > 0
           AND p.price > 0
           AND u.role = \'farmer\'
           AND u.account_status = \'active\'
         ORDER BY c.category_name'
    );
    $categories = $categoryStatement->fetchAll();

    $productStatement = $pdo->query(
        'SELECT p.id, p.product_name, p.category_id, p.price,
                p.quantity_available, p.unit, p.image, c.category_name
         FROM products AS p
         INNER JOIN categories AS c ON c.id = p.category_id
         INNER JOIN users AS u ON u.id = p.farmer_id
         WHERE p.status = \'available\'
           AND p.quantity_available > 0
           AND p.price > 0
           AND u.role = \'farmer\'
           AND u.account_status = \'active\'
         ORDER BY p.created_at DESC, p.id DESC'
    );
    $products = $productStatement->fetchAll();
} catch (Throwable $exception) {
    error_log('Public storefront could not load database products.');
    $databaseUnavailable = true;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="AgriMarket connects Ethiopian farmers with customers for fresh, affordable agricultural products.">
    <title>AgriMarket - Agriculture Marketplace</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
    <header>
        <nav class="navbar" aria-label="Main navigation">
            <a class="logo" href="#home" aria-label="AgriMarket home">AgriMarket</a>

            <button class="menu-toggle" id="menuToggle" type="button" aria-expanded="false" aria-controls="navLinks">
                <span></span>
                <span></span>
                <span></span>
                <span class="sr-only">Toggle menu</span>
            </button>

            <ul class="nav-links" id="navLinks">
                <li><a href="#home" data-i18n="home">Home</a></li>
                <li><a href="#products" data-i18n="products">Products</a></li>
                <li><a href="#about" data-i18n="about">About</a></li>
                <li><a href="#contact" data-i18n="contact">Contact</a></li>
                <li><a href="login.php" data-i18n="signIn">Sign In</a></li>
                <li><a href="register.php" data-i18n="register">Register</a></li>
            </ul>

            <div class="nav-actions">
                <div class="language-control">
                    <span class="language-icon" aria-hidden="true">🌐</span>
                    <label class="sr-only" for="languageSelect" data-i18n="languageLabel">Language</label>
                    <select id="languageSelect">
                        <option value="en">English</option>
                        <option value="am">Amharic</option>
                        <option value="om">Afaan Oromoo</option>
                    </select>
                </div>

                <button id="themeToggle" type="button" aria-label="Color theme" aria-pressed="false">
                    <span class="theme-icon" id="themeIcon" aria-hidden="true">☾</span>
                    <span id="themeLabel">Dark Mode</span>
                </button>

                <button id="cartBtn" type="button" aria-haspopup="dialog">
                    <span data-i18n="cart">Cart</span>
                    (<span id="cartCount">0</span>)
                </button>
            </div>
        </nav>
    </header>

    <main>
        <section id="home" class="hero">
            <div class="hero-content">
                <div class="hero-copy">
                    <span class="hero-label"><span class="hero-label-dot"></span><span data-i18n="heroLabel">From local farms to your table</span></span>
                    <h1 data-i18n="heroTitle">Fresh Products From Farmers to You</h1>
                    <p data-i18n="heroText">Buy fresh agricultural products directly from local farmers at affordable prices.</p>
                    <div class="hero-actions">
                        <a class="shop-btn" href="#products" data-i18n="explore">Explore Products</a>
                        <a class="hero-secondary-link" href="#about" data-i18n="about">About</a>
                    </div>
                    <div class="hero-highlights">
                        <span><span class="hero-check" aria-hidden="true">✓</span><span data-i18n="feature1">Supporting Farmers</span></span>
                        <span><span class="hero-check" aria-hidden="true">✓</span><span data-i18n="feature3">Fresh Products</span></span>
                    </div>
                </div>
                <div class="hero-visual">
                    <div class="hero-image-frame">
                        <img src="https://images.unsplash.com/photo-1500382017468-9049fed747ef?w=1100" alt="Green farmland stretching toward the horizon">
                        <span class="hero-image-badge"><span class="hero-label-dot"></span><span data-i18n="heroLabel">From local farms to your table</span></span>
                        <div class="hero-image-caption">
                            <span class="hero-caption-mark" aria-hidden="true">✦</span>
                            <span data-i18n="feature3">Fresh Products</span>
                        </div>
                    </div>
                    <span class="hero-visual-orbit" aria-hidden="true"></span>
                </div>
            </div>
        </section>

        <section class="search-section" aria-label="Find products">
            <label class="sr-only" for="searchInput">Search products</label>
            <input type="search" id="searchInput" placeholder="Search agricultural products..." autocomplete="off">

            <label class="sr-only" for="categoryFilter">Filter by category</label>
            <select id="categoryFilter">
                <option value="all">All Categories</option>
                <?php foreach ($categories as $category): ?>
                    <?php $slug = $categorySlug((string) $category['category_name']); ?>
                    <option value="<?= $escape($slug) ?>"><?= $escape((string) $category['category_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </section>

        <section id="products" class="products-section">
            <div class="products-heading">
                <div>
                    <span class="section-label" data-i18n="heroLabel">From local farms to your table</span>
                    <h2 data-i18n="productTitle">Our Agricultural Products</h2>
                </div>
                <p data-i18n="heroText">Buy fresh agricultural products directly from local farmers at affordable prices.</p>
            </div>
            <p class="empty-state" id="emptyState" hidden>No products match your search.</p>

                        <div class="product-container" id="productContainer">
                <?php if ($databaseUnavailable): ?>
                    <p class="empty-state database-error">Products are temporarily unavailable.</p>
                <?php elseif ($products === []): ?>
                    <p class="empty-state">No products are available right now.</p>
                <?php else: ?>
                    <?php foreach ($products as $product): ?>
                        <?php
                        $productId = (int) $product['id'];
                        $productName = (string) $product['product_name'];
                        $categoryName = (string) $product['category_name'];
                        $categoryNameSlug = $categorySlug($categoryName);
                        $price = (string) $product['price'];
                        $stock = (string) $product['quantity_available'];
                        $unit = (string) $product['unit'];
                        $image = $safeImage($product['image'] === null ? null : (string) $product['image']);
                        if (
                            !preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D', $price)
                            || !preg_match('/[1-9]/', $price)
                        ) {
                            continue;
                        }
                        if (
                            !preg_match('/^\d{1,9}(?:\.\d{1,3})?$/D', $stock)
                            || !preg_match('/[1-9]/', $stock)
                        ) {
                            continue;
                        }
                        $priceSignature = hash_hmac(
                            'sha256',
                            $productId . ':' . $canonicalPrice($price),
                            $priceQuoteSecret
                        );
                        $displayPrice = rtrim(rtrim($canonicalPrice($price), '0'), '.');
                        ?>
                        <article class="product-card"
                                 data-product-id="<?= $escape((string) $productId) ?>"
                                 data-category="<?= $escape($categoryNameSlug) ?>"
                                 data-price="<?= $escape($price) ?>"
                                 data-price-signature="<?= $escape($priceSignature) ?>"
                                 data-unit="<?= $escape($unit) ?>"
                                 data-stock="<?= $escape($stock) ?>">
                            <img src="<?= $escape($image) ?>"
                                 alt="<?= $escape($productName) ?>"
                                 loading="lazy"
                                 decoding="async">
                            <h3><?= $escape($productName) ?></h3>
                            <p data-category-label>Category: <?= $escape($categoryName) ?></p>
                            <p data-price-label>
                                Price: <?= $escape($displayPrice) ?>
                                ETB / <?= $escape($unit) ?>
                            </p>
                            <button class="add-to-cart" type="button">Add to Cart</button>
                        </article>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>
        <section id="about" class="about-section">
            <div class="about-card">
                <span class="section-label" data-i18n="aboutLabel">OUR MISSION</span>
                <h2 data-i18n="aboutTitle">Connecting Farmers and Customers</h2>
                <p data-i18n="aboutText">AgriMarket is an agriculture marketplace designed to connect Ethiopian farmers directly with customers. Our platform helps farmers reach more buyers and makes fresh produce easier to access.</p>
                <div class="about-features">
                    <div class="about-feature"><h3 aria-hidden="true">🌱</h3><p data-i18n="feature1">Supporting Farmers</p></div>
                    <div class="about-feature"><h3 aria-hidden="true">🛒</h3><p data-i18n="feature2">Easy Shopping</p></div>
                    <div class="about-feature"><h3 aria-hidden="true">🌾</h3><p data-i18n="feature3">Fresh Products</p></div>
                </div>
            </div>
        </section>

        <section id="contact" class="contact-section">
            <div class="contact-content">
                <span class="section-label" data-i18n="contactLabel">GET IN TOUCH</span>
                <h2 data-i18n="contactTitle">Contact AgriMarket</h2>
                <p data-i18n="contactText">Have questions about agricultural products or selling through our marketplace? Contact us.</p>
                <div class="contact-cards">
                    <article class="contact-card">
                        <span class="contact-icon" aria-hidden="true">✉</span>
                        <h3 data-i18n="emailLabel">Email</h3>
                        <a href="mailto:agrimarket@example.com">agrimarket@example.com</a>
                    </article>
                    <article class="contact-card">
                        <span class="contact-icon" aria-hidden="true">☎</span>
                        <h3 data-i18n="phoneLabel">Phone</h3>
                        <a href="tel:+251900000000">+251 900 000 000</a>
                    </article>
                    <article class="contact-card">
                        <span class="contact-icon" aria-hidden="true">⌖</span>
                        <h3 data-i18n="locationLabel">Location</h3>
                        <p>Ethiopia</p>
                    </article>
                </div>
            </div>
        </section>
    </main>

    <footer>
        <div class="footer-content">
            <a class="footer-brand" href="#home">AgriMarket</a>
            <p data-i18n="footer">&copy; 2026 AgriMarket. Agriculture Production Marketplace System.</p>
        </div>
    </footer>

    <div class="cart-overlay" id="cartOverlay" hidden>
        <aside class="cart-drawer" role="dialog" aria-modal="true" aria-labelledby="cartTitle">
            <div class="cart-header">
                <h2 id="cartTitle" data-i18n="cartTitle">Your Cart</h2>
                <button class="cart-close" id="cartClose" type="button" aria-label="Close cart">&times;</button>
            </div>
            <div id="cartItems" class="cart-items"></div>
            <div class="cart-footer">
                <strong><span data-i18n="total">Total</span>: <span id="cartTotal">0 ETB</span></strong>
                <div class="cart-footer-actions">
                    <a href="checkout.php" class="checkout-link">Checkout</a>
                    <button id="clearCart" type="button" data-i18n="clearCart">Clear Cart</button>
                </div>
            </div>
        </aside>
    </div>

    <div class="toast" id="toast" role="status" aria-live="polite"></div>
    <script src="script.js"></script>
</body>
</html>
