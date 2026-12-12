--View untuk menghitung waktu selesai sewa dan total biaya
CREATE OR REPLACE VIEW v_rental
WITH (security_invoker = true) AS
    SELECT
        r.*,
        start_time + duration_hours * INTERVAL '1 hour' AS end_time,
        ((duration_hours / 24.0) * price_per_day)::NUMERIC(12, 2) AS total_cost
    FROM rental r;