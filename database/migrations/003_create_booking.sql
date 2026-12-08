CREATE TABLE booking (
    booking_id              SERIAL PRIMARY KEY,
    booking_code            VARCHAR(8) NOT NULL UNIQUE
        DEFAULT UPPER(SUBSTR(MD5(RANDOM()::text || CLOCK_TIMESTAMP()::text), 1, 8)),
    customer_id             INT NOT NULL REFERENCES users(user_id),
    staff_id                INT REFERENCES users(user_id),
    fulfillment_status      VARCHAR(20) NOT NULL DEFAULT 'Pending'
        CHECK (fulfillment_status IN (
                'Pending',
                'Confirmed',
                'Shipped',
                'Complete',
                'Cancelled'
            )
        ),
    scheduled_at            TIMESTAMPTZ,
    shipped_at              TIMESTAMPTZ,
    shipping_cost           INTEGER NOT NULL DEFAULT 0,
    completed_at            TIMESTAMPTZ,
    created_at              TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    cancel_reason           VARCHAR(255),
    cancelled_at            TIMESTAMPTZ,
    address_snapshot        TEXT NOT NULL,
    delivery_latitude         NUMERIC(10, 7),
    delivery_longitude        NUMERIC(10, 7),
    delivery_distance_meters  INTEGER,
    delivery_duration_seconds INTEGER,
    additional_notes          VARCHAR(300),

    CONSTRAINT chk_delivery_distance
        CHECK (delivery_distance_meters >= 0),

    CONSTRAINT chk_delivery_duration
        CHECK (delivery_duration_seconds >= 0),

    CONSTRAINT chk_shipping_cost
        CHECK (shipping_cost >= 0),

    CONSTRAINT chk_delivery_route_consistency
        CHECK (
            (delivery_distance_meters IS NULL) =
            (delivery_duration_seconds IS NULL)
        )
);

CREATE INDEX idx_booking_customer ON booking(customer_id);
CREATE INDEX idx_booking_fulfillment ON booking(fulfillment_status);
