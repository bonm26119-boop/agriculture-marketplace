-- Track products automatically marked unavailable when checkout sells out
-- remaining stock, so order cancellation only reactivates those products
-- (never products disabled, unlisted, or edited by a farmer or admin).
-- Existing rows default to 0 and will not be auto-reactivated.

ALTER TABLE products
    ADD COLUMN sold_out_auto TINYINT(1) NOT NULL DEFAULT 0 AFTER status;
