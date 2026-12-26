-- Seed the initial agricultural product categories safely.
-- This file may be rerun; existing category names and IDs are preserved.

USE agriculture_marketplace;

INSERT INTO categories (category_name)
VALUES
    ('Vegetables'),
    ('Fruits'),
    ('Grains'),
    ('Pulses'),
    ('Oilseeds'),
    ('Coffee'),
    ('Spices')
ON DUPLICATE KEY UPDATE category_name = category_name;
