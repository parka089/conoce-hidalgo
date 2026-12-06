ALTER TABLE subscriptions
    ADD COLUMN provider_preference_id VARCHAR(100) NULL,
    ADD COLUMN provider_payment_id VARCHAR(100) NULL,
    ADD UNIQUE INDEX subscriptions_provider_preference_unique (provider_preference_id),
    ADD UNIQUE INDEX subscriptions_provider_payment_unique (provider_payment_id);

ALTER TABLE businesses
    ALTER COLUMN preferred_plan SET DEFAULT 'inicial_6_meses';
