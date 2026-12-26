<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

$user = requireRole('farmer');
$farmerId = (int) ($user['id'] ?? 0);
if ($farmerId < 1) {
    http_response_code(403);
    exit('Access denied.');
}

function farmerDashboardSaveImage(array $file, bool $required): ?string
{
    $uploadError = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if (!is_int($uploadError)) {
        throw new RuntimeException('The image upload could not be processed.');
    }

    if ($uploadError === UPLOAD_ERR_NO_FILE) {
        if ($required) {
            throw new RuntimeException('Choose an image for this product.');
        }

        return null;
    }

    if ($uploadError !== UPLOAD_ERR_OK) {
        throw new RuntimeException('The image upload failed. Choose another image and try again.');
    }

    $temporaryPath = $file['tmp_name'] ?? null;
    if (!is_string($temporaryPath) || !is_uploaded_file($temporaryPath)) {
        throw new RuntimeException('The uploaded image is invalid.');
    }

    $actualSize = filesize($temporaryPath);
    if ($actualSize === false || $actualSize > 5 * 1024 * 1024) {
        throw new RuntimeException('Product images must be 5 MB or smaller.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $finfo->file($temporaryPath);
    $extensions = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    if (!is_string($mimeType) || !isset($extensions[$mimeType])) {
        throw new RuntimeException('Use a JPEG, PNG, or WebP product image.');
    }

    $imageInfo = @getimagesize($temporaryPath);
    if (
        $imageInfo === false
        || !isset($imageInfo[0], $imageInfo[1])
        || $imageInfo[0] < 1
        || $imageInfo[1] < 1
        || $imageInfo[0] > 10000
        || $imageInfo[1] > 10000
        || $imageInfo[0] * $imageInfo[1] > 40000000
    ) {
        throw new RuntimeException('The selected file is not a supported product image.');
    }

    $uploadDirectory = __DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'products';
    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
        throw new RuntimeException('Image storage is unavailable. Please try again later.');
    }

    $fileName = bin2hex(random_bytes(16)) . '.' . $extensions[$mimeType];
    if (!move_uploaded_file($temporaryPath, $uploadDirectory . DIRECTORY_SEPARATOR . $fileName)) {
        throw new RuntimeException('The image could not be saved. Please try again.');
    }

    return 'uploads/products/' . $fileName;
}

function farmerDashboardRemoveImage(?string $imagePath): void
{
    if (
        $imagePath === null
        || !preg_match('#^uploads/products/[a-f0-9]{32}\.(?:jpg|png|webp)$#D', $imagePath)
    ) {
        return;
    }

    $fullPath = __DIR__ . DIRECTORY_SEPARATOR
        . str_replace('/', DIRECTORY_SEPARATOR, $imagePath);
    if (is_file($fullPath) && !unlink($fullPath)) {
        error_log('A farmer product image could not be removed.');
    }
}

try {
    $pdo = getDatabaseConnection();
    $categoryStatement = $pdo->query('SELECT id, category_name FROM categories ORDER BY category_name');
    $categories = $categoryStatement->fetchAll();
} catch (Throwable $exception) {
    error_log('Farmer dashboard could not load its database data.');
    http_response_code(500);
    exit('The farmer dashboard is temporarily unavailable. Please try again later.');
}

$categoryIds = [];
foreach ($categories as $category) {
    $categoryIds[(int) $category['id']] = true;
}

$errors = [];
$successMessage = takeAuthFlash();
$editingProduct = null;
$formValues = [
    'product_name' => '',
    'description' => '',
    'category_id' => '',
    'price' => '',
    'quantity_available' => '',
    'unit' => '',
];

$findOwnedProduct = static function (int $productId) use ($pdo, $farmerId): array|false {
    $statement = $pdo->prepare(
        'SELECT id, category_id, product_name, description, price,
                quantity_available, unit, image, status
         FROM products
         WHERE id = :id AND farmer_id = :farmer_id
         LIMIT 1'
    );
    $statement->execute([
        'id' => $productId,
        'farmer_id' => $farmerId,
    ]);

    return $statement->fetch();
};

$loadFormValues = static function (array $product) use (&$formValues): void {
    $formValues = [
        'product_name' => (string) $product['product_name'],
        'description' => (string) ($product['description'] ?? ''),
        'category_id' => (string) $product['category_id'],
        'price' => (string) $product['price'],
        'quantity_available' => (string) $product['quantity_available'],
        'unit' => (string) $product['unit'],
    ];
};

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($requestMethod !== 'GET' && $requestMethod !== 'POST') {
    http_response_code(405);
    header('Allow: GET, POST');
    exit('Method not allowed.');
}

if ($requestMethod === 'GET' && isset($_GET['edit'])) {
    $requestedId = filter_var($_GET['edit'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($requestedId === false) {
        http_response_code(404);
        exit('Product not found.');
    }

    $editingProduct = $findOwnedProduct((int) $requestedId);
    if ($editingProduct === false) {
        http_response_code(404);
        exit('Product not found.');
    }
    $loadFormValues($editingProduct);
}

if ($requestMethod === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit('Invalid form session. Reload the page and try again.');
    }

    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if ($action === 'delete') {
        $productId = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        if ($productId === false) {
            http_response_code(404);
            exit('Product not found.');
        }

        $product = $findOwnedProduct((int) $productId);
        if ($product === false) {
            http_response_code(404);
            exit('Product not found.');
        }

        try {
            $deleteStatement = $pdo->prepare(
                'DELETE FROM products WHERE id = :id AND farmer_id = :farmer_id'
            );
            $deleteStatement->execute([
                'id' => (int) $productId,
                'farmer_id' => $farmerId,
            ]);

            if ($deleteStatement->rowCount() !== 1) {
                http_response_code(404);
                exit('Product not found.');
            }

            farmerDashboardRemoveImage($product['image'] === null ? null : (string) $product['image']);
            setAuthFlash('Product deleted successfully.');
            redirectTo('farmer-dashboard.php');
        } catch (PDOException $exception) {
            error_log('Farmer product deletion failed.');
            if ($exception->getCode() === '23000') {
                $errors[] = 'This product is linked to an order and cannot be deleted.';
            } else {
                $errors[] = 'The product could not be deleted. Please try again later.';
            }
        }
    } elseif ($action === 'save') {
        $productIdValue = is_string($_POST['product_id'] ?? null)
            ? trim($_POST['product_id'])
            : '';
        $productId = null;
        if ($productIdValue !== '') {
            $validatedId = filter_var($productIdValue, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1],
            ]);
            if ($validatedId === false) {
                http_response_code(404);
                exit('Product not found.');
            }

            $productId = (int) $validatedId;
            $editingProduct = $findOwnedProduct($productId);
            if ($editingProduct === false) {
                http_response_code(404);
                exit('Product not found.');
            }
            $loadFormValues($editingProduct);
        }

        foreach (array_keys($formValues) as $field) {
            $formValues[$field] = is_string($_POST[$field] ?? null)
                ? trim($_POST[$field])
                : '';
        }
        $formValues['product_name'] = preg_replace(
            '/[\x00-\x1F\x7F]/u',
            '',
            $formValues['product_name']
        ) ?? '';
        $formValues['description'] = preg_replace(
            '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u',
            '',
            $formValues['description']
        ) ?? '';
        $formValues['unit'] = preg_replace('/[\x00-\x1F\x7F]/u', '', $formValues['unit']) ?? '';

        $nameLength = mb_strlen($formValues['product_name'], 'UTF-8');
        if ($formValues['product_name'] === '' || $nameLength > 180) {
            $errors[] = 'Enter a product name up to 180 characters long.';
        }
        if (mb_strlen($formValues['description'], 'UTF-8') > 5000) {
            $errors[] = 'The product description cannot exceed 5,000 characters.';
        }

        $categoryId = filter_var($formValues['category_id'], FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        if ($categoryId === false || !isset($categoryIds[(int) $categoryId])) {
            $errors[] = 'Choose a valid product category.';
        }

        $price = $formValues['price'];
        if (
            !preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D', $price)
            || !preg_match('/[1-9]/', $price)
        ) {
            $errors[] = 'Enter a price greater than ETB 0 with up to two decimal places.';
        }

        $quantity = $formValues['quantity_available'];
        if (!preg_match('/^\d{1,9}(?:\.\d{1,3})?$/D', $quantity)) {
            $errors[] = 'Enter an available quantity with up to three decimal places.';
        }

        if (
            $formValues['unit'] === ''
            || !preg_match('/^[\p{L}\p{N}][\p{L}\p{N}\s.\/-]{0,29}$/u', $formValues['unit'])
        ) {
            $errors[] = 'Enter a valid unit, such as kg, bunch, or piece.';
        }

        if ($errors === []) {
            $uploadedImage = null;
            try {
                $imageFile = is_array($_FILES['image'] ?? null) ? $_FILES['image'] : [];
                $uploadedImage = farmerDashboardSaveImage($imageFile, $productId === null);

                if ($productId === null) {
                    $saveStatement = $pdo->prepare(
                        'INSERT INTO products
                            (farmer_id, category_id, product_name, description, price,
                             quantity_available, unit, image, status)
                         VALUES
                            (:farmer_id, :category_id, :product_name, :description, :price,
                             :quantity_available, :unit, :image, \'available\')'
                    );
                    $saveStatement->execute([
                        'farmer_id' => $farmerId,
                        'category_id' => (int) $categoryId,
                        'product_name' => $formValues['product_name'],
                        'description' => $formValues['description'] === '' ? null : $formValues['description'],
                        'price' => $price,
                        'quantity_available' => $quantity,
                        'unit' => $formValues['unit'],
                        'image' => $uploadedImage,
                    ]);
                    setAuthFlash('Product added successfully.');
                } else {
                    $imagePath = $uploadedImage
                        ?? ($editingProduct['image'] === null ? null : (string) $editingProduct['image']);
                    $saveStatement = $pdo->prepare(
                        'UPDATE products
                         SET category_id = :category_id,
                             product_name = :product_name,
                             description = :description,
                             price = :price,
                             quantity_available = :quantity_available,
                             unit = :unit,
                             image = :image
                         WHERE id = :id AND farmer_id = :farmer_id'
                    );
                    $saveStatement->execute([
                        'category_id' => (int) $categoryId,
                        'product_name' => $formValues['product_name'],
                        'description' => $formValues['description'] === '' ? null : $formValues['description'],
                        'price' => $price,
                        'quantity_available' => $quantity,
                        'unit' => $formValues['unit'],
                        'image' => $imagePath,
                        'id' => $productId,
                        'farmer_id' => $farmerId,
                    ]);
                    if ($saveStatement->rowCount() === 0) {
                        $existsStatement = $pdo->prepare(
                            'SELECT 1 FROM products WHERE id = :id AND farmer_id = :farmer_id LIMIT 1'
                        );
                        $existsStatement->execute([
                            'id' => $productId,
                            'farmer_id' => $farmerId,
                        ]);
                        if (!$existsStatement->fetchColumn()) {
                            if ($uploadedImage !== null) {
                                farmerDashboardRemoveImage($uploadedImage);
                            }
                            http_response_code(404);
                            exit('Product not found.');
                        }
                    }

                    if ($uploadedImage !== null) {
                        farmerDashboardRemoveImage(
                            $editingProduct['image'] === null ? null : (string) $editingProduct['image']
                        );
                    }
                    setAuthFlash('Product updated successfully.');
                }

                redirectTo('farmer-dashboard.php');
            } catch (RuntimeException $exception) {
                $errors[] = $exception->getMessage();
            } catch (PDOException $exception) {
                if ($uploadedImage !== null) {
                    farmerDashboardRemoveImage($uploadedImage);
                }
                error_log('Farmer product save failed.');
                http_response_code(500);
                $errors[] = 'The product could not be saved. Please try again later.';
            }
        }
    } else {
        $errors[] = 'Choose a valid product action.';
    }
}

try {
    $productStatement = $pdo->prepare(
        'SELECT p.id, p.product_name, p.description, p.price, p.quantity_available,
                p.unit, p.image, p.status, p.created_at, c.category_name
         FROM products AS p
         INNER JOIN categories AS c ON c.id = p.category_id
         WHERE p.farmer_id = :farmer_id
         ORDER BY p.created_at DESC, p.id DESC'
    );
    $productStatement->execute(['farmer_id' => $farmerId]);
    $products = $productStatement->fetchAll();
} catch (PDOException $exception) {
    error_log('Farmer product list could not be loaded.');
    http_response_code(500);
    exit('Products are temporarily unavailable. Please try again later.');
}

$availableProductCount = count(array_filter(
    $products,
    static fn (array $product): bool => $product['status'] === 'available'
));
$formatQuantity = static function (string $quantity): string {
    return rtrim(rtrim(number_format((float) $quantity, 3, '.', ''), '0'), '.');
};
$safeProductImage = static function (?string $image): string {
    if (
        $image !== null
        && preg_match(
            '#^(?:assets/images/[A-Za-z0-9._/-]+|uploads/products/[a-f0-9]{32}\.(?:jpg|png|webp))$#D',
            $image
        )
    ) {
        return $image;
    }

    return 'assets/images/product-fallback.svg';
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Farmer Dashboard | AgriMarket</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="auth.css">
</head>
<body class="auth-page farmer-dashboard-page">
    <header class="auth-header farmer-header">
        <a class="logo" href="index.html">AgriMarket</a>
        <div class="farmer-header-actions">
            <a href="index.html">Marketplace</a>
            <form class="auth-logout" method="post" action="logout.php">
                <input type="hidden" name="csrf_token" value="<?= authEscape(csrfToken()) ?>">
                <button type="submit">Sign Out</button>
            </form>
        </div>
    </header>

    <main class="farmer-layout">
        <aside class="farmer-sidebar" aria-label="Dashboard navigation">
            <p class="farmer-sidebar-label">FARMER WORKSPACE</p>
            <nav>
                <a class="farmer-nav-link active" href="#overview">Overview</a>
                <a class="farmer-nav-link" href="#my-products">My products</a>
                <a class="farmer-nav-link" href="#product-form">Add product</a>
            </nav>
            <div class="farmer-sidebar-note">
                <span aria-hidden="true">🌱</span>
                <p>Bring your harvest to more customers.</p>
            </div>
        </aside>

        <div class="farmer-content">
            <section class="farmer-welcome" id="overview">
                <div>
                    <span class="section-label">FARMER DASHBOARD</span>
                    <h1>Good to see you, <?= authEscape((string) $user['full_name']) ?></h1>
                    <p>Manage your harvest and keep your product listings up to date.</p>
                </div>
                <a class="farmer-primary-link" href="#product-form">＋ Add a product</a>
            </section>

            <?php if ($successMessage !== null): ?>
                <p class="farmer-notice success" role="status"><?= authEscape($successMessage) ?></p>
            <?php endif; ?>
            <?php if ($errors !== []): ?>
                <div class="farmer-notice error" role="alert">
                    <ul>
                        <?php foreach ($errors as $error): ?>
                            <li><?= authEscape($error) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <section class="farmer-stats" aria-label="Product overview">
                <article class="farmer-stat-card">
                    <span class="farmer-stat-icon" aria-hidden="true">▧</span>
                    <div>
                        <p>Total products</p>
                        <strong><?= count($products) ?></strong>
                    </div>
                </article>
                <article class="farmer-stat-card">
                    <span class="farmer-stat-icon available" aria-hidden="true">✓</span>
                    <div>
                        <p>Available listings</p>
                        <strong><?= $availableProductCount ?></strong>
                    </div>
                </article>
            </section>

            <section class="farmer-section" id="my-products">
                <div class="farmer-section-heading">
                    <div>
                        <span class="section-label">YOUR CATALOG</span>
                        <h2>My products</h2>
                    </div>
                    <span class="farmer-count"><?= count($products) ?> listed</span>
                </div>

                <?php if ($products === []): ?>
                    <div class="farmer-empty-state">
                        <span aria-hidden="true">🌾</span>
                        <h3>Your catalog is ready for its first harvest</h3>
                        <p>Add a product to start building your marketplace listing.</p>
                        <a class="farmer-primary-link" href="#product-form">Add your first product</a>
                    </div>
                <?php else: ?>
                    <div class="farmer-product-grid">
                        <?php foreach ($products as $product): ?>
                            <?php
                            $imagePath = $safeProductImage(
                                $product['image'] === null ? null : (string) $product['image']
                            );
                            $statusLabel = ucfirst((string) $product['status']);
                            ?>
                            <article class="farmer-product-card">
                                <div class="farmer-product-image-wrap">
                                    <img
                                        src="<?= authEscape($imagePath) ?>"
                                        alt="<?= authEscape((string) $product['product_name']) ?>"
                                        loading="lazy"
                                        onerror="this.onerror=null;this.src='assets/images/product-fallback.svg';"
                                    >
                                    <span class="farmer-status <?= authEscape((string) $product['status']) ?>">
                                        <?= authEscape($statusLabel) ?>
                                    </span>
                                </div>
                                <div class="farmer-product-info">
                                    <p class="farmer-product-category"><?= authEscape((string) $product['category_name']) ?></p>
                                    <h3><?= authEscape((string) $product['product_name']) ?></h3>
                                    <p class="farmer-product-quantity">
                                        <?= authEscape($formatQuantity((string) $product['quantity_available'])) ?>
                                        <?= authEscape((string) $product['unit']) ?> available
                                    </p>
                                    <p class="farmer-product-price">
                                        ETB <?= authEscape(number_format((float) $product['price'], 2)) ?>
                                    </p>
                                    <div class="farmer-product-actions">
                                        <a href="farmer-dashboard.php?edit=<?= (int) $product['id'] ?>#product-form">Edit</a>
                                        <form
                                            method="post"
                                            action="farmer-dashboard.php"
                                            onsubmit="return confirm('Delete this product listing? This cannot be undone.');"
                                        >
                                            <input type="hidden" name="csrf_token" value="<?= authEscape(csrfToken()) ?>">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>">
                                            <button type="submit">Delete</button>
                                        </form>
                                    </div>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>

            <section class="farmer-section farmer-form-section" id="product-form">
                <div class="farmer-section-heading">
                    <div>
                        <span class="section-label">PRODUCT DETAILS</span>
                        <h2><?= $editingProduct === null ? 'Add a product' : 'Edit product' ?></h2>
                    </div>
                    <?php if ($editingProduct !== null): ?>
                        <a class="farmer-cancel-link" href="farmer-dashboard.php">Cancel editing</a>
                    <?php endif; ?>
                </div>
                <form class="farmer-product-form" method="post" action="farmer-dashboard.php" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= authEscape(csrfToken()) ?>">
                    <input type="hidden" name="action" value="save">
                    <?php if ($editingProduct !== null): ?>
                        <input type="hidden" name="product_id" value="<?= (int) $editingProduct['id'] ?>">
                    <?php endif; ?>

                    <label class="auth-field">
                        Product name
                        <input
                            type="text"
                            name="product_name"
                            maxlength="180"
                            value="<?= authEscape($formValues['product_name']) ?>"
                            required
                        >
                    </label>

                    <label class="auth-field">
                        Category
                        <select name="category_id" required <?= $categories === [] ? 'disabled' : '' ?>>
                            <option value="">Choose a category</option>
                            <?php foreach ($categories as $category): ?>
                                <option
                                    value="<?= (int) $category['id'] ?>"
                                    <?= $formValues['category_id'] === (string) $category['id'] ? 'selected' : '' ?>
                                >
                                    <?= authEscape((string) $category['category_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>

                    <label class="auth-field farmer-description-field">
                        Description <span class="auth-help">Optional, up to 5,000 characters</span>
                        <textarea name="description" rows="4" maxlength="5000"><?= authEscape($formValues['description']) ?></textarea>
                    </label>

                    <label class="auth-field">
                        Price (ETB)
                        <input
                            type="number"
                            name="price"
                            min="0.01"
                            step="0.01"
                            max="9999999999.99"
                            value="<?= authEscape($formValues['price']) ?>"
                            required
                        >
                    </label>

                    <label class="auth-field">
                        Available quantity
                        <input
                            type="number"
                            name="quantity_available"
                            min="0"
                            step="0.001"
                            max="999999999.999"
                            value="<?= authEscape($formValues['quantity_available']) ?>"
                            required
                        >
                    </label>

                    <label class="auth-field">
                        Unit
                        <input
                            type="text"
                            name="unit"
                            maxlength="30"
                            placeholder="kg, bunch, piece"
                            value="<?= authEscape($formValues['unit']) ?>"
                            required
                        >
                    </label>

                    <label class="auth-field farmer-image-field">
                        Product image
                        <input
                            type="file"
                            name="image"
                            accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                            <?= $editingProduct === null ? 'required' : '' ?>
                        >
                        <span class="auth-help">
                            JPEG, PNG, or WebP; maximum 5 MB<?= $editingProduct === null ? '' : '. Leave empty to keep the current image.' ?>
                        </span>
                    </label>

                    <?php if ($categories === []): ?>
                        <p class="farmer-category-warning">
                            Product categories are not configured. Please contact the marketplace administrator.
                        </p>
                    <?php endif; ?>

                    <button class="auth-submit farmer-form-submit" type="submit" <?= $categories === [] ? 'disabled' : '' ?>>
                        <?= $editingProduct === null ? 'Add product' : 'Save changes' ?>
                    </button>
                </form>
            </section>
        </div>
    </main>
</body>
</html>
