CREATE TABLE users
(
    user_id                     SERIAL PRIMARY KEY,
    role                        VARCHAR(20)  NOT NULL DEFAULT 'customer' CHECK (role IN ('customer', 'admin', 'owner')),
    full_name                   VARCHAR(100) NOT NULL,
    phone                       VARCHAR(20) UNIQUE,
    email                       VARCHAR(100),
    username                    VARCHAR(50) UNIQUE,
    address                     VARCHAR(255),
    password_hash               VARCHAR(255),
    recovery_pin_hash           VARCHAR(255),
    identity_doc_type           VARCHAR(20) CHECK (identity_doc_type IN ('Kartu Pelajar', 'KTP', 'SIM', 'KTM')),
    identity_doc_url            VARCHAR(255),
    identity_doc_verified       BOOLEAN      NOT NULL DEFAULT FALSE,
    identity_status             VARCHAR(20) NOT NULL DEFAULT 'Missing',
    identity_reject_reason      VARCHAR(255),
    identity_verified_at        TIMESTAMPTZ,
    identity_verified_by        INT REFERENCES users(user_id) ON DELETE SET NULL,

    CONSTRAINT chk_user_role_fields CHECK (
        (role = 'customer' AND phone IS NOT NULL) OR
        (role IN ('admin', 'owner') AND username IS NOT NULL AND password_hash IS NOT NULL)
    ),

    CONSTRAINT chk_identity_status CHECK (
        identity_status IN (
            'Missing',
            'Pending',
            'Verified',
            'Rejected'
        )
    ),

    CONSTRAINT chk_identity_reject_reason CHECK (
        (
            identity_status = 'Rejected'
            AND identity_reject_reason IS NOT NULL
            AND TRIM(identity_reject_reason) <> ''
        )
        OR
        (
            identity_status <> 'Rejected'
            AND identity_reject_reason IS NULL
        )
    )
);

-- Email tidak boleh ganda tanpa membedakan huruf besar/kecil.
-- Banyak user tanpa email (NULL) tetap diperbolehkan.
CREATE UNIQUE INDEX uq_users_email_lower ON users (lower(email));

CREATE FUNCTION sync_legacy_identity_status()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
BEGIN
    IF NEW.role <> 'customer' THEN
        RETURN NEW;
    END IF;

    IF TG_OP = 'UPDATE' THEN

        -- Perubahan dokumen membatalkan verifikasi lama.
        IF NEW.identity_doc_url IS DISTINCT FROM OLD.identity_doc_url
            OR NEW.identity_doc_type IS DISTINCT FROM OLD.identity_doc_type
            OR NEW.full_name IS DISTINCT FROM OLD.full_name
        THEN
            NEW.identity_doc_verified := FALSE;
            NEW.identity_status := 'Pending';
            NEW.identity_reject_reason := NULL;
            NEW.identity_verified_at := NULL;
            NEW.identity_verified_by := NULL;
        END IF;

    END IF;

    IF NEW.identity_doc_type IS NULL
        OR NEW.identity_doc_url IS NULL
        OR TRIM(NEW.identity_doc_url) = ''
    THEN
        NEW.identity_status := 'Missing';
        NEW.identity_doc_verified := FALSE;
        NEW.identity_reject_reason := NULL;
        NEW.identity_verified_at := NULL;
        NEW.identity_verified_by := NULL;

    ELSIF NEW.identity_doc_verified = TRUE THEN

        NEW.identity_status := 'Verified';
        NEW.identity_reject_reason := NULL;

    ELSIF NEW.identity_status <> 'Rejected' THEN

        NEW.identity_status := 'Pending';
        NEW.identity_reject_reason := NULL;
        NEW.identity_verified_at := NULL;
        NEW.identity_verified_by := NULL;

    END IF;

    RETURN NEW;
END;
$$;


CREATE TRIGGER trg_sync_legacy_identity_status
BEFORE INSERT OR UPDATE ON users
FOR EACH ROW
EXECUTE FUNCTION sync_legacy_identity_status();