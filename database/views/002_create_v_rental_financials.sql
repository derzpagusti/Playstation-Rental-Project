--View untuk memisahkan durasi dan biaya penyewaan awal dengan perpanjangan penyewaan yang sudah disetujui.
CREATE OR REPLACE VIEW v_rental_financials
WITH (security_invoker = true) AS
SELECT
    r.*,
    COALESCE(e.extra_days, 0) AS extension_days,

    r.duration_hours / 24 - COALESCE(e.extra_days, 0) AS initial_days,

    ((r.duration_hours / 24 - COALESCE(e.extra_days, 0)) * r.price_per_day)::NUMERIC(12, 2) AS initial_cost,

    (COALESCE(e.extra_days, 0) * r.price_per_day)::NUMERIC(12, 2) AS extension_cost

FROM v_rental r
LEFT JOIN (
    SELECT rental_id, SUM(extra_days) AS extra_days
    FROM rental_extension
    WHERE status = 'Approved'
    GROUP BY rental_id
) e ON e.rental_id = r.rental_id;