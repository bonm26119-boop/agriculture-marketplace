-- Add customer-scoped checkout idempotency for new orders.
-- Existing orders retain NULL tokens and remain unchanged.

ALTER TABLE orders
    ADD COLUMN checkout_token CHAR(64) NULL AFTER order_status,
    ADD UNIQUE KEY uq_orders_customer_checkout_token (customer_id, checkout_token);
