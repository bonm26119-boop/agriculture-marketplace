<?php
declare(strict_types=1);

function farmerDeleteOrUnlistProduct(PDO $pdo, int $farmerId, int $productId): ?array
{
    $pdo->beginTransaction();
    try {
        $productStatement = $pdo->prepare(
            'SELECT image FROM products WHERE id = :id AND farmer_id = :farmer_id FOR UPDATE'
        );
        $productStatement->execute([
            'id' => $productId,
            'farmer_id' => $farmerId,
        ]);
        $product = $productStatement->fetch();
        if ($product === false) {
            $pdo->rollBack();
            return null;
        }

        $orderedStatement = $pdo->prepare(
            'SELECT 1 FROM order_items WHERE product_id = :product_id LIMIT 1 FOR UPDATE'
        );
        $orderedStatement->execute(['product_id' => $productId]);
        if ($orderedStatement->fetchColumn()) {
            $update = $pdo->prepare(
                'UPDATE products
                 SET status = \'unavailable\', quantity_available = 0, sold_out_auto = 0
                 WHERE id = :id AND farmer_id = :farmer_id'
            );
            $update->execute([
                'id' => $productId,
                'farmer_id' => $farmerId,
            ]);
            $pdo->commit();
            return ['removed' => false, 'image' => null];
        }

        $delete = $pdo->prepare(
            'DELETE FROM products WHERE id = :id AND farmer_id = :farmer_id'
        );
        $delete->execute([
            'id' => $productId,
            'farmer_id' => $farmerId,
        ]);
        if ($delete->rowCount() !== 1) {
            $pdo->rollBack();
            return null;
        }

        $pdo->commit();
        return [
            'removed' => true,
            'image' => $product['image'] === null ? null : (string) $product['image'],
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
