ALTER TABLE businesses
    ADD INDEX idx_businesses_public_created (is_published, verification_status, created_at, id);

ALTER TABLE business_photos
    ADD INDEX idx_business_photos_listing (business_id, is_cover, display_order, id);

ALTER TABLE business_visits
    ADD INDEX idx_business_visits_review (business_id, reviewer_id, visit_date);

ALTER TABLE coupons
    ADD INDEX idx_coupons_business_active (business_id, status, valid_from, valid_until);

ALTER TABLE business_announcements
    ADD INDEX idx_announcements_business_active (business_id, status, starts_at, ends_at);

ALTER TABLE reviews
    ADD INDEX idx_reviews_business_moderation_created (business_id, moderation_status, created_at, id);

ALTER TABLE subscriptions
    ADD INDEX idx_subscriptions_business_status_end (business_id, status, end_date);
