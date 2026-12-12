--View untuk menggabungkan informasi booking, pembayaran, jumlah perangkat, dan total biaya penyewaan.
CREATE OR REPLACE VIEW v_booking_summary
WITH (security_invoker = true) AS
SELECT
    b.booking_id,
    b.booking_code,
    b.customer_id,
    b.fulfillment_status,
    b.created_at,
    b.scheduled_at,
    b.shipping_cost,

    p.payment_method,
    p.payment_status,
    p.payment_expires_at,

    COALESCE(r.rental_subtotal, 0) AS rental_subtotal,

    (COALESCE(r.rental_subtotal, 0) + b.shipping_cost)::NUMERIC(12, 2) AS total_cost,

    COALESCE(r.total_units, 0) AS total_units

FROM booking b
JOIN payment p ON p.booking_id = b.booking_id
LEFT JOIN (
    SELECT
        booking_id,
        SUM(total_cost) AS rental_subtotal,
        COUNT(*) AS total_units
    FROM v_rental
    GROUP BY booking_id
) r ON r.booking_id = b.booking_id;