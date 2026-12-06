ALTER TABLE subscriptions
    ADD COLUMN plan_code VARCHAR(20) NULL AFTER amount,
    ADD COLUMN external_reference VARCHAR(100) NULL,
    ADD COLUMN provider_subscription_id VARCHAR(100) NULL,
    ADD UNIQUE INDEX subscriptions_external_reference_unique (external_reference),
    ADD UNIQUE INDEX subscriptions_provider_subscription_unique (provider_subscription_id);