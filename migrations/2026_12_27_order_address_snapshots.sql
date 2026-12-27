-- Preserve the delivery details used by every order, independently of a
-- customer's later edits or deletion of a saved address.
--
-- Run without the mysql --force option. The preflight SIGNAL intentionally
-- stops the migration if any historical order cannot be backfilled.

DROP PROCEDURE IF EXISTS check_order_address_snapshot_backfill;
DELIMITER $$
CREATE PROCEDURE check_order_address_snapshot_backfill()
BEGIN
    DECLARE unmatched_orders BIGINT DEFAULT 0;

    SELECT COUNT(*)
      INTO unmatched_orders
      FROM orders AS o
      LEFT JOIN addresses AS a ON a.id = o.address_id
     WHERE a.id IS NULL;

    IF unmatched_orders > 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT =
                'Cannot migrate order address snapshots: one or more orders have no matching saved address.';
    END IF;
END$$
DELIMITER ;

CALL check_order_address_snapshot_backfill();
DROP PROCEDURE check_order_address_snapshot_backfill;

ALTER TABLE orders
    ADD COLUMN delivery_region VARCHAR(100) NULL AFTER address_id,
    ADD COLUMN delivery_city VARCHAR(100) NULL AFTER delivery_region,
    ADD COLUMN delivery_address VARCHAR(500) NULL AFTER delivery_city;

UPDATE orders AS o
INNER JOIN addresses AS a ON a.id = o.address_id
SET o.delivery_region = a.region,
    o.delivery_city = a.city,
    o.delivery_address = a.detailed_address;

DROP PROCEDURE IF EXISTS check_order_address_snapshot_values;
DELIMITER $$
CREATE PROCEDURE check_order_address_snapshot_values()
BEGIN
    DECLARE incomplete_orders BIGINT DEFAULT 0;

    SELECT COUNT(*)
      INTO incomplete_orders
      FROM orders
     WHERE delivery_region IS NULL
        OR delivery_city IS NULL
        OR delivery_address IS NULL;

    IF incomplete_orders > 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT =
                'Cannot migrate order address snapshots: one or more order snapshots remain incomplete.';
    END IF;
END$$
DELIMITER ;

CALL check_order_address_snapshot_values();
DROP PROCEDURE check_order_address_snapshot_values;

ALTER TABLE orders
    MODIFY COLUMN delivery_region VARCHAR(100) NOT NULL,
    MODIFY COLUMN delivery_city VARCHAR(100) NOT NULL,
    MODIFY COLUMN delivery_address VARCHAR(500) NOT NULL,
    MODIFY COLUMN address_id INT UNSIGNED NULL;

ALTER TABLE orders
    DROP FOREIGN KEY fk_orders_address;

ALTER TABLE orders
    ADD CONSTRAINT fk_orders_address
        FOREIGN KEY (address_id) REFERENCES addresses (id)
        ON UPDATE CASCADE
        ON DELETE SET NULL;
