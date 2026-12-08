CREATE TABLE payment (
    payment_id              SERIAL PRIMARY KEY,
    booking_id              INT NOT NULL UNIQUE REFERENCES booking(booking_id) ON DELETE CASCADE,
    payment_method          VARCHAR(20) NOT NULL CHECK (payment_method IN ('QRIS', 'Cash')),
    payment_status          VARCHAR(30) NOT NULL DEFAULT 'Pending' CHECK (payment_status IN (
        'Pending',
        'AwaitingVerification',
        'Paid',
        'Expired',
        'Rejected',
        'Cancelled'
        )),
    payment_expires_at      TIMESTAMPTZ,
    payment_proof_url       VARCHAR(255),
    payment_verified_at     TIMESTAMPTZ,
    paid_at                 TIMESTAMPTZ,
    refund_status           VARCHAR(20) NOT NULL DEFAULT 'NotRequired',
    refund_amount           NUMERIC(12, 2),
    refund_received_at      TIMESTAMPTZ,
    refunded_at             TIMESTAMPTZ,
    refunded_by             INT REFERENCES users(user_id) ON DELETE SET NULL,
    refund_note             VARCHAR(255),

    CONSTRAINT chk_refund_status
    CHECK (
        refund_status IN (
            'NotRequired',
            'UnderReview',
            'Pending',
            'Refunded'
        )
    ),

    CONSTRAINT chk_refund_consistency
    CHECK (
        (
            refund_status IN ('NotRequired', 'UnderReview')
            AND refund_amount IS NULL
            AND refund_received_at IS NULL
            AND refunded_at IS NULL
            AND refunded_by IS NULL
        )
        OR
        (
            refund_status = 'Pending'
            AND refund_amount IS NOT NULL
            AND refund_amount > 0
            AND refund_received_at IS NOT NULL
            AND refunded_at IS NULL
            AND refunded_by IS NULL
        )
        OR
        (
            refund_status = 'Refunded'
            AND refund_amount IS NOT NULL
            AND refund_amount > 0
            AND refund_received_at IS NOT NULL
            AND refunded_at IS NOT NULL
            AND refunded_at >= refund_received_at
        )
    ),

    CONSTRAINT chk_refund_eligibility
    CHECK (
        refund_status = 'NotRequired'
        OR (
            payment_method = 'QRIS'
            AND payment_status IN (
                'Rejected',
                'Expired',
                'Cancelled'
            )
        )
    ),

    CONSTRAINT chk_payment_consistency
    CHECK ((payment_status = 'Paid') = (payment_verified_at IS NOT NULL))
);